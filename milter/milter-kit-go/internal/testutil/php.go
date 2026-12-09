// Package testutil contains standalone integration fixtures, never daemon code.
package testutil

import (
	"bufio"
	"context"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"testing"
	"time"
)

func PHPWorker(t *testing.T, root, mode string) string {
	t.Helper()
	php, err := exec.LookPath("php")
	if err != nil {
		if os.Getenv("MILTER_REQUIRE_PHP") == "1" {
			t.Fatal("qualification requires PHP CLI")
		}
		t.Skip("PHP CLI unavailable; set MILTER_REQUIRE_PHP=1 to forbid skipping")
	}
	_, file, _, _ := runtime.Caller(0)
	worker := filepath.Join(filepath.Dir(file), "..", "..", "tests", "ipc-v2", "worker.php")
	socket := filepath.Join(t.TempDir(), "worker.sock")
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	command := exec.CommandContext(ctx, php, worker, socket, root, mode)
	stdout, err := command.StdoutPipe()
	if err != nil {
		cancel()
		t.Fatal(err)
	}
	command.Stderr = os.Stderr
	if err := command.Start(); err != nil {
		cancel()
		t.Fatal(err)
	}
	t.Cleanup(func() { cancel(); _ = command.Wait() })
	if line, err := bufio.NewReader(stdout).ReadString('\n'); err != nil || line != "READY\n" {
		t.Fatalf("PHP worker not ready: %q, %v", line, err)
	}
	return socket
}
