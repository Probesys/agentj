package spool

import (
	"bytes"
	"io"
	"os"
	"path/filepath"
	"sync"
	"testing"
)

func openTest(t *testing.T, dir string, limits Limits) *Store {
	t.Helper()
	store, err := Open(dir, limits)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		if err := store.Close(); err != nil {
			t.Error(err)
		}
	})
	return store
}

func TestCaptureSealAndQuotas(t *testing.T) {
	store := openTest(t, t.TempDir(), Limits{Bytes: 16, Files: 2, FileBytes: 8})
	a, _ := store.Create()
	b, _ := store.Create()
	if _, err := store.Create(); err == nil {
		t.Fatal("file quota bypassed")
	}
	if _, err := a.Open(); err == nil {
		t.Fatal("unsealed file was readable")
	}
	if _, err := a.Write(bytes.Repeat([]byte{'x'}, 9)); err == nil || store.Usage().Bytes != 0 {
		t.Fatal("file quota failed or leaked reservation")
	}
	if _, err := a.Write([]byte("\r\nabcdef")); err != nil {
		t.Fatal(err)
	}
	if _, err := b.Write([]byte("\r\n123456")); err != nil {
		t.Fatal(err)
	}
	if err := a.Seal(2); err != nil {
		t.Fatal(err)
	}
	if _, err := a.Write([]byte("x")); err == nil {
		t.Fatal("sealed source changed")
	}
	reader, err := a.Open()
	if err != nil {
		t.Fatal(err)
	}
	body, err := io.ReadAll(reader)
	_ = reader.Close()
	if err != nil || string(body) != "abcdef" || a.Size() != 6 {
		t.Fatalf("incorrect body %q: %v", body, err)
	}
	if err := a.Close(); err != nil {
		t.Fatal(err)
	}
	if got := store.Usage(); got.Bytes != 8 || got.Files != 1 {
		t.Fatalf("lost quota accounting: %+v", got)
	}
	if err := b.Close(); err != nil {
		t.Fatal(err)
	}
	if got := store.Usage(); got != (Usage{}) {
		t.Fatalf("spool leaked: %+v", got)
	}
}

func TestLockAndCrashRecoveryPreserveUnrelatedFiles(t *testing.T) {
	dir := t.TempDir()
	limits := Limits{Bytes: 1024, Files: 4, FileBytes: 512}
	store, err := Open(dir, limits)
	if err != nil {
		t.Fatal(err)
	}
	file, err := store.Create()
	if err != nil {
		t.Fatal(err)
	}
	if _, err := Open(dir, limits); err == nil {
		t.Fatal("two daemons acquired the spool")
	}
	if _, err := os.Stat(filepath.Join(dir, file.Name())); err != nil {
		t.Fatal("second daemon touched active file")
	}
	if err := store.Close(); err != nil {
		t.Fatal(err)
	}
	orphan := filepath.Join(dir, "message-0123456789abcdef0123456789abcdef.eml")
	if err := os.WriteFile(orphan, []byte("crashed capture"), 0600); err != nil {
		t.Fatal(err)
	}
	foreign := filepath.Join(dir, "operator-note")
	if err := os.WriteFile(foreign, []byte("keep"), 0600); err != nil {
		t.Fatal(err)
	}
	reopened := openTest(t, dir, limits)
	if _, err := os.Stat(orphan); !os.IsNotExist(err) {
		t.Fatal("managed orphan not reclaimed")
	}
	if data, err := os.ReadFile(foreign); err != nil || string(data) != "keep" {
		t.Fatal("unrelated entry modified")
	}
	if reopened.Usage() != (Usage{}) {
		t.Fatal("recovery reserved nonexistent bytes")
	}
}

func TestUnmarkedAndSymlinkedDirectoriesAreNotCleaned(t *testing.T) {
	dir := t.TempDir()
	limits := Limits{Bytes: 1024, Files: 4, FileBytes: 512}
	foreign := filepath.Join(dir, "message-0123456789abcdef0123456789abcdef.eml")
	if err := os.WriteFile(foreign, []byte("not ours"), 0600); err != nil {
		t.Fatal(err)
	}
	if _, err := Open(dir, limits); err == nil {
		t.Fatal("unmarked nonempty directory accepted")
	}
	if _, err := os.Stat(foreign); err != nil {
		t.Fatal("unmarked file deleted")
	}
	link := filepath.Join(t.TempDir(), "linked")
	if err := os.Symlink(dir, link); err != nil {
		t.Fatal(err)
	}
	if _, err := Open(link, limits); err == nil {
		t.Fatal("symlinked directory accepted")
	}
}

func TestConcurrentAdmissionAndCleanup(t *testing.T) {
	store := openTest(t, t.TempDir(), Limits{Bytes: 64, Files: 4, FileBytes: 32})
	var workers sync.WaitGroup
	for range 16 {
		workers.Add(1)
		go func() {
			defer workers.Done()
			for range 20 {
				file, err := store.Create()
				if err != nil {
					continue
				}
				_, _ = file.Write(bytes.Repeat([]byte{'x'}, 32))
				usage := store.Usage()
				if usage.Bytes > 64 || usage.Files > 4 {
					t.Errorf("quota exceeded: %+v", usage)
				}
				if err := file.Close(); err != nil {
					t.Error(err)
				}
			}
		}()
	}
	workers.Wait()
	if store.Usage() != (Usage{}) {
		t.Fatal("concurrent spool leak")
	}
}
