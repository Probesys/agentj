package policyv2

import (
	"context"
	"io"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyipc"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/testutil"
)

func TestStandaloneStageSourceLifetimeAndLazyRebuild(t *testing.T) {
	for _, mode := range []string{"continue", "headers", "patch", "reject", "partial-payload"} {
		for _, changedHeaders := range []bool{false, true} {
			t.Run(mode+map[bool]string{false: "/captured", true: "/updated-headers"}[changedHeaders], func(t *testing.T) {
				root := t.TempDir()
				store, err := spool.Open(root, spool.Limits{Bytes: 1 << 20, Files: 4, FileBytes: 65536})
				if err != nil {
					t.Fatal(err)
				}
				t.Cleanup(func() {
					if err := store.Close(); err != nil {
						t.Error(err)
					}
				})
				socket := testutil.PHPWorker(t, root, mode)
				client, err := policyipc.New(socket, time.Second, policyipc.DefaultLimits())
				if err != nil {
					t.Fatal(err)
				}
				stage, err := New(client, store, time.Second, 1)
				if err != nil {
					t.Fatal(err)
				}
				resources := new(message.Resources)
				source, err := store.Create()
				if err != nil {
					t.Fatal(err)
				}
				_ = resources.Add(source)
				headers := []message.Header{{Name: "From", Value: []byte(" sender@example.test")}, {Name: "Content-Type", Value: []byte(" text/plain")}}
				for _, h := range headers {
					if _, err := source.Write(message.HeaderLine(h)); err != nil {
						t.Fatal(err)
					}
				}
				_, _ = source.Write([]byte("\r\n"))
				offset := source.RawSize()
				_, _ = source.Write([]byte("hello original\r\n"))
				if err := source.Seal(offset); err != nil {
					t.Fatal(err)
				}
				if changedHeaders {
					headers = append(headers, message.Header{Name: "X-Before", Value: []byte(" yes")})
				}
				snapshot := message.Snapshot{Headers: headers, Recipients: []string{}, Content: source, BodyBytes: source.Size(), Resources: resources, LeadingSpace: true}
				engine := pipeline.New([]pipeline.Stage{stage}, message.Limits{MessageBytes: 65536, Headers: 20, Recipients: 20})
				decision, actions, err := engine.Run(context.Background(), message.Context{}, snapshot)
				switch mode {
				case "partial-payload":
					if err == nil || len(actions) != 0 || decision != pipeline.Tempfail {
						t.Fatalf("partial reply escaped: decision %s, actions %+v, error %v", decision, actions, err)
					}
				case "reject":
					if err != nil || len(actions) != 0 || decision != pipeline.Reject {
						t.Fatalf("expected rejection without edits: decision %s, actions %+v, error %v", decision, actions, err)
					}
				case "continue":
					if err != nil || len(actions) != 0 || decision != pipeline.Accept {
						t.Fatalf("expected acceptance without edits: decision %s, actions %+v, error %v", decision, actions, err)
					}
				case "headers":
					if err != nil || decision != pipeline.Accept || len(actions) != 1 {
						t.Fatalf("expected acceptance with one header edit: decision %s, actions %+v, error %v", decision, actions, err)
					}
					action := actions[0]
					if action.Type != "add-header" || action.Header.Name != "X-Reference" || string(action.Header.Value) != " yes" {
						t.Fatalf("wrong header edit: %+v", action)
					}
				case "patch":
					if err != nil || decision != pipeline.Accept || len(actions) != 1 || actions[0].Content == nil {
						t.Fatalf("expected acceptance with a streamed body edit: decision %s, actions %+v, error %v", decision, actions, err)
					}
					reader, err := actions[0].Content.Open()
					if err != nil {
						t.Fatal(err)
					}
					body, err := io.ReadAll(reader)
					_ = reader.Close()
					if err != nil || string(body) != "hello reference\r\n" {
						t.Fatalf("wrong final body: %q, %v", body, err)
					}
				}
				wantsSource := mode == "patch" || mode == "partial-payload"
				wantFiles := 1
				if changedHeaders && wantsSource {
					wantFiles = 2
				}
				if usage := store.Usage(); usage.Files != wantFiles {
					t.Fatalf("unexpected source copy: %+v, want %d", usage, wantFiles)
				}
				if err := resources.Close(); err != nil {
					t.Fatal(err)
				}
				if store.Usage() != (spool.Usage{}) {
					t.Fatal("transaction resource leak")
				}
			})
		}
	}
}
