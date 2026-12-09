package adapter

import (
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	milter "github.com/d--j/go-milter"
)

func TestCallbacksSpoolBodyAndCleanAbortOrDisconnect(t *testing.T) {
	store, err := spool.Open(t.TempDir(), spool.Limits{Bytes: 4 << 20, Files: 2, FileBytes: 2 << 20})
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	limits := message.Limits{MessageBytes: 2 << 20, Headers: 10, Recipients: 10}
	engine := pipeline.New([]pipeline.Stage{new(signing.Signing)}, limits)
	for _, disconnect := range []bool{false, true} {
		b := &backend{server: &Server{engine: engine, limits: limits, retainBody: true, spool: store}, context: message.Context{Macros: map[string]map[string]string{}}}
		b.reset()
		if response, err := b.Header("From", " sender@example.test", nil); err != nil || response != milter.RespContinue {
			t.Fatal("header failed")
		}
		if response, err := b.Headers(nil); err != nil || response != milter.RespContinue {
			t.Fatal("capture failed")
		}
		chunk := make([]byte, 32<<10)
		for range 32 {
			if response, err := b.BodyChunk(chunk, nil); err != nil || response != milter.RespContinue {
				t.Fatal("body failed")
			}
		}
		if len(b.msg.Body) != 0 || cap(b.msg.Body) != 0 || b.msg.BodyBytes != 1<<20 || store.Usage().Files != 1 {
			t.Fatal("body was buffered or not accounted")
		}
		if disconnect {
			b.Cleanup(nil)
		} else {
			_ = b.Abort(nil)
		}
		if store.Usage() != (spool.Usage{}) {
			t.Fatal("aborted source leaked")
		}
	}
}

func TestSpoolQuotaFailureIsStickyUntilNextTransaction(t *testing.T) {
	store, err := spool.Open(t.TempDir(), spool.Limits{Bytes: 64, Files: 1, FileBytes: 64})
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	limits := message.Limits{MessageBytes: 4096, Headers: 10, Recipients: 10}
	b := &backend{server: &Server{limits: limits, retainBody: true, spool: store}, context: message.Context{Macros: map[string]map[string]string{}}}
	b.reset()
	_, _ = b.Headers(nil)
	if response, _ := b.BodyChunk(make([]byte, 63), nil); response != milter.RespTempFail {
		t.Fatal("quota bypassed")
	}
	if response, _ := b.BodyChunk([]byte("next"), nil); response != milter.RespTempFail {
		t.Fatal("failed message resumed")
	}
	if response, _ := b.EndOfMessage(nil); response != milter.RespTempFail {
		t.Fatal("failed message accepted")
	}
	if store.Usage() != (spool.Usage{}) {
		t.Fatal("failed capture leaked quota")
	}
}
