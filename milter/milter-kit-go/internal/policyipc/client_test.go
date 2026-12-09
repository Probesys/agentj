package policyipc

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"path/filepath"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

func testRequest() Request {
	return Request{Message: Metadata{Recipients: []string{}, Headers: []message.Header{}}, Source: Source{Size: 32, BodyOffset: 10}}
}

func serve(t *testing.T, handler func(net.Conn, string)) *Client {
	t.Helper()
	path := filepath.Join(t.TempDir(), "policy.sock")
	listener, err := net.Listen("unix", path)
	if err != nil {
		t.Fatal(err)
	}
	done := make(chan struct{})
	go func() {
		defer close(done)
		conn, err := listener.Accept()
		if err != nil {
			return
		}
		defer conn.Close()
		_ = conn.SetDeadline(time.Now().Add(2 * time.Second))
		data, err := readFrame(conn, DefaultLimits().FrameBytes)
		if err != nil {
			return
		}
		var request struct{ ID string }
		if json.Unmarshal(data, &request) != nil {
			return
		}
		handler(conn, request.ID)
	}()
	t.Cleanup(func() { _ = listener.Close(); <-done })
	client, err := New(path, time.Second, DefaultLimits())
	if err != nil {
		t.Fatal(err)
	}
	return client
}

func resultFrame(id string) map[string]any {
	return map[string]any{"version": Version, "id": id, "type": "result", "decision": "continue",
		"mutations": []any{}, "patches": []any{}, "payload_bytes": 0}
}

func offerFile(context.Context) (File, error) {
	return File{Name: "message-0123456789abcdef0123456789abcdef.eml"}, nil
}

func TestMetadataOnlyDoesNotOfferSource(t *testing.T) {
	client := serve(t, func(conn net.Conn, id string) { _ = writeFrame(conn, resultFrame(id), 4096) })
	called := false
	result, err := client.Exchange(context.Background(), testRequest(), func(context.Context) (File, error) {
		called = true
		return File{}, errors.New("must not prepare body")
	})
	if err != nil || called || result.Body != nil || result.Decision != "continue" {
		t.Fatalf("metadata fast path: %+v, %v, offered=%v", result, err, called)
	}
}

func TestPatchPayloadAndBodyAssembly(t *testing.T) {
	client := serve(t, func(conn net.Conn, id string) {
		_ = writeFrame(conn, envelope{Version, id, "need_body"}, 4096)
		if _, err := readFrame(conn, 4096); err != nil {
			return
		}
		final := resultFrame(id)
		final["patches"] = []patch{{Start: 12, End: 16, Length: 3}, {Start: 20, End: 22, Length: 0}, {Start: 30, End: 30, Length: 1}}
		final["payload_bytes"] = 4
		_ = writeFrame(conn, final, 4096)
		_ = writeAll(conn, []byte{0, 255, 'x', '!'})
	})
	result, err := client.Exchange(context.Background(), testRequest(), offerFile)
	if err != nil || result.Body == nil {
		t.Fatalf("patch response: %+v, %v", result, err)
	}
	source := []byte("0123456789abcdefghijklmnopqrstuv")
	body, err := io.ReadAll(result.Body.Reader(bytes.NewReader(source)))
	want := append([]byte("ab"), 0, 255, 'x')
	want = append(want, []byte("ghijmnopqrst!uv")...)
	if err != nil || !bytes.Equal(body, want) {
		t.Fatalf("assembled %q, want %q, error %v", body, want, err)
	}
	if _, err := io.ReadAll(result.Body.Reader(bytes.NewReader(source[:len(source)-1]))); !errors.Is(err, io.ErrUnexpectedEOF) {
		t.Fatalf("truncated immutable source silently assembled: %v", err)
	}
}

func TestInvalidResponsesNeverExposeProposals(t *testing.T) {
	for _, name := range []string{"version", "id", "unknown-field", "decision", "null-array", "missing", "duplicate", "case-variant",
		"body-before-offer", "overlap", "headers", "past-eof", "negative", "payload-sum", "oversized-payload", "truncated-payload",
		"terminal-edits", "replace-body", "second-body-request", "invalid-json", "oversized-frame", "zero-frame", "invalid-utf8", "wrong-state", "missing-patch-length"} {
		t.Run(name, func(t *testing.T) {
			client := serve(t, func(conn net.Conn, id string) {
				final := resultFrame(id)
				if name == "overlap" || name == "headers" || name == "past-eof" || name == "negative" || name == "payload-sum" || name == "truncated-payload" || name == "second-body-request" {
					_ = writeFrame(conn, envelope{Version, id, "need_body"}, 4096)
					if _, err := readFrame(conn, 4096); err != nil {
						return
					}
				}
				switch name {
				case "version":
					final["version"] = 1
				case "id":
					final["id"] = "other"
				case "unknown-field":
					final["extra"] = true
				case "decision":
					final["decision"] = "unknown"
				case "null-array":
					final["mutations"] = nil
				case "missing":
					delete(final, "payload_bytes")
				case "duplicate", "case-variant":
					key := "id"
					if name == "case-variant" {
						key = "ID"
					}
					data, _ := json.Marshal(final)
					data = append(data[:len(data)-1], []byte(`,"`+key+`":"`+id+`"}`)...)
					_ = binary.Write(conn, binary.BigEndian, uint32(len(data)))
					_ = writeAll(conn, data)
					return
				case "body-before-offer", "truncated-payload":
					final["patches"], final["payload_bytes"] = []patch{{10, 12, 2}}, 2
				case "overlap":
					final["patches"] = []patch{{10, 15, 0}, {14, 16, 0}}
				case "headers":
					final["patches"] = []patch{{0, 3, 0}}
				case "past-eof":
					final["patches"] = []patch{{30, 33, 0}}
				case "negative":
					final["patches"] = []patch{{10, 12, -1}}
				case "payload-sum":
					final["payload_bytes"] = 1
				case "oversized-payload":
					final["payload_bytes"] = 1 << 30
				case "terminal-edits":
					final["decision"], final["mutations"] = "reject", []any{map[string]any{"type": "add-header", "header": map[string]any{"name": "X-Test", "value": "eA=="}}}
				case "replace-body":
					final["mutations"] = []any{map[string]any{"type": "replace-body", "body": "eA=="}}
				case "missing-patch-length":
					final["patches"] = []any{map[string]any{"start": 10, "end": 12}}
				case "second-body-request":
					_ = writeFrame(conn, envelope{Version, id, "need_body"}, 4096)
					return
				case "wrong-state":
					final["type"] = "body"
				case "invalid-json", "invalid-utf8":
					data := []byte("{")
					if name == "invalid-utf8" {
						data = []byte{255}
					}
					_ = binary.Write(conn, binary.BigEndian, uint32(len(data)))
					_ = writeAll(conn, data)
					return
				case "oversized-frame", "zero-frame":
					var length uint32
					if name == "oversized-frame" {
						length = 1 << 30
					}
					_ = binary.Write(conn, binary.BigEndian, length)
					return
				}
				_ = writeFrame(conn, final, 4096)
			})
			result, err := client.Exchange(context.Background(), testRequest(), offerFile)
			if err == nil || result.Body != nil || len(result.Mutations) != 0 || result.Decision != "" {
				t.Fatalf("invalid response exposed a proposal: %+v, %v", result, err)
			}
		})
	}
}

func TestCancellationAndOverallDeadline(t *testing.T) {
	for _, cancelEarly := range []bool{false, true} {
		t.Run(fmt.Sprint(cancelEarly), func(t *testing.T) {
			client := serve(t, func(conn net.Conn, _ string) {
				_ = binary.Write(conn, binary.BigEndian, uint32(100))
				for range 50 {
					if _, err := conn.Write([]byte("x")); err != nil {
						return
					}
					time.Sleep(10 * time.Millisecond)
				}
			})
			client.timeout = 80 * time.Millisecond
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()
			if cancelEarly {
				time.AfterFunc(20*time.Millisecond, cancel)
			}
			start := time.Now()
			if _, err := client.Exchange(ctx, testRequest(), nil); err == nil || time.Since(start) > 400*time.Millisecond {
				t.Fatalf("deadline/cancellation not enforced: %v, %s", err, time.Since(start))
			}
		})
	}
}

func TestOfferFailureIsNotRetried(t *testing.T) {
	client := serve(t, func(conn net.Conn, id string) {
		_ = writeFrame(conn, envelope{Version, id, "need_body"}, 4096)
		_, _ = io.Copy(io.Discard, conn)
	})
	var calls atomic.Int32
	_, err := client.Exchange(context.Background(), testRequest(), func(context.Context) (File, error) {
		calls.Add(1)
		return File{}, errors.New("spool unavailable")
	})
	if err == nil || calls.Load() != 1 {
		t.Fatalf("offer was retried or ignored: %v, %d", err, calls.Load())
	}
}

func TestProposalBounds(t *testing.T) {
	limits := DefaultLimits()
	limits.MessageBytes = 32
	for _, patches := range [][]patch{
		{{10, 10, 1}},              // insertion would exceed final source limit
		{{10, 10, 0}},              // empty edit
		{{10, 10, 1}, {10, 11, 0}}, // ambiguous duplicate start
	} {
		var payload int64
		for _, p := range patches {
			payload += p.Length
		}
		if err := validateProposals("continue", nil, patches, payload, testRequest().Source, limits, true); err == nil {
			t.Fatalf("accepted invalid edits %+v", patches)
		}
	}
	if _, err := New("relative.sock", time.Second, limits); err == nil {
		t.Fatal("relative socket accepted")
	}
	if err := decodeStrict([]byte(`{"version":2} {}`), new(bodyRequest)); err == nil {
		t.Fatal("trailing JSON accepted")
	}
	if err := decodeStrict([]byte(strings.Repeat("[", 34)+strings.Repeat("]", 34)), new(any)); err == nil {
		t.Fatal("deep JSON accepted")
	}
}
