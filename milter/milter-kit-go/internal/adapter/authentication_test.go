package adapter

import (
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"encoding/base64"
	"encoding/binary"
	"encoding/pem"
	"io"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/authentication"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	milter "github.com/d--j/go-milter"
	"github.com/masa23/mmauth/spf"
)

func TestMilterStreamAuthenticatesOriginalChunksAndRejectsTampering(t *testing.T) {
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	path := filepath.Join(t.TempDir(), "dkim.pem")
	if err := os.WriteFile(path, pem.EncodeToMemory(&pem.Block{Type: "RSA PRIVATE KEY", Bytes: x509.MarshalPKCS1PrivateKey(key)}), 0o600); err != nil {
		t.Fatal(err)
	}
	signer, err := signing.New(config.DKIMSign{Domain: "example.test", Selector: "mail", PrivateKey: path, Headers: []string{"From", "Subject"}})
	if err != nil {
		t.Fatal(err)
	}
	body := append([]byte(strings.Repeat("x", 64*1024)), '\r', '\n')
	original := message.Snapshot{Sender: "sender@example.test", Recipients: []string{"dest@example.net"}, LeadingSpace: true,
		Headers: []message.Header{{Name: "From", Value: []byte(" sender@example.test")}, {Name: "Subject", Value: []byte(" Original")}}, Body: body,
	}
	result, err := signer.Run(context.Background(), message.Context{}, original)
	if err != nil {
		t.Fatal(err)
	}
	if err := original.Apply(result.Mutations[0], message.Limits{MessageBytes: 1 << 20, Headers: 20, Recipients: 5}); err != nil {
		t.Fatal(err)
	}
	keyRecord := "v=DKIM1; k=rsa; p=" + base64.StdEncoding.EncodeToString(x509.MarshalPKCS1PublicKey(&key.PublicKey))
	lookup := func(_ context.Context, name string) ([]string, error) {
		switch name {
		case "mail._domainkey.example.test":
			return []string{keyRecord}, nil
		case "_dmarc.example.test":
			return []string{"v=DMARC1; p=reject"}, nil
		default:
			return nil, &net.DNSError{IsNotFound: true}
		}
	}
	auth := authentication.NewWithLookups(config.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 2000}, lookup,
		func(_ net.IP, _, _, _ string) *spf.Result { return &spf.Result{Status: spf.Fail} })
	limits := message.Limits{MessageBytes: 1 << 20, Headers: 20, Recipients: 5}
	server := New(pipeline.New([]pipeline.Stage{auth}, limits), limits, 2, slog.New(slog.NewTextHandler(io.Discard, nil)))
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	done := make(chan error, 1)
	go func() { done <- server.Serve(listener) }()
	defer func() {
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		if err := server.Shutdown(ctx); err != nil {
			t.Error(err)
		}
		if err := <-done; err != nil {
			t.Error(err)
		}
	}()
	conn, err := net.Dial("tcp", listener.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(10 * time.Second))
	offer := make([]byte, 12)
	binary.BigEndian.PutUint32(offer, 6)
	binary.BigEndian.PutUint32(offer[4:], uint32(actions))
	binary.BigEndian.PutUint32(offer[8:], uint32(milter.OptHeaderLeadingSpace|milter.OptNoConnReply|milter.OptNoHeloReply|milter.OptNoMailReply|milter.OptNoRcptReply|milter.OptNoDataReply|milter.OptNoEOHReply))
	writePacket(t, conn, 'O', offer)
	negotiated := readPacket(t, conn, 'O')
	if binary.BigEndian.Uint32(negotiated[4:8]) != uint32(auth.RequiredActions()) {
		t.Fatalf("wrong required actions: %x", negotiated)
	}
	writePacket(t, conn, 'C', []byte("smtp.example.test\x004\x00\x19192.0.2.1\x00"))
	writePacket(t, conn, 'H', []byte("smtp.example.test\x00"))
	for testIndex := 0; testIndex < 2; testIndex++ {
		writePacket(t, conn, 'M', []byte("<sender@example.test>\x00"))
		writePacket(t, conn, 'R', []byte("<dest@example.net>\x00"))
		writePacket(t, conn, 'T', nil)
		for _, h := range original.Headers {
			writePacket(t, conn, 'L', append(append([]byte(h.Name+"\x00"), h.Value...), 0))
			readPacket(t, conn, 'c')
		}
		writePacket(t, conn, 'L', []byte("Authentication-Results\x00 mx.example.test; dmarc=pass (forged)\x00"))
		readPacket(t, conn, 'c')
		writePacket(t, conn, 'N', nil)
		sent := append([]byte{}, original.Body...)
		if testIndex == 1 {
			sent[0] ^= 1
		}
		for offset := 0; offset < len(sent); offset += 4096 {
			end := min(offset+4096, len(sent))
			writePacket(t, conn, 'B', sent[offset:end])
			readPacket(t, conn, 'c')
		}
		writePacket(t, conn, 'E', nil)
		if testIndex == 1 {
			readPacket(t, conn, 'r')
			continue
		}
		readPacket(t, conn, 'm') // remove only forged Authentication-Results
		value := readPacket(t, conn, 'h')
		if !strings.Contains(string(value), "dkim=pass") || !strings.Contains(string(value), "dmarc=pass") || !strings.Contains(string(value), "spf=fail") {
			t.Fatalf("unexpected Authentication-Results: %q", value)
		}
		readPacket(t, conn, 'a')
	}
	writePacket(t, conn, 'Q', nil)
}
