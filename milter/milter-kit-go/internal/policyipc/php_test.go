package policyipc

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

func TestStandalonePHPConformance(t *testing.T) {
	php, err := exec.LookPath("php")
	if err != nil {
		if os.Getenv("MILTER_REQUIRE_PHP") == "1" {
			t.Fatal("PHP is required for the conformity gate")
		}
		t.Skip("install php-cli or use tests/Dockerfile; MILTER_REQUIRE_PHP=1 forbids this skip")
	}
	for _, mode := range []string{"continue", "accept", "reject", "tempfail", "discard", "headers", "body-unchanged", "patch", "wrong-id", "disconnect", "delay", "partial-payload"} {
		t.Run(mode, func(t *testing.T) {
			dir := t.TempDir()
			path := filepath.Join(dir, "policy.sock")
			ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
			defer cancel()
			command := exec.CommandContext(ctx, php, filepath.Join("..", "..", "tests", "ipc-v2", "worker.php"), path, dir, mode)
			stdout, err := command.StdoutPipe()
			if err != nil {
				t.Fatal(err)
			}
			var stderr bytes.Buffer
			command.Stderr = &stderr
			if err := command.Start(); err != nil {
				t.Fatal(err)
			}
			defer func() { cancel(); _ = command.Wait() }()
			if ready, err := bufio.NewReader(stdout).ReadString('\n'); err != nil || ready != "READY\n" {
				t.Fatalf("reference worker not ready: %q, %v", ready, err)
			}
			timeout := time.Second
			if mode == "delay" {
				timeout = 40 * time.Millisecond
			}
			client, err := New(path, timeout, DefaultLimits())
			if err != nil {
				t.Fatal(err)
			}
			prefix := "From: sender@example.test\r\nContent-Type: text/plain\r\n\r\n"
			source := []byte(prefix + "hello original\r\n\x00\xff")
			request := Request{Message: Metadata{Sender: "sender@example.test", Recipients: []string{"recipient@example.test"},
				Headers: []message.Header{{Name: "From", Value: []byte(" sender@example.test")}, {Name: "Content-Type", Value: []byte(" text/plain")}}, LeadingSpace: true},
				Source: Source{Size: int64(len(source)), BodyOffset: int64(len(prefix))}}
			// Repeat exchanges against the same PHP process.
			for range 2 {
				calls := 0
				var sourcePath string
				result, err := client.Exchange(ctx, request, func(ctx context.Context) (File, error) {
					calls++
					if err := ctx.Err(); err != nil {
						return File{}, err
					}
					var nonce [16]byte
					if _, err := rand.Read(nonce[:]); err != nil {
						return File{}, err
					}
					name := "message-" + hex.EncodeToString(nonce[:]) + ".eml"
					sourcePath = filepath.Join(dir, name)
					return File{Name: name}, os.WriteFile(sourcePath, source, 0600)
				})
				if sourcePath != "" {
					if err := os.Remove(sourcePath); err != nil {
						t.Fatal(err)
					}
				}
				fault := mode == "wrong-id" || mode == "disconnect" || mode == "delay" || mode == "partial-payload"
				if fault {
					if err == nil || result.Body != nil || len(result.Mutations) != 0 || result.Decision != "" {
						t.Fatalf("fault exposed a proposal: %+v, %v", result, err)
					}
					// Deliberately slow single-process fixture is still handling its first call.
					if mode == "delay" {
						break
					}
					continue
				}
				if err != nil {
					t.Fatal(err)
				}
				wantDecision := mode
				if mode == "headers" || mode == "patch" || mode == "body-unchanged" {
					wantDecision = "continue"
				}
				if string(result.Decision) != wantDecision {
					t.Fatalf("wrong decision: %+v", result)
				}
				wantsBody := mode == "patch" || mode == "body-unchanged"
				if (calls == 1) != wantsBody {
					t.Fatalf("unexpected source offers: %d", calls)
				}
				if mode == "headers" && (len(result.Mutations) != 1 || result.Mutations[0].Header.Name != "X-Reference") {
					t.Fatalf("header proposal missing: %+v", result)
				}
				if mode == "patch" {
					if result.Body == nil {
						t.Fatal("body edits missing")
					}
					body, err := io.ReadAll(result.Body.Reader(bytes.NewReader(source)))
					if err != nil || string(body) != strings.Replace(string(source[len(prefix):]), "original", "reference", 1) {
						t.Fatalf("incorrect final bytes: %q, %v", body, err)
					}
				} else if result.Body != nil {
					t.Fatal("unexpected body edits")
				}
			}
		})
	}
}
