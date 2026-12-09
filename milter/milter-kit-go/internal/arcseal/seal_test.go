package arcseal

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"encoding/pem"
	"io"
	"net"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/authentication"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth/spf"
)

type editStage struct {
	edit func(message.Snapshot) []message.Mutation
}

func (editStage) Name() string { return "test-policy" }
func (s editStage) Run(_ context.Context, _ message.Context, m message.Snapshot) (pipeline.Result, error) {
	return pipeline.Result{Decision: pipeline.Continue, Mutations: s.edit(m)}, nil
}

func TestIndependentARCInteroperabilityAndMutationBoundary(t *testing.T) {
	python, err := exec.LookPath("python3")
	if err == nil {
		err = exec.Command(python, "-c", "import dkim, authres").Run()
	}
	if err != nil {
		if os.Getenv("MILTER_REQUIRE_ARC") == "1" {
			t.Fatal("ARC qualification requires Python dkimpy/authres:", err)
		}
		t.Skip("Python dkimpy/authres unavailable; set MILTER_REQUIRE_ARC=1 to forbid skipping")
	}
	root := t.TempDir()
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	private := filepath.Join(root, "key.pem")
	if err := os.WriteFile(private, pem.EncodeToMemory(&pem.Block{Type: "RSA PRIVATE KEY", Bytes: x509.MarshalPKCS1PrivateKey(key)}), 0600); err != nil {
		t.Fatal(err)
	}
	public, err := x509.MarshalPKIXPublicKey(&key.PublicKey)
	if err != nil {
		t.Fatal(err)
	}
	record := "v=DKIM1; k=rsa; p=" + base64.StdEncoding.EncodeToString(public)
	publicPath := filepath.Join(root, "public.txt")
	if err := os.WriteFile(publicPath, []byte(record), 0600); err != nil {
		t.Fatal(err)
	}
	settings := config.DKIMSign{Domain: "example.test", Selector: "arc", PrivateKey: private, Headers: []string{"From", "To", "Subject", "Content-Type"}}
	sealer, err := New(settings)
	if err != nil {
		t.Fatal(err)
	}
	auth := authentication.NewWithLookups(config.Authentication{AuthservID: "mx.example.test", TimeoutMS: 2000}, func(_ context.Context, name string) ([]string, error) {
		if name == "_dmarc.example.test" {
			return []string{"v=DMARC1; p=none"}, nil
		}
		if name == "arc._domainkey.example.test" {
			return []string{record}, nil
		}
		return nil, &net.DNSError{IsNotFound: true, Name: name}
	}, func(net.IP, string, string, string) *spf.Result { return &spf.Result{Status: spf.Pass} })
	limits := message.Limits{MessageBytes: 65536, HeaderBytes: 32768, Headers: 256, Recipients: 10}
	original := message.Snapshot{Sender: "sender@example.test", Recipients: []string{"rcpt@example.net"}, Headers: []message.Header{{Name: "From", Value: []byte(" sender@example.test")}, {Name: "To", Value: []byte(" rcpt@example.net")}, {Name: "Subject", Value: []byte(" original")}, {Name: "Content-Type", Value: []byte(" text/plain")}}, Body: []byte("hello original\r\n"), LeadingSpace: true}
	serialize := func(m message.Snapshot) []byte {
		var wire bytes.Buffer
		for _, h := range m.Headers {
			wire.Write(message.HeaderLine(h))
		}
		wire.WriteString("\r\n")
		wire.Write(m.Body)
		return wire.Bytes()
	}
	oracle := func(mode string, raw []byte) []byte {
		t.Helper()
		keyPath := publicPath
		if mode == "sign" {
			keyPath = private
		}
		cmd := exec.Command(python, "../../tests/arc/oracle.py", mode, "--key", keyPath)
		cmd.Stdin = bytes.NewReader(raw)
		out, err := cmd.CombinedOutput()
		if err != nil {
			t.Fatalf("oracle: %v\n%s", err, out)
		}
		return out
	}
	verify := func(m message.Snapshot, want string) {
		t.Helper()
		var r struct{ Status string }
		out := oracle("verify", serialize(m))
		if err := json.Unmarshal(out, &r); err != nil || r.Status != want {
			t.Fatalf("independent ARC result want %s: %s, %v", want, out, err)
		}
	}
	relay := func(input message.Snapshot, policy pipeline.Stage) (message.Snapshot, error) {
		feed := auth.NewVerificationFeed()
		defer feed.Abort()
		for _, h := range input.Headers {
			if err := feed.Header(h.Name, h.Value); err != nil {
				return message.Snapshot{}, err
			}
		}
		if err := feed.EndHeaders(); err != nil {
			return message.Snapshot{}, err
		}
		if err := feed.Body(input.Body); err != nil {
			return message.Snapshot{}, err
		}
		verifier, err := feed.Finish()
		if err != nil {
			return message.Snapshot{}, err
		}
		input.Verifier = verifier
		stages := []pipeline.Stage{auth}
		if policy != nil {
			stages = append(stages, policy)
		}
		stages = append(stages, sealer)
		ip := "192.0.2.1"
		decision, actions, err := pipeline.New(stages, limits).Run(context.Background(), message.Context{IP: &ip}, input.Copy())
		if err != nil {
			if len(actions) != 0 {
				t.Fatal("failed ARC pipeline exposed actions")
			}
			return message.Snapshot{}, err
		}
		if decision != pipeline.Accept {
			t.Fatalf("unexpected decision: %s", decision)
		}
		output := input.Copy()
		for _, action := range actions {
			if err := output.Apply(action, limits); err != nil {
				return message.Snapshot{}, err
			}
		}
		output.Actions = nil
		output.Verifier = nil
		return output, nil
	}
	first, err := relay(original, nil)
	if err != nil {
		t.Fatal(err)
	}
	verify(first, "pass")
	rewrite := editStage{func(message.Snapshot) []message.Mutation {
		return []message.Mutation{{Type: "replace-body", Body: []byte("hello reference\r\n")}}
	}}
	second, err := relay(first, rewrite)
	if err != nil {
		t.Fatal(err)
	}
	verify(second, "pass")
	if !strings.Contains(string(second.Headers[0].Value), "cv=pass") {
		t.Fatal("valid input chain was not extended")
	}
	third, err := relay(second, nil)
	if err != nil {
		t.Fatal(err)
	}
	verify(third, "pass")
	aarCorrupt := first.Copy()
	for i := range aarCorrupt.Headers {
		if aarCorrupt.Headers[i].Name == "ARC-Authentication-Results" {
			aarCorrupt.Headers[i].Value = bytes.Replace(aarCorrupt.Headers[i].Value, []byte("spf=pass"), []byte("spf=fail"), 1)
		}
	}
	aarFailure, err := relay(aarCorrupt, nil)
	if err != nil {
		t.Fatal(err)
	}
	verify(aarFailure, "fail")
	corrupt := first.Copy()
	corrupt.Body = []byte("tampered\r\n")
	failure, err := relay(corrupt, nil)
	if err != nil {
		t.Fatal(err)
	}
	verify(failure, "fail")
	if !strings.Contains(string(failure.Headers[0].Value), "cv=fail") {
		t.Fatal("tampered input did not produce failure seal")
	}
	_, err = relay(first, editStage{func(m message.Snapshot) []message.Mutation {
		value := []byte(" forged")
		return []message.Mutation{{Type: "change-header", Name: "ARC-Authentication-Results", Index: 1, Value: &value}}
	}})
	if err == nil {
		t.Fatal("policy changed already verified ARC history")
	}
	forged, err := relay(original, editStage{func(message.Snapshot) []message.Mutation {
		return []message.Mutation{{Type: "add-header", Header: message.Header{Name: "Authentication-Results", Value: []byte(" mx.example.test; dkim=pass header.d=attacker.test")}}}
	}})
	if err != nil {
		t.Fatal(err)
	}
	verify(forged, "pass")
	for _, h := range forged.Headers {
		if h.Name == "ARC-Authentication-Results" && bytes.Contains(h.Value, []byte("attacker.test")) {
			t.Fatal("sealer trusted policy-generated authentication results")
		}
	}
	// Opposite direction: Python creates the first ARC set; Go verifies and
	// extends it across a BODY rewrite, then Python verifies the resulting chain.
	pyInput := original.Copy()
	pyInput.Headers = append(pyInput.Headers, message.Header{Name: "Authentication-Results", Value: []byte(" mx.example.test; spf=pass smtp.mailfrom=example.test; dkim=none; dmarc=pass")})
	pyRaw := oracle("sign", serialize(pyInput))
	parsed, err := parseMessage(pyRaw)
	if err != nil {
		t.Fatal(err)
	}
	fromPython, err := relay(parsed, rewrite)
	if err != nil {
		t.Fatal(err)
	}
	verify(fromPython, "pass")
	if !strings.Contains(string(fromPython.Headers[0].Value), "cv=pass") {
		t.Fatal("Python input chain not verified by Go")
	}
	if _, err := sealer.Run(context.Background(), message.Context{}, original); err == nil {
		t.Fatal("sealer accepted an arbitrary Authentication-Results without local evidence")
	}
	limitInput := original.Copy()
	limitInput.Authentication = &message.AuthenticationEvidence{Results: " mx.example.test; arc=pass", ARC: message.ARCResult{Status: "pass", Instance: 50}}
	if _, err := sealer.Run(context.Background(), message.Context{}, limitInput); err == nil {
		t.Fatal("ARC instance 51 emitted")
	}
	isolated, err := relay(original, editStage{func(m message.Snapshot) []message.Mutation {
		m.Authentication.Results = " forged"
		m.Authentication.ARC.Status = "pass"
		m.Authentication.ARC.Instance = 9
		return nil
	}})
	if err != nil {
		t.Fatal("stage copy corrupted private authentication evidence:", err)
	}
	verify(isolated, "pass")
	// Real handoff semantics: the first instance authenticates an ARC-signed
	// input, Amavis changes its BODY, and a second instance imports that result
	// without re-running SPF or the now-stale latest AMS BODY check.
	upstream := first.Copy()
	feed := auth.NewVerificationFeed()
	for _, h := range upstream.Headers {
		if err := feed.Header(h.Name, h.Value); err != nil {
			t.Fatal(err)
		}
	}
	if err := feed.EndHeaders(); err != nil {
		t.Fatal(err)
	}
	if err := feed.Body(upstream.Body); err != nil {
		t.Fatal(err)
	}
	upstream.Verifier, err = feed.Finish()
	if err != nil {
		t.Fatal(err)
	}
	defer feed.Abort()
	clientIP := "192.0.2.1"
	authenticated, err := auth.Run(context.Background(), message.Context{IP: &clientIP}, upstream.Copy())
	if err != nil {
		t.Fatal(err)
	}
	for _, mutation := range authenticated.Mutations {
		if err := upstream.Apply(mutation, limits); err != nil {
			t.Fatal(err)
		}
	}
	upstream.Body = []byte("amavis changed this BODY\r\n")
	upstream.Actions = nil
	upstream.Verifier = nil
	upstream.Authentication = nil
	trusted, err := authentication.NewTrustedWithLookup(config.TrustedAuthentication{AuthservID: "mx.example.test", Peers: []string{"192.0.2.7/32"}}, func(_ context.Context, name string) ([]string, error) {
		if name != "arc._domainkey.example.test" {
			t.Fatal("handoff attempted SPF/DMARC or other DNS:", name)
		}
		return []string{record}, nil
	})
	if err != nil {
		t.Fatal(err)
	}
	relayIP := "192.0.2.7"
	_, handoffActions, err := pipeline.New([]pipeline.Stage{trusted, rewrite, sealer}, limits).Run(context.Background(), message.Context{IP: &relayIP}, upstream.Copy())
	if err != nil {
		t.Fatal(err)
	}
	final := upstream.Copy()
	for _, action := range handoffActions {
		if err := final.Apply(action, limits); err != nil {
			t.Fatal(err)
		}
	}
	verify(final, "pass")
	if !strings.Contains(string(final.Headers[0].Value), "cv=pass") {
		t.Fatal("trusted original chain result lost across Amavis")
	}
	brokenHistory := upstream.Copy()
	for i := range brokenHistory.Headers {
		if brokenHistory.Headers[i].Name == "ARC-Authentication-Results" {
			brokenHistory.Headers[i].Value = bytes.ReplaceAll(brokenHistory.Headers[i].Value, []byte("spf=pass"), []byte("spf=fail"))
		}
	}
	_, exposed, err := pipeline.New([]pipeline.Stage{trusted, sealer}, limits).Run(context.Background(), message.Context{IP: &relayIP}, brokenHistory)
	if err == nil || len(exposed) != 0 {
		t.Fatal("altered ARC history was trusted across reinjection")
	}
	for _, timeout := range []bool{false, true} {
		originalAuth := auth
		auth = authentication.NewWithLookups(config.Authentication{AuthservID: "mx.example.test", TimeoutMS: 20}, func(ctx context.Context, name string) ([]string, error) {
			if timeout {
				<-ctx.Done()
				return nil, ctx.Err()
			}
			return nil, &net.DNSError{Name: name, IsTemporary: true}
		}, func(net.IP, string, string, string) *spf.Result { return &spf.Result{Status: spf.Pass} })
		_, err := relay(first, nil)
		auth = originalAuth
		if err == nil {
			t.Fatal("uncertain ARC DNS was sealed instead of temporarily failing")
		}
	}
}

func parseMessage(raw []byte) (message.Snapshot, error) {
	// This test-only RFC reader preserves header order/folding for interop.
	prefix, body, ok := bytes.Cut(raw, []byte("\r\n\r\n"))
	if !ok {
		return message.Snapshot{}, io.ErrUnexpectedEOF
	}
	m := message.Snapshot{Sender: "sender@example.test", Recipients: []string{"rcpt@example.net"}, Body: body, LeadingSpace: true}
	for _, line := range bytes.Split(prefix, []byte("\r\n")) {
		if len(line) > 0 && (line[0] == ' ' || line[0] == '\t') {
			m.Headers[len(m.Headers)-1].Value = append(m.Headers[len(m.Headers)-1].Value, append([]byte("\r\n"), line...)...)
			continue
		}
		name, value, ok := bytes.Cut(line, []byte(":"))
		if !ok {
			return m, io.ErrUnexpectedEOF
		}
		m.Headers = append(m.Headers, message.Header{Name: string(name), Value: value})
	}
	return m, nil
}
