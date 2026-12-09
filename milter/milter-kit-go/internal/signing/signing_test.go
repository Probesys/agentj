package signing

import (
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

func signer(t *testing.T) *Signing {
	t.Helper()
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), "key.pem")
	if err := os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "PRIVATE KEY", Bytes: mustPKCS8(t, key)}), 0o600); err != nil {
		t.Fatal(err)
	}
	s, err := New(config.DKIMSign{Domain: "example.test", Selector: "mail", PrivateKey: path, Headers: []string{"From", "Subject"}})
	if err != nil {
		t.Fatal(err)
	}
	return s
}

func mustPKCS8(t *testing.T, key *rsa.PrivateKey) []byte {
	t.Helper()
	value, err := x509.MarshalPKCS8PrivateKey(key)
	if err != nil {
		t.Fatal(err)
	}
	return value
}

func TestConfiguredDomainSignsAnyMessageWithOneFromField(t *testing.T) {
	s := signer(t)
	snapshot := message.Snapshot{Headers: []message.Header{{Name: "From", Value: []byte(" <sender@foreign.test>")}}, Body: []byte("test\r\n")}
	result, err := s.Run(context.Background(), message.Context{}, snapshot)
	if err != nil || len(result.Mutations) != 1 || result.Mutations[0].Header.Name != "DKIM-Signature" || result.Mutations[0].Index != 0 || !strings.Contains(string(result.Mutations[0].Header.Value), "d=example.test") {
		t.Fatalf("DKIM signature must use the configured domain: %+v %v", result, err)
	}
	snapshot.Headers[0].Value = []byte(" <sender@example.test>")
	snapshot.Headers = append(snapshot.Headers, message.Header{Name: "From", Value: []byte(" <other@example.test>")})
	if _, err := s.Run(context.Background(), message.Context{}, snapshot); err == nil {
		t.Fatal("signed duplicate From")
	}
	snapshot.Headers = nil
	if _, err := s.Run(context.Background(), message.Context{}, snapshot); err == nil {
		t.Fatal("signed message without From")
	}
}

func TestBodyHashIsReusedUntilBodyIsReplaced(t *testing.T) {
	ctx := context.Background()
	// An unavailable body makes a second read fail.
	snapshot := message.Snapshot{BodyBytes: 42, RelaxedBodySHA256: "cached digest"}
	limits := message.Limits{Headers: 10, MessageBytes: 1024}
	header := message.Mutation{Type: "add-header", Header: message.Header{Name: "Subject", Value: []byte(" Updated")}}
	if err := snapshot.Apply(header, limits); err != nil {
		t.Fatal(err)
	}
	if digest, err := HashBody(ctx, snapshot); err != nil || digest != "cached digest" {
		t.Fatalf("cached digest was not reused: %q, %v", digest, err)
	}
	if err := snapshot.Apply(message.Mutation{Type: "replace-body", Body: []byte("new \t\r\n\r\n")}, limits); err != nil {
		t.Fatal(err)
	}
	want := sha256.Sum256([]byte("new\r\n"))
	if digest, err := HashBody(ctx, snapshot); err != nil || digest != base64.StdEncoding.EncodeToString(want[:]) {
		t.Fatalf("unexpected replacement body hash: %q, %v", digest, err)
	}
}
