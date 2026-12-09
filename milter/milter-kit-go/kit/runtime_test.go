package kit

import (
	"context"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	milter "github.com/d--j/go-milter"
)

func TestUnixSocketCleanupOnlyRemovesOwnedSocket(t *testing.T) {
	path := filepath.Join(t.TempDir(), "milter.sock")
	listener, cleanup, err := listen("unix:" + path)
	if err != nil {
		t.Fatal(err)
	}
	info, err := os.Lstat(path)
	if err != nil || info.Mode().Perm() != 0o660 {
		t.Fatalf("unexpected socket mode: %v, %v", info, err)
	}
	if _, _, err := listen("unix:" + path); err == nil {
		t.Fatal("overwrote active Unix socket")
	}
	if err := os.Remove(path); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte("replacement"), 0o600); err != nil {
		t.Fatal(err)
	}
	cleanup()
	if content, err := os.ReadFile(path); err != nil || string(content) != "replacement" {
		t.Fatalf("cleanup removed unrelated path: %q, %v", content, err)
	}
	_ = listener.Close()
}

func TestServeCancellationDrainsBothListeners(t *testing.T) {
	dir := t.TempDir()
	listeners := []Listener{
		passthrough("before", filepath.Join(dir, "before.sock")),
		passthrough("after", filepath.Join(dir, "after.sock")),
	}
	for i := range listeners {
		listeners[i].Config.Limits.Connections = 1
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	done := make(chan error, 1)
	go func() { done <- ServeListeners(ctx, listeners, nil) }()

	var sessions []*milter.ClientSession
	for _, listener := range listeners {
		path := strings.TrimPrefix(listener.Config.Listen, "unix:")
		client := milter.NewClient("unix", path, milter.WithReadTimeout(time.Second))
		deadline := time.Now().Add(5 * time.Second)
		for {
			session, err := client.Session(nil)
			if err == nil {
				t.Cleanup(func() { _ = session.Close() })
				sessions = append(sessions, session)
				break
			}
			select {
			case err := <-done:
				t.Fatalf("runtime stopped early: %v", err)
			default:
			}
			if time.Now().After(deadline) {
				t.Fatalf("%s listener did not negotiate: %v", listener.Name, err)
			}
			time.Sleep(10 * time.Millisecond)
		}
		if extra, err := client.Session(nil); err == nil {
			_ = extra.Close()
			t.Fatalf("%s listener admitted more than one connection", listener.Name)
		}
	}

	cancel()
	for _, listener := range listeners {
		path := strings.TrimPrefix(listener.Config.Listen, "unix:")
		deadline := time.Now().Add(3 * time.Second)
		for {
			conn, err := net.DialTimeout("unix", path, 100*time.Millisecond)
			if err != nil {
				break
			}
			conn.Close()
			if time.Now().After(deadline) {
				t.Fatalf("%s listener kept accepting after cancellation", listener.Name)
			}
			time.Sleep(10 * time.Millisecond)
		}
	}
	for i, session := range sessions {
		select {
		case err := <-done:
			t.Fatalf("runtime returned before draining %s listener: %v", listeners[i].Name, err)
		default:
		}
		if err := session.Close(); err != nil {
			t.Fatalf("%s session was not drained: %v", listeners[i].Name, err)
		}
	}
	select {
	case err := <-done:
		if err != nil {
			t.Fatal(err)
		}
	case <-time.After(12 * time.Second):
		t.Fatal("runtime did not stop")
	}
	for _, listener := range listeners {
		assertMissingSocket(t, strings.TrimPrefix(listener.Config.Listen, "unix:"))
	}
}

func TestServeReleasesSpoolAfterTCPBindFailure(t *testing.T) {
	busy, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer busy.Close()

	dir := t.TempDir()
	first := passthrough("first", filepath.Join(dir, "first.sock"))
	first.Config.Spool.Directory = filepath.Join(dir, "spool")
	second := Listener{Name: "busy", Config: Config{Listen: "tcp:" + busy.Addr().String(), Pipeline: []string{"passthrough"}}}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	if err := ServeListeners(ctx, []Listener{first, second}, nil); err == nil || !strings.Contains(err.Error(), `listener "busy"`) {
		t.Fatalf("want named TCP bind error, got %v", err)
	}
	assertMissingSocket(t, strings.TrimPrefix(first.Config.Listen, "unix:"))
	store, err := spool.Open(first.Config.Spool.Directory, spool.Limits{Bytes: 1024, FileBytes: 1024, Files: 1})
	if err != nil {
		t.Fatalf("startup did not release its spool: %v", err)
	}
	if err := store.Close(); err != nil {
		t.Fatal(err)
	}
}

func TestServeRollsBackWhenSecondListenerCannotBind(t *testing.T) {
	dir := t.TempDir()
	first := filepath.Join(dir, "first.sock")
	busy := filepath.Join(dir, "busy.sock")
	// Keep the conflicting socket open; the failed startup must not remove it.
	other, err := net.Listen("unix", busy)
	if err != nil {
		t.Fatal(err)
	}
	defer other.Close()
	listeners := []Listener{passthrough("first", first), passthrough("busy", busy)}
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	if err := ServeListeners(ctx, listeners, nil); err == nil || !strings.Contains(err.Error(), `listener "busy"`) {
		t.Fatalf("want named bind error, got %v", err)
	}
	assertMissingSocket(t, first)
	connection, err := net.Dial("unix", busy)
	if err != nil {
		t.Fatalf("conflicting socket was disturbed: %v", err)
	}
	connection.Close()
}

func TestCheckValidatesSecondListenerSigningKey(t *testing.T) {
	dir := t.TempDir()
	first, second := filepath.Join(dir, "first.sock"), filepath.Join(dir, "second.sock")
	listeners := []Listener{passthrough("first", first), {
		Name: "second",
		Config: Config{
			Listen:   "unix:" + second,
			Pipeline: []string{"dkim-sign"},
			Spool:    Spool{Directory: filepath.Join(dir, "spool")},
			DKIMSign: Signing{Domain: "example.test", Selector: "mail", PrivateKey: filepath.Join(dir, "missing.pem")},
		},
	}}
	err := CheckListeners(listeners)
	if err == nil || !strings.Contains(err.Error(), `listener "second": dkim-sign`) {
		t.Fatalf("want named signing error, got %v", err)
	}
	assertMissingSocket(t, first)
	assertMissingSocket(t, second)
	assertMissingSocket(t, listeners[1].Config.Spool.Directory)
}

func passthrough(name, path string) Listener {
	return Listener{Name: name, Config: Config{Listen: "unix:" + path, Pipeline: []string{"passthrough"}}}
}

func assertMissingSocket(t *testing.T, path string) {
	t.Helper()
	if _, err := os.Lstat(path); !os.IsNotExist(err) {
		t.Fatalf("unexpected path %s: %v", path, err)
	}
}
