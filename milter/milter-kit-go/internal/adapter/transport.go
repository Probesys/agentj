package adapter

import (
	"encoding/binary"
	"errors"
	"io"
	"net"
	"sync"
	"sync/atomic"

	milter "github.com/d--j/go-milter"
)

// MilterServer bounds frames before the upstream decoder allocates them and
// counts connections before negotiation, not just after backend creation.
type MilterServer struct {
	*milter.Server
	frameBytes  int
	connections int
	active      atomic.Int32
}

func (s *MilterServer) Serve(listener net.Listener) error {
	return s.Server.Serve(&admittedListener{Listener: listener, server: s})
}

type admittedListener struct {
	net.Listener
	server *MilterServer
}

func (l *admittedListener) Accept() (net.Conn, error) {
	for {
		conn, err := l.Listener.Accept()
		if err != nil {
			return nil, err
		}
		admitted := false
		for {
			active := l.server.active.Load()
			if active >= int32(l.server.connections) {
				break
			}
			if l.server.active.CompareAndSwap(active, active+1) {
				admitted = true
				break
			}
		}
		if !admitted {
			_ = conn.Close()
			continue
		}
		return &boundedConnection{Conn: conn, limit: uint32(l.server.frameBytes), headerUsed: 4, onClose: func() { l.server.active.Add(-1) }}, nil
	}
}

type boundedConnection struct {
	net.Conn
	limit      uint32
	header     [4]byte
	headerUsed int
	remaining  uint32
	onClose    func()
	once       sync.Once
	closeErr   error
}

func (c *boundedConnection) Read(data []byte) (int, error) {
	if len(data) == 0 {
		return 0, nil
	}
	if c.headerUsed == 4 && c.remaining == 0 {
		if _, err := io.ReadFull(c.Conn, c.header[:]); err != nil {
			return 0, err
		}
		c.remaining = binary.BigEndian.Uint32(c.header[:])
		if c.remaining == 0 || c.remaining > c.limit {
			return 0, errors.New("Milter frame outside configured limit")
		}
		c.headerUsed = 0
	}
	if c.headerUsed < 4 {
		n := copy(data, c.header[c.headerUsed:])
		c.headerUsed += n
		return n, nil
	}
	amount := min(uint64(len(data)), uint64(c.remaining))
	n, err := c.Conn.Read(data[:int(amount)])
	c.remaining -= uint32(n)
	return n, err
}

func (c *boundedConnection) Close() error {
	c.once.Do(func() {
		c.closeErr = c.Conn.Close()
		if c.onClose != nil {
			c.onClose()
		}
	})
	return c.closeErr
}
