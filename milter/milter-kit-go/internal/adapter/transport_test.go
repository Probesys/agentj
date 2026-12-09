package adapter

import (
	"encoding/binary"
	"io"
	"net"
	"sync/atomic"
	"testing"
)

func TestFrameGuardRejectsBeforePayloadAllocation(t *testing.T) {
	for _, length := range []uint32{0, 1 << 30} {
		server, peer := net.Pipe()
		conn := &boundedConnection{Conn: server, limit: 1 << 20, headerUsed: 4}
		done := make(chan struct{})
		go func() { defer close(done); _ = binary.Write(peer, binary.BigEndian, length); _ = peer.Close() }()
		var header [4]byte
		if n, err := io.ReadFull(conn, header[:]); err == nil || n != 0 {
			t.Fatalf("unsafe frame header forwarded: %d, %v", n, err)
		}
		_ = conn.Close()
		<-done
	}
}

func TestFrameGuardHandlesArbitraryReadBoundariesAndClose(t *testing.T) {
	server, peer := net.Pipe()
	var closes atomic.Int32
	conn := &boundedConnection{Conn: server, limit: 1024, headerUsed: 4, onClose: func() { closes.Add(1) }}
	wire := append(packet('B', []byte{0, 255}), packet('E', nil)...)
	go func() { _, _ = peer.Write(wire); _ = peer.Close() }()
	actual := make([]byte, len(wire))
	for i := range actual {
		if _, err := io.ReadFull(conn, actual[i:i+1]); err != nil {
			t.Fatal(err)
		}
	}
	if string(actual) != string(wire) {
		t.Fatal("wire framing changed")
	}
	_ = conn.Close()
	_ = conn.Close()
	if closes.Load() != 1 {
		t.Fatal("connection admission released more than once")
	}
}
