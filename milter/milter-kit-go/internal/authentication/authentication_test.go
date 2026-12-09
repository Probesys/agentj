package authentication

import (
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/base64"
	"encoding/pem"
	"errors"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/masa23/mmauth/spf"
)

func fixture(t *testing.T) (*signing.Signing, TXTLookup) {
	t.Helper()
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), "dkim.pem")
	if err := os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "RSA PRIVATE KEY", Bytes: x509.MarshalPKCS1PrivateKey(key)}), 0600); err != nil {
		t.Fatal(err)
	}
	signer, err := signing.New(config.DKIMSign{Domain: "example.test", Selector: "mail", PrivateKey: path, Headers: []string{"From", "Subject", "Content-Type"}})
	if err != nil {
		t.Fatal(err)
	}
	pub := base64.StdEncoding.EncodeToString(x509.MarshalPKCS1PublicKey(&key.PublicKey))
	lookup := func(_ context.Context, name string) ([]string, error) {
		switch strings.TrimSuffix(strings.ToLower(name), ".") {
		case "mail._domainkey.example.test":
			return []string{"v=DKIM1; k=rsa; p=" + pub}, nil
		case "_dmarc.example.test":
			return []string{"v=DMARC1; p=reject; adkim=s; aspf=s"}, nil
		case "_dmarc.child.example.test":
			return nil, &net.DNSError{IsNotFound: true}
		default:
			return nil, &net.DNSError{IsNotFound: true}
		}
	}
	return signer, lookup
}

func originalMessage() message.Snapshot {
	return message.Snapshot{
		Sender: "sender@example.test", Recipients: []string{"recipient@example.net"}, LeadingSpace: true,
		Headers: []message.Header{
			{Name: "From", Value: []byte(" Sender <sender@example.test>")},
			{Name: "Subject", Value: []byte(" Original")},
			{Name: "Content-Type", Value: []byte(" text/plain")},
		}, Body: []byte("original\r\n"),
	}
}

func feedOriginal(t *testing.T, auth *Authentication, snapshot *message.Snapshot) {
	t.Helper()
	feed := auth.NewVerificationFeed()
	for _, header := range snapshot.Headers {
		if err := feed.Header(header.Name, header.Value); err != nil {
			t.Fatal(err)
		}
	}
	if err := feed.EndHeaders(); err != nil {
		t.Fatal(err)
	}
	for _, octet := range snapshot.Body { // Deliberately split CRLF across BODY callbacks.
		if err := feed.Body([]byte{octet}); err != nil {
			t.Fatal(err)
		}
	}
	verifier, err := feed.Finish()
	if err != nil {
		t.Fatal(err)
	}
	snapshot.Verifier = verifier
}

func TestStreamingDKIMAndDMARCVerifyOriginalBeforeMutations(t *testing.T) {
	signer, lookup := fixture(t)
	msg := originalMessage()
	msg.Headers = append(msg.Headers, message.Header{Name: "Authentication-Results", Value: []byte(" mx.example.test; dmarc=pass (forged)")})
	msg.Headers = append(msg.Headers, message.Header{Name: "Authentication-Results", Value: []byte(" upstream.test; dmarc=pass")})
	newBody := []byte("final with binary \x00\xff\r\n")
	msg.Body = newBody
	msg.Headers[1].Value = []byte(" Mutated")
	sign, err := signer.Run(context.Background(), message.Context{}, msg)
	if err != nil {
		t.Fatal(err)
	}
	if len(sign.Mutations) != 1 || sign.Mutations[0].Type != "insert-header" {
		t.Fatalf("no signature: %+v", sign)
	}
	if err := msg.Apply(sign.Mutations[0], message.Limits{MessageBytes: 100000, Headers: 20, Recipients: 5}); err != nil {
		t.Fatal(err)
	}
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 2000}, lookup, func(ip net.IP, domain, sender, helo string) *spf.Result {
		if !ip.Equal(net.ParseIP("192.0.2.1")) {
			t.Errorf("wrong IP: %v", ip)
		}
		return &spf.Result{Status: spf.Fail}
	})
	ip := "192.0.2.1"
	meta := message.Context{IP: &ip, Helo: "smtp.example.test"}
	feedOriginal(t, auth, &msg)
	result, err := auth.Run(context.Background(), meta, msg)
	if err != nil {
		t.Fatal(err)
	}
	if result.Decision != pipeline.Continue {
		t.Fatalf("valid aligned DKIM not accepted: %+v", result)
	}
	if len(result.Mutations) != 2 || result.Mutations[0].Type != "change-header" || result.Mutations[1].Type != "add-header" || !strings.Contains(string(result.Mutations[1].Header.Value), "dkim=pass") || !strings.Contains(string(result.Mutations[1].Header.Value), "dmarc=pass") {
		t.Fatalf("invalid auth result: %+v", result)
	}
	msg.Body[0] ^= 1
	feedOriginal(t, auth, &msg)
	bad, err := auth.Run(context.Background(), meta, msg)
	if err != nil {
		t.Fatal(err)
	}
	if bad.Decision != pipeline.Reject {
		t.Fatalf("tampered body accepted: %+v", bad)
	}
}

func TestDMARCPolicyAndNullSender(t *testing.T) {
	lookup := func(_ context.Context, name string) ([]string, error) {
		if name == "_dmarc.example.test" {
			return []string{"v=DMARC1; p=none; sp=reject"}, nil
		}
		return nil, &net.DNSError{IsNotFound: true}
	}
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 2000}, lookup, func(_ net.IP, _, _, _ string) *spf.Result { return &spf.Result{Status: spf.Fail} })
	ip := "192.0.2.1"
	msg := originalMessage()
	msg.Headers[0].Value = []byte(" sender@child.example.test")
	feedOriginal(t, auth, &msg)
	result, err := auth.Run(context.Background(), message.Context{IP: &ip, Helo: "helo.example.test"}, msg)
	if err != nil || result.Decision != pipeline.Reject {
		t.Fatalf("subdomain policy not applied: %+v %v", result, err)
	}
	msg = originalMessage()
	msg.Sender = ""
	feedOriginal(t, auth, &msg)
	result, err = auth.Run(context.Background(), message.Context{IP: &ip, Helo: "helo.example.test"}, msg)
	if err != nil || len(result.Mutations) != 1 || !strings.Contains(string(result.Mutations[0].Header.Value), "smtp.helo=\"helo.example.test\"") {
		t.Fatalf("null sender SPF identity lost: %+v %v", result, err)
	}
}

func TestVerificationFeedAbortsOnBadHeaderAndReleasesState(t *testing.T) {
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.test", TimeoutMS: 100}, func(context.Context, string) ([]string, error) { return nil, errors.New("DNS down") }, spf.CheckSPF)
	f := auth.NewVerificationFeed()
	f.Abort()
	if err := f.Header("From", []byte(" a@example.test")); err == nil {
		t.Fatal("writing after abort unexpectedly succeeded")
	}
}

func TestMultipleFromCannotBypassDMARCEnforcement(t *testing.T) {
	lookup := func(context.Context, string) ([]string, error) { return nil, &net.DNSError{IsNotFound: true} }
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 2000}, lookup,
		func(_ net.IP, _, _, _ string) *spf.Result { return &spf.Result{Status: spf.Pass} })
	msg := originalMessage()
	msg.Headers = append(msg.Headers, message.Header{Name: "From", Value: []byte(" attacker@example.test")})
	feedOriginal(t, auth, &msg)
	ip := "192.0.2.1"
	result, err := auth.Run(context.Background(), message.Context{IP: &ip, Helo: "helo.example.test"}, msg)
	if err != nil || result.Decision != pipeline.Reject {
		t.Fatalf("accepted ambiguous From: %+v %v", result, err)
	}
}

func TestRealSPFEvaluatorUsesHeloForNullSender(t *testing.T) {
	originalResolver := spf.DefaultTXTResolver
	spf.DefaultTXTResolver = func(name string) ([]string, error) {
		if strings.TrimSuffix(name, ".") == "smtp.example.test" {
			return []string{"v=spf1 ip4:192.0.2.1 -all"}, nil
		}
		return nil, &net.DNSError{IsNotFound: true}
	}
	t.Cleanup(func() { spf.DefaultTXTResolver = originalResolver })
	lookup := func(_ context.Context, name string) ([]string, error) {
		if name == "_dmarc.example.test" {
			return []string{"v=DMARC1; p=reject"}, nil
		}
		return nil, &net.DNSError{IsNotFound: true}
	}
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 2000}, lookup, spf.CheckSPF)
	msg := originalMessage()
	msg.Sender = ""
	feedOriginal(t, auth, &msg)
	ip := "192.0.2.1"
	result, err := auth.Run(context.Background(), message.Context{IP: &ip, Helo: "smtp.example.test"}, msg)
	if err != nil || result.Decision != pipeline.Continue || len(result.Mutations) != 1 || !strings.Contains(string(result.Mutations[0].Header.Value), "spf=pass smtp.helo=\"smtp.example.test\"") || !strings.Contains(string(result.Mutations[0].Header.Value), "dmarc=pass") {
		t.Fatalf("SPF HELO/DMARC mismatch: %+v %v", result, err)
	}
	ip = "198.51.100.2"
	feedOriginal(t, auth, &msg)
	result, err = auth.Run(context.Background(), message.Context{IP: &ip, Helo: "smtp.example.test"}, msg)
	if err != nil || result.Decision != pipeline.Reject {
		t.Fatalf("SPF failure accepted: %+v %v", result, err)
	}
}

func TestMalformedSPFEvaluatorCannotCrashDaemon(t *testing.T) {
	auth := NewWithLookups(config.Authentication{AuthservID: "mx.example.test", TimeoutMS: 2000},
		func(context.Context, string) ([]string, error) { return nil, nil },
		func(net.IP, string, string, string) *spf.Result { panic("malformed DNS record") })
	ip := "192.0.2.1"
	_, _, _, err := auth.evaluateSPF(context.Background(), message.Context{IP: &ip, Helo: "smtp.example.test"}, "sender@example.test")
	if err == nil || !strings.Contains(err.Error(), "SPF evaluator panic") {
		t.Fatalf("unexpected SPF error: %v", err)
	}
}
