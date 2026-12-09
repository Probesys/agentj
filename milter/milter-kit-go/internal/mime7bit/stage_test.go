package mime7bit

import (
	"bytes"
	"context"
	"encoding/base64"
	"io"
	"mime/multipart"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
)

var testLimits = message.Limits{MessageBytes: 1 << 20, HeaderBytes: 16 << 10, Headers: 100}

func TestMixedBodyKeepsFramingAndEncodedParts(t *testing.T) {
	const attachment = "--outer \t\r\nContent-Type: application/octet-stream\r\n" +
		"Content-Transfer-Encoding: base64\r\n\r\nAAEC\r\n"
	const start = "preamble\r\n--outer\r\nContent-Type: multipart/alternative; boundary=inner\r\n\r\n" +
		"--inner\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding:\r\n\t8bit (source)\r\n\r\n"
	const end = "\r\n--inner--\r\nepilogue\r\n" + attachment + "--outer--\r\nlast epilogue\r\n"
	text := strings.Repeat("café", 8000) + "\r\n"
	input := message.Snapshot{
		Headers: []message.Header{{Name: "Content-Type", Value: []byte(" multipart/mixed; boundary=outer")}},
		Body:    []byte(start + text + end),
	}
	output := normalize(t, input, nil)
	if !bytes.HasSuffix(output.Body, []byte(end)) {
		t.Fatal("multipart framing or existing base64 attachment changed")
	}
	parts := multipart.NewReader(bytes.NewReader(output.Body), "outer")
	inner, err := parts.NextRawPart()
	if err != nil {
		t.Fatal(err)
	}
	leaf, err := multipart.NewReader(inner, "inner").NextRawPart()
	if err != nil {
		t.Fatal(err)
	}
	if leaf.Header.Get(transferEncoding) != "base64" {
		t.Fatalf("unexpected encoding: %v", leaf.Header)
	}
	assertDecoded(t, leaf, text)
}

func TestConversionAllocatesSpoolOnlyForBodyChanges(t *testing.T) {
	store, err := spool.Open(t.TempDir(), spool.Limits{Bytes: 2 << 20, Files: 2, FileBytes: 1 << 20})
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	resources := &message.Resources{}
	defer resources.Close()
	input := message.Snapshot{
		Headers:   []message.Header{{Name: transferEncoding, Value: []byte(" 8bit")}},
		Body:      []byte("Already ASCII\r\n"),
		Resources: resources,
	}
	safe := normalize(t, input, store)
	if store.Usage().Files != 0 || safe.Content != nil || !bytes.Equal(input.Body, safe.Body) ||
		string(safe.Headers[0].Value) != " 7bit" || safe.RelaxedBodySHA256 != "" {
		t.Fatalf("changing only the transfer header must not write a body: %+v", safe)
	}

	// End a reader fragment with a CR; only the second CRLF is a delimiter.
	text := strings.Repeat("x", bufferSize-1) + "\r\n\x00café"
	input.Body = []byte(text)
	converted := normalize(t, input, store)
	if converted.Content == nil || store.Usage().Files != 1 || string(converted.Headers[0].Value) != " base64" {
		t.Fatalf("converted body not bound to the spool: %+v", converted)
	}
	reader, err := converted.OpenBody()
	if err != nil {
		t.Fatal(err)
	}
	assertDecoded(t, reader, text)
	reader.Close()
	if err := resources.Close(); err != nil || store.Usage() != (spool.Usage{}) {
		t.Fatalf("transaction cleanup: %v, %+v", err, store.Usage())
	}
}

func TestProtectedPartAndExpansionFailBeforeReplay(t *testing.T) {
	for _, input := range []message.Snapshot{
		{
			Headers: []message.Header{{Name: "Content-Type", Value: []byte(" multipart/signed; boundary=protected")}},
			Body:    []byte("--protected\r\n\r\ncafé\r\n--protected--\r\n"),
		},
		{Body: bytes.Repeat([]byte("é\r\n"), 240)},
	} {
		limits := message.Limits{MessageBytes: 1024, Headers: 10}
		engine := pipeline.New([]pipeline.Stage{New(config.DKIMSign{}, nil, limits)}, limits)
		decision, actions, err := engine.Run(context.Background(), message.Context{}, input)
		if err == nil || decision != pipeline.Tempfail || len(actions) != 0 {
			t.Fatalf("invalid conversion escaped: %s, %v, %v", decision, actions, err)
		}
	}
}

func TestEmbeddedMessageRetainsFramingAndDecodedContents(t *testing.T) {
	const head = "Subject: attached\r\nContent-Type: text/plain; charset=utf-8\r\n"
	input := message.Snapshot{
		Headers: []message.Header{{Name: "Content-Type", Value: []byte(" message/rfc822")}},
		Body:    []byte(head + "\r\nL'été\r\n"),
	}
	output := normalize(t, input, nil)
	headers, body, found := strings.Cut(string(output.Body), "\r\n\r\n")
	if !found || headers != head+"Content-Transfer-Encoding: base64\r\nMIME-Version: 1.0" {
		t.Fatalf("embedded headers: %q", headers)
	}
	assertDecoded(t, strings.NewReader(body), "L'été\r\n")
}

func normalize(t *testing.T, snapshot message.Snapshot, store *spool.Store) message.Snapshot {
	t.Helper()
	stage := New(config.DKIMSign{}, store, testLimits)
	result, err := stage.Run(context.Background(), message.Context{}, snapshot)
	if err != nil {
		t.Fatal(err)
	}
	for _, mutation := range result.Mutations {
		if err := snapshot.Apply(mutation, testLimits); err != nil {
			t.Fatal(err)
		}
		if mutation.Type == "replace-body" {
			cached := snapshot.RelaxedBodySHA256
			snapshot.RelaxedBodySHA256 = ""
			digest, err := signing.HashBody(context.Background(), snapshot)
			if err != nil || cached != digest {
				t.Fatalf("streamed digest %q, want %q after rereading the replacement: %v", cached, digest, err)
			}
			snapshot.RelaxedBodySHA256 = cached
		}
	}
	return snapshot
}

func assertDecoded(t *testing.T, encoded io.Reader, want string) {
	t.Helper()
	raw, err := io.ReadAll(encoded)
	if err != nil {
		t.Fatal(err)
	}
	for line := range bytes.SplitSeq(raw, []byte("\r\n")) {
		if len(line) > 76 {
			t.Fatalf("base64 line length = %d", len(line))
		}
	}
	decoded, err := io.ReadAll(base64.NewDecoder(base64.StdEncoding, bytes.NewReader(raw)))
	if err != nil || string(decoded) != want {
		t.Fatalf("decoded body differs: %d bytes, want %d, error %v", len(decoded), len(want), err)
	}
}
