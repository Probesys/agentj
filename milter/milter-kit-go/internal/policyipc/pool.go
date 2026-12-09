package policyipc

import (
	"context"
	"errors"
	"net"
	"sync"
	"syscall"
	"time"
)

type idleConnection struct {
	conn  net.Conn
	since time.Time
	timer *time.Timer
}
type connectionPool struct {
	mu      sync.Mutex
	max     int
	idleFor time.Duration
	count   int
	all     map[net.Conn]struct{}
	idle    []*idleConnection
	changed chan struct{}
	closed  bool
}

type Option func(*Client) error

// WithPool is explicit opt-in: each idle persistent connection may occupy one
// prefork PHP process. Capacity must be coordinated with the worker service.
func WithPool(connections int, idleFor time.Duration) Option {
	return func(c *Client) error {
		if connections < 1 || connections > 1024 || idleFor <= 0 || idleFor > time.Minute {
			return errors.New("invalid IPC v2 pool bounds")
		}
		c.pool = &connectionPool{max: connections, idleFor: idleFor, all: make(map[net.Conn]struct{}), changed: make(chan struct{})}
		return nil
	}
}

func (p *connectionPool) signal() { close(p.changed); p.changed = make(chan struct{}) }

func (p *connectionPool) acquire(ctx context.Context, socket string) (net.Conn, error) {
	for {
		if err := ctx.Err(); err != nil {
			return nil, err
		}
		p.mu.Lock()
		if p.closed {
			p.mu.Unlock()
			return nil, net.ErrClosed
		}
		if len(p.idle) > 0 {
			index := len(p.idle) - 1
			candidate := p.idle[index]
			p.idle = p.idle[:index]
			if candidate.timer != nil {
				candidate.timer.Stop()
			}
			p.mu.Unlock()
			if time.Since(candidate.since) < p.idleFor && connectionIdle(candidate.conn) {
				return candidate.conn, nil
			}
			p.release(candidate.conn, false)
			continue // safe: no evaluation has started on this lease
		}
		if p.count < p.max {
			p.count++
			p.mu.Unlock()
			conn, err := (&net.Dialer{}).DialContext(ctx, "unix", socket)
			p.mu.Lock()
			if p.closed {
				p.mu.Unlock()
				if conn != nil {
					_ = conn.Close()
				}
				return nil, net.ErrClosed
			}
			if err != nil {
				p.count--
				p.signal()
				p.mu.Unlock()
				return nil, err
			}
			p.all[conn] = struct{}{}
			p.mu.Unlock()
			return conn, nil
		}
		changed := p.changed
		p.mu.Unlock()
		select {
		case <-ctx.Done():
			return nil, ctx.Err()
		case <-changed:
		}
	}
}

func (p *connectionPool) release(conn net.Conn, reusable bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.closed {
		_ = conn.Close()
		return
	}
	if _, ok := p.all[conn]; !ok {
		_ = conn.Close()
		return
	}
	if reusable {
		idle := &idleConnection{conn: conn, since: time.Now()}
		p.idle = append(p.idle, idle)
		idle.timer = time.AfterFunc(p.idleFor, func() { p.expire(idle) })
	} else {
		_ = conn.Close()
		delete(p.all, conn)
		p.count--
	}
	p.signal()
}

// Expire only this idle generation. A timer already running when acquire
// stops it must never close the same connection's subsequent active lease.
func (p *connectionPool) expire(candidate *idleConnection) {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.closed {
		return
	}
	for index, idle := range p.idle {
		if idle != candidate {
			continue
		}
		p.idle = append(p.idle[:index], p.idle[index+1:]...)
		_ = idle.conn.Close()
		delete(p.all, idle.conn)
		p.count--
		p.signal()
		return
	}
}

// Probe only idle Unix descriptors, without consuming bytes or waiting. EOF,
// peer errors and unsolicited/trailing bytes poison the connection. A close
// racing this probe can still fail the exchange: never retry after writing.
func connectionIdle(conn net.Conn) bool {
	unix, ok := conn.(*net.UnixConn)
	if !ok {
		return false
	}
	raw, err := unix.SyscallConn()
	if err != nil {
		return false
	}
	healthy := false
	err = raw.Control(func(fd uintptr) {
		var data [1]byte
		_, _, readErr := syscall.Recvfrom(int(fd), data[:], syscall.MSG_PEEK|syscall.MSG_DONTWAIT)
		healthy = errors.Is(readErr, syscall.EAGAIN) || errors.Is(readErr, syscall.EWOULDBLOCK)
	})
	return err == nil && healthy
}

func (p *connectionPool) close() error {
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.closed {
		return nil
	}
	p.closed = true
	for _, idle := range p.idle {
		if idle.timer != nil {
			idle.timer.Stop()
		}
	}
	var err error
	for conn := range p.all {
		err = errors.Join(err, conn.Close())
	}
	p.all = nil
	p.idle = nil
	p.count = 0
	close(p.changed)
	return err
}

func (c *Client) Close() error {
	if c.pool != nil {
		return c.pool.close()
	}
	return nil
}
