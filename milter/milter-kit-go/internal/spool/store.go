// Package spool owns bounded, transaction-scoped immutable message files.
// The directory is dedicated to one daemon and locked across its lifetime.
package spool

import (
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sync"
	"syscall"
)

var managedName = regexp.MustCompile(`^message-[0-9a-f]{32}\.eml$`)

const marker = "milter-kit-go spool v1\n"

type Limits struct {
	Bytes     int64
	Files     int
	FileBytes int64
}

type Store struct {
	mu     sync.Mutex
	root   *os.Root
	lock   *os.File
	limits Limits
	bytes  int64
	files  map[*File]struct{}
	closed bool
}

type Usage struct {
	Bytes int64
	Files int
}

// Open never cleans an unmarked directory. Once initialized, only regular
// files in our random-name namespace are reclaimed under the exclusive lock.
func Open(directory string, limits Limits) (*Store, error) {
	if !filepath.IsAbs(directory) || limits.Bytes < 1 || limits.Files < 1 || limits.FileBytes < 2 || limits.FileBytes > limits.Bytes {
		return nil, errors.New("invalid spool directory or limits")
	}
	if err := os.MkdirAll(directory, 0700); err != nil {
		return nil, err
	}
	info, err := os.Lstat(directory)
	if err != nil {
		return nil, err
	}
	if !info.IsDir() || info.Mode().Perm()&0022 != 0 {
		return nil, errors.New("spool must be a real directory without group/other write access")
	}
	root, err := os.OpenRoot(directory)
	if err != nil {
		return nil, err
	}
	fail := func(err error) (*Store, error) { _ = root.Close(); return nil, err }
	lock, err := root.OpenFile(".lock", os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW, 0600)
	if err != nil {
		return fail(err)
	}
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = lock.Close()
		return fail(fmt.Errorf("spool already in use: %w", err))
	}
	failLocked := func(err error) (*Store, error) { _ = lock.Close(); return fail(err) }
	data, err := readMarker(root)
	if errors.Is(err, os.ErrNotExist) {
		entries, readErr := os.ReadDir(directory)
		if readErr != nil {
			return failLocked(readErr)
		}
		for _, entry := range entries {
			if entry.Name() != ".lock" {
				return failLocked(errors.New("refusing to initialize nonempty unmarked spool"))
			}
		}
		file, createErr := root.OpenFile(".milter-kit-spool", os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
		if createErr != nil {
			return failLocked(createErr)
		}
		_, writeErr := io.WriteString(file, marker)
		closeErr := file.Close()
		if err := errors.Join(writeErr, closeErr); err != nil {
			return failLocked(err)
		}
	} else if err != nil || string(data) != marker {
		return failLocked(errors.New("invalid spool ownership marker"))
	}
	dir, err := root.Open(".")
	if err != nil {
		return failLocked(err)
	}
	entries, err := dir.ReadDir(-1)
	_ = dir.Close()
	if err != nil {
		return failLocked(err)
	}
	for _, entry := range entries {
		if !managedName.MatchString(entry.Name()) {
			continue
		}
		info, err := root.Lstat(entry.Name())
		if err != nil {
			return failLocked(err)
		}
		if !info.Mode().IsRegular() {
			return failLocked(errors.New("nonregular managed spool entry"))
		}
		if err := root.Remove(entry.Name()); err != nil {
			return failLocked(err)
		}
	}
	return &Store{root: root, lock: lock, limits: limits, files: make(map[*File]struct{})}, nil
}

func readMarker(root *os.Root) ([]byte, error) {
	file, err := root.OpenFile(".milter-kit-spool", os.O_RDONLY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() || info.Size() != int64(len(marker)) {
		return nil, errors.New("invalid spool ownership marker size or type")
	}
	data := make([]byte, len(marker))
	_, err = io.ReadFull(file, data)
	return data, err
}

func (s *Store) Usage() Usage {
	s.mu.Lock()
	defer s.mu.Unlock()
	return Usage{Bytes: s.bytes, Files: len(s.files)}
}

func (s *Store) Create() (*File, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed || len(s.files) >= s.limits.Files {
		return nil, errors.New("spool closed or file quota exhausted")
	}
	var nonce [16]byte
	if _, err := rand.Read(nonce[:]); err != nil {
		return nil, err
	}
	name := "message-" + hex.EncodeToString(nonce[:]) + ".eml"
	fd, err := s.root.OpenFile(name, os.O_CREATE|os.O_EXCL|os.O_RDWR, 0600)
	if err != nil {
		return nil, err
	}
	owned, err := fd.Stat()
	if err != nil {
		_ = fd.Close()
		_ = s.root.Remove(name)
		return nil, err
	}
	f := &File{store: s, fd: fd, name: name, owned: owned}
	s.files[f] = struct{}{}
	return f, nil
}

func (s *Store) Close() error {
	s.mu.Lock()
	if s.closed {
		s.mu.Unlock()
		return nil
	}
	s.closed = true
	files := make([]*File, 0, len(s.files))
	for file := range s.files {
		files = append(files, file)
	}
	s.mu.Unlock()
	var result error
	for _, file := range files {
		result = errors.Join(result, file.Close())
	}
	return errors.Join(result, s.root.Close(), s.lock.Close())
}
