package policyipc

import (
	"context"
	"encoding/json"
	"errors"
	"io"
	"net"
	"path/filepath"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestPersistentExchangeReusesConnection(t *testing.T) {
	client := serve(t, func(conn net.Conn, id string) {
		for i := 0; i < 3; i++ {
			if err := writeFrame(conn, resultFrame(id), 4096); err != nil {
				return
			}
			if i == 2 {
				return
			}
			data, err := readFrame(conn, 4096)
			if err != nil {
				return
			}
			var next envelope
			if json.Unmarshal(data, &next) != nil {
				return
			}
			id = next.ID
		}
	})
	if err := WithPool(1, time.Second)(client); err != nil {
		t.Fatal(err)
	}
	defer client.Close()
	for range 3 {
		if _, err := client.Exchange(context.Background(), testRequest(), nil); err != nil {
			t.Fatal(err)
		}
	}
}

func TestPoolExpiryPoisonAndAdmission(t *testing.T) {
	for _, mode := range []string{"expired", "closed", "unsolicited"} {
		t.Run(mode, func(t *testing.T) {
			path := filepath.Join(t.TempDir(), "pool.sock")
			listener, err := net.Listen("unix", path)
			if err != nil {
				t.Fatal(err)
			}
			defer listener.Close()
			ready := make(chan struct{})
			done := make(chan struct{})
			var accepts atomic.Int32
			go func() {
				defer close(done)
				for range 2 {
					conn, err := listener.Accept()
					if err != nil {
						return
					}
					accepts.Add(1)
					if mode == "closed" {
						_ = conn.Close()
					} else if mode == "unsolicited" {
						_, _ = conn.Write([]byte("x"))
						defer conn.Close()
					} else {
						defer conn.Close()
					}
					if accepts.Load() == 1 {
						close(ready)
					}
				}
			}()
			pool := &connectionPool{max: 1, idleFor: time.Second, all: make(map[net.Conn]struct{}), changed: make(chan struct{})}
			defer pool.close()
			ctx, cancel := context.WithTimeout(context.Background(), time.Second)
			defer cancel()
			conn, err := pool.acquire(ctx, path)
			if err != nil {
				t.Fatal(err)
			}
			<-ready
			wait, cancelWait := context.WithTimeout(ctx, 10*time.Millisecond)
			if _, err := pool.acquire(wait, path); !errors.Is(err, context.DeadlineExceeded) {
				t.Fatalf("admission did not wait: %v", err)
			}
			cancelWait()
			pool.release(conn, true)
			if mode == "expired" {
				pool.mu.Lock()
				pool.idle[0].since = time.Now().Add(-2 * time.Second)
				pool.mu.Unlock()
			}
			replacement, err := pool.acquire(ctx, path)
			if err != nil {
				t.Fatal(err)
			}
			if replacement == conn {
				t.Fatal("bad idle connection reused")
			}
			pool.release(replacement, false)
			<-done
			if accepts.Load() != 2 {
				t.Fatal("replacement did not dial exactly once")
			}
		})
	}
}

func TestPoolCloseWakesWaiters(t *testing.T) {
	pool := &connectionPool{max: 1, count: 1, idleFor: time.Second, all: make(map[net.Conn]struct{}), changed: make(chan struct{})}
	var workers sync.WaitGroup
	for range 8 {
		workers.Add(1)
		go func() {
			defer workers.Done()
			if _, err := pool.acquire(context.Background(), "/unused"); !errors.Is(err, net.ErrClosed) {
				t.Errorf("closed pool: %v", err)
			}
		}()
	}
	_ = pool.close()
	workers.Wait()
}

func TestIdleExpiryReleasesWorkerWithoutNewExchange(t *testing.T) {
	conn, worker := net.Pipe()
	defer worker.Close()
	pool := &connectionPool{max: 1, count: 1, idleFor: 10 * time.Millisecond, all: map[net.Conn]struct{}{conn: {}}, changed: make(chan struct{})}
	defer pool.close()
	pool.release(conn, true)
	_ = worker.SetReadDeadline(time.Now().Add(time.Second))
	if _, err := worker.Read(make([]byte, 1)); !errors.Is(err, io.EOF) {
		t.Fatalf("idle worker not released: %v", err)
	}
	pool.mu.Lock()
	defer pool.mu.Unlock()
	if pool.count != 0 || len(pool.all) != 0 || len(pool.idle) != 0 {
		t.Fatal("idle expiry leaked admission")
	}
}

func TestOldIdleTimerCannotCloseSubsequentLease(t *testing.T) {
	conn, worker := net.Pipe()
	defer worker.Close()
	pool := &connectionPool{max: 1, count: 1, idleFor: time.Minute, all: map[net.Conn]struct{}{conn: {}}, changed: make(chan struct{})}
	defer pool.close()
	previous := &idleConnection{conn: conn, since: time.Now()}
	// The connection was leased and returned again before the old timer's
	// callback acquired the lock. Only the new idle generation is registered.
	pool.release(conn, true)
	pool.expire(previous)
	pool.mu.Lock()
	defer pool.mu.Unlock()
	if pool.count != 1 || len(pool.all) != 1 || len(pool.idle) != 1 {
		t.Fatal("stale expiry closed a new lease")
	}
}
