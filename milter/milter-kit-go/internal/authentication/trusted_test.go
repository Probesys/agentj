package authentication

import (
	"context"
	"net"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth/spf"
)

const trustedResult = ` auth.example.test; spf=pass smtp.mailfrom="sender@example.test"; dkim=none; dmarc=pass header.from="example.test" policy.dmarc=none; arc=none`

func TestTrustedAuthenticationBoundary(t *testing.T) {
	stage, err := NewTrustedWithLookup(config.TrustedAuthentication{AuthservID: "auth.example.test", Peers: []string{"192.0.2.7/32"}}, func(context.Context, string) ([]string, error) {
		t.Fatal("ARC none must not perform DNS or re-authenticate")
		return nil, nil
	})
	if err != nil {
		t.Fatal(err)
	}
	ip := "192.0.2.7"
	good := message.Header{Name: "Authentication-Results", Value: []byte(trustedResult)}
	for _, tc := range []struct {
		name    string
		ip      *string
		headers []message.Header
		pass    bool
	}{
		{"valid", &ip, []message.Header{good}, true},
		{"missing", &ip, nil, false},
		{"duplicate", &ip, []message.Header{good, good}, false},
		{"missing-peer", nil, []message.Header{good}, false},
		{"malformed", &ip, []message.Header{{Name: good.Name, Value: []byte(" auth.example.test; arc=none")}}, false},
		{"foreign-only", &ip, []message.Header{{Name: good.Name, Value: []byte(strings.Replace(trustedResult, "auth.example.test", "attacker.test", 1))}}, false},
		{"foreign-and-owned", &ip, []message.Header{good, {Name: good.Name, Value: []byte(" attacker.test; arc=pass")}}, true},
		{"quoted-owned-only", &ip, []message.Header{{Name: good.Name, Value: []byte(strings.Replace(trustedResult, "auth.example.test", `"auth.example.test"`, 1))}}, false},
		{"quoted-owned-ambiguity", &ip, []message.Header{good, {Name: good.Name, Value: []byte(` (forged) "auth.example.test" 1; arc=pass`)}}, false},
		{"history-conflict", &ip, []message.Header{good, {Name: "ARC-Seal", Value: []byte(" i=1; b=bad")}}, false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			result, err := stage.Run(context.Background(), message.Context{IP: tc.ip}, message.Snapshot{Headers: tc.headers})
			if (err == nil) != tc.pass {
				t.Fatalf("pass=%v error=%v", tc.pass, err)
			}
			if err == nil && (result.Authentication == nil || result.Authentication.ARC.Status != "none" || result.Authentication.Results != trustedResult || len(result.Mutations) != 0) {
				t.Fatalf("wrong imported evidence: %+v", result)
			}
		})
	}
	unauthorized := "192.0.2.8"
	if _, err := stage.Run(context.Background(), message.Context{IP: &unauthorized}, message.Snapshot{Headers: []message.Header{good}}); err == nil {
		t.Fatal("untrusted source peer accepted")
	}
	if stage.RequiresBody() {
		t.Fatal("trusted import retained BODY or repeated authentication")
	}
}

func TestTrustedProducerGrammar(t *testing.T) {
	for _, value := range []string{trustedResult, strings.Replace(trustedResult, "; ", ";\r\n\t", -1), strings.Replace(trustedResult, "; ", ";\n\t", -1), strings.Replace(trustedResult, "sender@example.test", `user; arc=pass@example.test`, 1)} {
		if status, err := parseTrustedResults(value, "auth.example.test"); err != nil || status != "none" {
			t.Fatalf("producer value rejected: %q: %s %v", value, status, err)
		}
	}
	for _, value := range []string{
		trustedResult + "; arc=pass",
		strings.Replace(trustedResult, "arc=none", "arc=temperror", 1),
		strings.Replace(trustedResult, "spf=pass", "spf=unknown", 1),
		strings.Replace(trustedResult, ` smtp.mailfrom="sender@example.test"`, "", 1),
		strings.Replace(trustedResult, "policy.dmarc=none", `policy.dmarc="none"`, 1),
		strings.Replace(trustedResult, "dkim=none", "dkim=pass", 1),
		strings.Replace(trustedResult, "dkim=none", "dkim=none; dkim=pass header.d=\"d\" header.s=\"s\"", 1),
		trustedResult + "\r\nInjected: bad",
		trustedResult + " (comment)",
	} {
		if _, err := parseTrustedResults(value, "auth.example.test"); err == nil {
			t.Fatalf("unsupported results accepted: %q", value)
		}
	}
}

func TestIngressRemovesOwnedAuthservSpellingVariants(t *testing.T) {
	_, lookup := fixture(t)
	auth := NewWithLookups(config.Authentication{AuthservID: "auth.example.test", TimeoutMS: 1000}, lookup, func(net.IP, string, string, string) *spf.Result { return &spf.Result{Status: spf.Pass} })
	m := originalMessage()
	for _, claim := range []string{"auth.example.test", "AUTH.EXAMPLE.TEST", `"auth.example.test"`, `(comment) "auth.example.test" 1`, "auth.example.test (comment) 1"} {
		m.Headers = append(m.Headers, message.Header{Name: "Authentication-Results", Value: []byte(" " + claim + "; arc=pass")})
	}
	feedOriginal(t, auth, &m)
	ip := "192.0.2.1"
	_, actions, err := pipeline.New([]pipeline.Stage{auth}, message.Limits{MessageBytes: 65536, Headers: 100, Recipients: 10}).Run(context.Background(), message.Context{IP: &ip}, m.Copy())
	if err != nil {
		t.Fatal(err)
	}
	for _, action := range actions {
		if err := m.Apply(action, message.Limits{MessageBytes: 65536, Headers: 100, Recipients: 10}); err != nil {
			t.Fatal(err)
		}
	}
	count := 0
	for _, h := range m.Headers {
		if strings.EqualFold(h.Name, "Authentication-Results") && strings.EqualFold(claimedAuthservID(string(h.Value)), "auth.example.test") {
			count++
			if !strings.Contains(string(h.Value), "arc=none") {
				t.Fatal("spoofed results survived ingress")
			}
		}
	}
	if count != 1 {
		t.Fatalf("expected exactly one local result, got %d", count)
	}
}

func FuzzTrustedResults(f *testing.F) {
	for _, value := range []string{trustedResult, ` (x) "auth.example.test" 1; arc=pass`, "\r\n", trustedResult + ";arc=fail"} {
		f.Add(value)
	}
	f.Fuzz(func(t *testing.T, value string) {
		if len(value) > 128<<10 {
			return
		}
		_ = claimedAuthservID(value)
		status, err := parseTrustedResults(value, "auth.example.test")
		if err == nil && !oneOf(status, "none", "pass", "fail") {
			t.Fatalf("invalid accepted ARC status %q", status)
		}
	})
}
