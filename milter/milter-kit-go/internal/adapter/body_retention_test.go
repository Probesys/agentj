package adapter

import (
	"bytes"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/authentication"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	milter "github.com/d--j/go-milter"
)

type countingFeed struct {
	bodyBytes int
	aborted   bool
}

func (*countingFeed) Header(string, []byte) error           { return nil }
func (*countingFeed) EndHeaders() error                     { return nil }
func (f *countingFeed) Body(data []byte) error              { f.bodyBytes += len(data); return nil }
func (*countingFeed) Finish() (message.DKIMVerifier, error) { return nil, nil }
func (f *countingFeed) Abort()                              { f.aborted = true }

func TestAuthenticationStreamsWithoutRetainingLargeBody(t *testing.T) {
	limits := message.Limits{MessageBytes: (1 << 20) + 64, Headers: 2, Recipients: 1}
	e := pipeline.New([]pipeline.Stage{authentication.New(config.Authentication{AuthservID: "mx.example.org", TimeoutMS: 1000})}, limits)
	if e.RequiresBody() {
		t.Fatal("authentication-only pipeline retained the body")
	}
	b := &backend{server: &Server{engine: e, limits: limits, retainBody: e.RequiresBody()},
		context: message.Context{Macros: make(map[string]map[string]string)}}
	b.reset()
	feed := &countingFeed{}
	b.feed = feed
	if response, err := b.Header("From", " sender@example.org", nil); err != nil || response != milter.RespContinue {
		t.Fatalf("header callback failed: %v %v", response, err)
	}
	chunk := make([]byte, 32<<10)
	for range 32 {
		if response, err := b.BodyChunk(chunk, nil); err != nil || response != milter.RespContinue {
			t.Fatalf("body callback failed: %v %v", response, err)
		}
	}
	if feed.bodyBytes != 1<<20 || b.msg.BodyBytes != 1<<20 || len(b.msg.Body) != 0 || cap(b.msg.Body) != 0 || b.msg.Size() != b.receivedBytes {
		t.Fatalf("unbuffered body size or verification feed lost: snapshot=%d, retained=%d/%d, feed=%d, received=%d",
			b.msg.BodyBytes, len(b.msg.Body), cap(b.msg.Body), feed.bodyBytes, b.receivedBytes)
	}
	proposal := b.msg.Copy()
	if err := proposal.Apply(message.Mutation{Type: "add-header", Header: message.Header{
		Name: "X-Large", Value: []byte(strings.Repeat("x", 64)),
	}}, limits); err == nil || len(proposal.Actions) != 0 {
		t.Fatal("unbuffered body allowed an oversized authentication header")
	}
	tooMuch := make([]byte, limits.MessageBytes-b.receivedBytes+1)
	if response, err := b.BodyChunk(tooMuch, nil); err != nil || response != milter.RespTempFail {
		t.Fatalf("message limit bypassed by streamed body: %v %v", response, err)
	}
	if !feed.aborted || b.msg.BodyBytes != 0 || b.receivedBytes != 2 {
		t.Fatal("failed transaction retained body length or verification state")
	}
	// The same backend handles a subsequent SMTP transaction without stale bytes.
	b.reset() // MAIL FROM begins a new transaction; failure stays sticky until then.
	b.feed = &countingFeed{}
	if response, err := b.BodyChunk([]byte("next"), nil); err != nil || response != milter.RespContinue || b.msg.BodyBytes != 4 {
		t.Fatalf("next transaction inherited prior size: %v %v, %+v", response, err, b.msg)
	}
}

func TestSigningStagesKeepTheirBody(t *testing.T) {
	limits := message.Limits{MessageBytes: 1024, Headers: 4, Recipients: 4}
	auth := authentication.New(config.Authentication{AuthservID: "mx.example.org", TimeoutMS: 1000})
	signer := new(signing.Signing)
	for _, tc := range []struct {
		name   string
		stages []pipeline.Stage
	}{
		{"sign-only", []pipeline.Stage{signer}},
		{"authenticate-and-sign", []pipeline.Stage{auth, signer}},
	} {
		t.Run(tc.name, func(t *testing.T) {
			e := pipeline.New(tc.stages, limits)
			if !e.RequiresBody() {
				t.Fatal("stage requiring final mail lost the body")
			}
			b := &backend{server: &Server{engine: e, limits: limits, retainBody: e.RequiresBody()},
				context: message.Context{Macros: make(map[string]map[string]string)}}
			b.reset()
			if e.NewVerificationFeed() != nil {
				b.feed = &countingFeed{}
			}
			body := []byte{0, 255, 'x', '\r', '\n'}
			if response, err := b.BodyChunk(body, nil); err != nil || response != milter.RespContinue || !bytes.Equal(b.msg.Body, body) || b.msg.BodyBytes != len(body) {
				t.Fatalf("body lost before signing: %v %v, %+v", response, err, b.msg)
			}
		})
	}
}

func TestHeaderByteLimitCountsNormalizedFoldingAndStaysFailed(t *testing.T) {
	header := message.Header{Name: "X-Test", Value: []byte(" first\n second")}
	limits := message.Limits{MessageBytes: 4096, HeaderBytes: message.HeaderSize(header), Headers: 10}
	b := &backend{server: &Server{limits: limits}, context: message.Context{Macros: make(map[string]map[string]string)}}
	b.reset()
	if response, _ := b.Header(header.Name, string(header.Value), nil); response != milter.RespContinue {
		t.Fatal("exact header limit rejected")
	}
	if b.headerBytes != len(message.HeaderLine(header)) {
		t.Fatal("folded header undercounted")
	}
	if response, _ := b.Header("X", " y", nil); response != milter.RespTempFail {
		t.Fatal("header limit bypassed")
	}
	if response, _ := b.BodyChunk([]byte("body"), nil); response != milter.RespTempFail {
		t.Fatal("failed header transaction resumed")
	}
	b.reset()
	if b.headerBytes != 0 {
		t.Fatal("next transaction inherited header bytes")
	}
}
