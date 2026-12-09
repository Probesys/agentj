package spool

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"syscall"
	"testing"
	"time"
)

func TestWriteENOSPCReturnsReservationAndCleansSource(t *testing.T) {
	store := openTest(t, t.TempDir(), Limits{Bytes: 1024, FileBytes: 1024, Files: 1})
	file, err := store.Create()
	if err != nil {
		t.Fatal(err)
	}
	full, err := os.OpenFile("/dev/full", os.O_WRONLY, 0)
	if err != nil {
		t.Fatal(err)
	}
	// Inject a real kernel ENOSPC into the capture writer, retaining ownership
	// of the original managed path so normal cleanup is exercised as well.
	if err := file.fd.Close(); err != nil {
		t.Fatal(err)
	}
	file.fd = full
	if n, err := file.Write([]byte("body")); n != 0 || !errors.Is(err, syscall.ENOSPC) {
		t.Fatalf("expected kernel ENOSPC: %d, %v", n, err)
	}
	if got := store.Usage(); got.Bytes != 0 || got.Files != 1 {
		t.Fatalf("failed write leaked bytes: %+v", got)
	}
	if err := file.Close(); err != nil {
		t.Fatal(err)
	}
	if store.Usage() != (Usage{}) {
		t.Fatal("failed source leaked admission")
	}
}

func TestSpoolSIGKILLRecovery(t *testing.T) {
	if directory := os.Getenv("MILTER_SPOOL_CRASH_CHILD"); directory != "" {
		store, err := Open(directory, Limits{Bytes: 1024, FileBytes: 1024, Files: 1})
		if err != nil {
			t.Fatal(err)
		}
		file, err := store.Create()
		if err != nil {
			t.Fatal(err)
		}
		if _, err := file.Write([]byte("\r\npartial capture")); err != nil {
			t.Fatal(err)
		}
		fmt.Println(file.Name())
		for {
			time.Sleep(time.Hour)
		} // parent kills us without running cleanup
	}
	directory := t.TempDir()
	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	command := exec.CommandContext(ctx, os.Args[0], "-test.run=^TestSpoolSIGKILLRecovery$")
	command.Env = append(os.Environ(), "MILTER_SPOOL_CRASH_CHILD="+directory)
	command.Stderr = os.Stderr
	stdout, err := command.StdoutPipe()
	if err != nil {
		t.Fatal(err)
	}
	if err := command.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = command.Process.Kill(); _ = command.Wait() })
	line, err := bufio.NewReader(stdout).ReadString('\n')
	if err != nil {
		t.Fatal(err)
	}
	name := line[:len(line)-1]
	if !managedName.MatchString(name) {
		t.Fatalf("invalid child source %q", name)
	}
	path := filepath.Join(directory, name)
	if _, err := os.Stat(path); err != nil {
		t.Fatal(err)
	}
	if err := command.Process.Kill(); err != nil {
		t.Fatal(err)
	}
	if err := command.Wait(); err == nil {
		t.Fatal("child did not crash")
	}
	store := openTest(t, directory, Limits{Bytes: 1024, FileBytes: 1024, Files: 1})
	if _, err := os.Stat(path); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("crashed source survived locked recovery")
	}
	file, err := store.Create()
	if err != nil {
		t.Fatal("lock or admission not recovered:", err)
	}
	if err := file.Close(); err != nil {
		t.Fatal(err)
	}
}
