package adapter

import (
	"context"
	"encoding/binary"
	"encoding/json"
	"fmt"
	"io"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyipc"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyv2"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	milter "github.com/d--j/go-milter"
)

func packet(code byte, data []byte) []byte {
	frame := make([]byte, 5+len(data))
	binary.BigEndian.PutUint32(frame, uint32(len(data)+1))
	frame[4] = code
	copy(frame[5:], data)
	return frame
}

func readPacket(t *testing.T, c net.Conn, expected byte) []byte {
	t.Helper()
	var length uint32
	if err := binary.Read(c, binary.BigEndian, &length); err != nil {
		t.Fatal(err)
	}
	if length == 0 || length > 65536 {
		t.Fatalf("invalid response frame size %d", length)
	}
	data := make([]byte, length)
	if _, err := io.ReadFull(c, data); err != nil {
		t.Fatal(err)
	}
	if data[0] != expected {
		t.Fatalf("expected response %c; received %c (%q)", expected, data[0], data)
	}
	return data[1:]
}

func writePacket(t *testing.T, c net.Conn, code byte, data []byte) {
	t.Helper()
	if _, err := c.Write(packet(code, data)); err != nil {
		t.Fatal(err)
	}
}

// A real TCP session exercises Milter negotiation and IPC v2 patches, envelope
// and header mutations, and transaction isolation on a reused connection.
func TestPolicyMilterEndToEnd(t *testing.T) {
	root := t.TempDir()
	store, err := spool.Open(root, spool.Limits{Bytes: 4 << 20, Files: 2, FileBytes: 1 << 20})
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	socket := filepath.Join(t.TempDir(), "policy.sock")
	worker, err := net.Listen("unix", socket)
	if err != nil {
		t.Fatal(err)
	}
	defer worker.Close()
	workerResult := make(chan error, 1)
	go func() {
		for transaction := 0; transaction < 2; transaction++ {
			conn, err := worker.Accept()
			if err != nil {
				workerResult <- err
				return
			}
			err = answerPolicyRequest(conn, root, transaction)
			_ = conn.Close()
			if err != nil {
				workerResult <- err
				return
			}
		}
		workerResult <- nil
	}()

	limits := message.Limits{MessageBytes: 1024 * 1024, Headers: 20, Recipients: 20}
	client, err := policyipc.New(socket, 2*time.Second, policyipc.DefaultLimits())
	if err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	stage, err := policyv2.New(client, store, 2*time.Second, 1)
	if err != nil {
		t.Fatal(err)
	}
	engine := pipeline.New([]pipeline.Stage{stage}, limits)
	server := New(engine, limits, 2, slog.New(slog.NewTextHandler(io.Discard, nil)), WithSpool(store))
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	serverResult := make(chan error, 1)
	go func() { serverResult <- server.Serve(listener) }()
	defer func() {
		ctx, cancel := context.WithTimeout(context.Background(), 2*time.Second)
		defer cancel()
		if err := server.Shutdown(ctx); err != nil {
			t.Error(err)
		}
		if err := <-serverResult; err != nil {
			t.Error(err)
		}
	}()
	conn, err := net.Dial("tcp", listener.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(5 * time.Second))
	negotiation := make([]byte, 12)
	binary.BigEndian.PutUint32(negotiation, 6)
	binary.BigEndian.PutUint32(negotiation[4:], uint32(actions))
	binary.BigEndian.PutUint32(negotiation[8:], uint32(milter.OptHeaderLeadingSpace|milter.OptNoConnReply|milter.OptNoHeloReply|milter.OptNoMailReply|milter.OptNoRcptReply|milter.OptNoDataReply|milter.OptNoEOHReply))
	writePacket(t, conn, 'O', negotiation)
	if got := readPacket(t, conn, 'O'); len(got) < 12 || binary.BigEndian.Uint32(got) != 6 {
		t.Fatalf("invalid v6 negotiation %x", got)
	}
	writePacket(t, conn, 'C', []byte("smtp.example.org\x00U"))
	writePacket(t, conn, 'H', []byte("mail.example.org\x00"))
	for transaction := 0; transaction < 2; transaction++ {
		writePacket(t, conn, 'M', []byte("<alice@example.org>\x00"))
		writePacket(t, conn, 'R', []byte("<bob@example.org>\x00"))
		writePacket(t, conn, 'T', nil)
		if transaction == 0 {
			writePacket(t, conn, 'L', []byte("Subject\x00 original\x00"))
			readPacket(t, conn, 'c')
		}
		writePacket(t, conn, 'N', nil)
		if transaction == 0 {
			writePacket(t, conn, 'B', []byte("original\r\n"))
			readPacket(t, conn, 'c')
		}
		writePacket(t, conn, 'E', nil)
		if transaction == 0 {
			if got := string(readPacket(t, conn, 'b')); got != "changed\r\n" {
				t.Fatalf("invalid body action %q", got)
			}
			if got := string(readPacket(t, conn, 'h')); got != "X-Policy\x00 ok\x00" {
				t.Fatalf("invalid header action %q", got)
			}
			if got := string(readPacket(t, conn, '+')); got != "<archive@example.org>\x00" {
				t.Fatalf("invalid recipient action %q", got)
			}
			readPacket(t, conn, 'a')
		} else {
			readPacket(t, conn, 'r')
		}
	}
	writePacket(t, conn, 'Q', nil)
	if err := <-workerResult; err != nil {
		t.Fatal(err)
	}
}

func answerPolicyRequest(conn net.Conn, root string, transaction int) error {
	if err := conn.SetDeadline(time.Now().Add(3 * time.Second)); err != nil {
		return err
	}
	var req struct {
		Version int    `json:"version"`
		ID      string `json:"id"`
		Type    string `json:"type"`
		policyipc.Request
	}
	if err := readPolicyFrame(conn, &req); err != nil {
		return err
	}
	if req.Version != policyipc.Version || req.Type != "evaluate" || req.Message.Sender != "alice@example.org" ||
		len(req.Message.Recipients) != 1 || req.Message.Recipients[0] != "bob@example.org" || !req.Message.LeadingSpace {
		return fmt.Errorf("invalid request: %+v", req)
	}
	if transaction == 1 {
		if len(req.Message.Headers) != 0 || req.Source != (policyipc.Source{Size: 2, BodyOffset: 2}) {
			return fmt.Errorf("previous message leaked into next transaction: %+v", req)
		}
		reply := fmt.Sprintf(`{"version":2,"id":%q,"type":"result","decision":"reject","mutations":[],"patches":[],"payload_bytes":0}`, req.ID)
		return writePolicyFrame(conn, reply, "")
	}
	if len(req.Message.Headers) != 1 || string(req.Message.Headers[0].Value) != " original" {
		return fmt.Errorf("lost binary headers: %+v", req.Message)
	}
	if err := writePolicyFrame(conn, fmt.Sprintf(`{"version":2,"id":%q,"type":"need_body"}`, req.ID), ""); err != nil {
		return err
	}
	var offer struct {
		File policyipc.File `json:"file"`
	}
	if err := readPolicyFrame(conn, &offer); err != nil {
		return err
	}
	source, err := os.ReadFile(filepath.Join(root, offer.File.Name))
	if err != nil {
		return err
	}
	const header = "Subject: original\r\n\r\n"
	const body = "original\r\n"
	if string(source) != header+body || req.Source.BodyOffset != int64(len(header)) || req.Source.Size != int64(len(source)) {
		return fmt.Errorf("unexpected offered source: %q, offsets %+v", source, req.Source)
	}
	const replacement = "changed\r\n"
	reply := fmt.Sprintf(`{"version":2,"id":%q,"type":"result","decision":"continue",`+
		`"mutations":[{"type":"add-header","header":{"name":"X-Policy","value":"IG9r"}},{"type":"add-recipient","recipient":"archive@example.org"}],`+
		`"patches":[{"start":%d,"end":%d,"length":%d}],"payload_bytes":%d}`,
		req.ID, req.Source.BodyOffset, req.Source.Size, len(replacement), len(replacement))
	return writePolicyFrame(conn, reply, replacement)
}

func readPolicyFrame(reader io.Reader, target any) error {
	var length uint32
	if err := binary.Read(reader, binary.BigEndian, &length); err != nil {
		return err
	}
	if length == 0 || length > 256<<10 {
		return fmt.Errorf("unexpected policy frame length: %d", length)
	}
	data := make([]byte, length)
	if _, err := io.ReadFull(reader, data); err != nil {
		return err
	}
	return json.Unmarshal(data, target)
}

func writePolicyFrame(writer io.Writer, frame, payload string) error {
	if err := binary.Write(writer, binary.BigEndian, uint32(len(frame))); err != nil {
		return err
	}
	_, err := io.WriteString(writer, frame+payload)
	return err
}

func TestBodyLimitFailsBeforePolicy(t *testing.T) {
	limits := message.Limits{MessageBytes: 32, Headers: 1, Recipients: 1}
	server := New(pipeline.New(nil, limits), limits, 1, slog.New(slog.NewTextHandler(os.Stderr, nil)))
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	go server.Serve(listener)
	defer server.Close()
	conn, err := net.Dial("tcp", listener.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	defer conn.Close()
	_ = conn.SetDeadline(time.Now().Add(3 * time.Second))
	neg := make([]byte, 12)
	binary.BigEndian.PutUint32(neg, 6)
	binary.BigEndian.PutUint32(neg[4:], uint32(actions))
	binary.BigEndian.PutUint32(neg[8:], uint32(milter.OptHeaderLeadingSpace|milter.OptNoConnReply|milter.OptNoHeloReply|milter.OptNoMailReply|milter.OptNoRcptReply|milter.OptNoDataReply|milter.OptNoEOHReply))
	writePacket(t, conn, 'O', neg)
	readPacket(t, conn, 'O')
	writePacket(t, conn, 'M', []byte("<a@example.org>\x00"))
	writePacket(t, conn, 'B', make([]byte, 64))
	readPacket(t, conn, 't')
}
