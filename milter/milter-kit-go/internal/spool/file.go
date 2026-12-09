package spool

import (
	"crypto/sha256"
	"errors"
	"io"
	"os"
	"sync"
)

// File is mutable only during capture. Seal fixes both the RFC source and the
// BODY view. Readers borrow the file; its transaction owner alone calls Close.
type File struct {
	mu         sync.Mutex
	store      *Store
	fd         *os.File
	name       string
	owned      os.FileInfo
	bytes      int64
	bodyOffset int64
	sealed     bool
	closed     bool
	closeErr   error
	prefix     [32]byte
}

func (f *File) Write(data []byte) (int, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.closed || f.sealed {
		return 0, errors.New("spool source is not writable")
	}
	f.store.mu.Lock()
	if f.store.closed || int64(len(data)) > f.store.limits.FileBytes-f.bytes || int64(len(data)) > f.store.limits.Bytes-f.store.bytes {
		f.store.mu.Unlock()
		return 0, errors.New("spool byte quota exhausted")
	}
	f.store.bytes += int64(len(data))
	f.store.mu.Unlock()
	n, err := f.fd.Write(data)
	f.bytes += int64(n)
	f.store.mu.Lock()
	f.store.bytes -= int64(len(data) - n)
	f.store.mu.Unlock()
	if err == nil && n != len(data) {
		err = io.ErrShortWrite
	}
	return n, err
}

func (f *File) Seal(bodyOffset int64) error {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.closed || f.sealed || bodyOffset < 2 || bodyOffset > f.bytes {
		return errors.New("invalid spool seal")
	}
	hash := sha256.New()
	if n, err := io.Copy(hash, io.NewSectionReader(f.fd, 0, bodyOffset)); err != nil || n != bodyOffset {
		if err == nil {
			err = io.ErrUnexpectedEOF
		}
		return err
	}
	copy(f.prefix[:], hash.Sum(nil))
	if err := f.fd.Chmod(0400); err != nil {
		return err
	}
	f.bodyOffset, f.sealed = bodyOffset, true
	return nil
}

func (f *File) Name() string         { return f.name }
func (f *File) RawSize() int64       { return f.bytes } // immutable after Seal
func (f *File) BodyOffset() int64    { return f.bodyOffset }
func (f *File) PrefixHash() [32]byte { return f.prefix }
func (f *File) Size() int            { return int(f.bytes - f.bodyOffset) }

func (f *File) Open() (io.ReadCloser, error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.closed || !f.sealed {
		return nil, errors.New("spool source is not readable")
	}
	return io.NopCloser(io.NewSectionReader(f.fd, f.bodyOffset, f.bytes-f.bodyOffset)), nil
}

func (f *File) ReadAt(data []byte, offset int64) (int, error) { return f.fd.ReadAt(data, offset) }

func (f *File) Close() (result error) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.closed {
		return f.closeErr
	}
	defer func() { f.closeErr = result }()
	f.closed = true
	closeErr := f.fd.Close()
	current, err := f.store.root.Lstat(f.name)
	if err != nil || !os.SameFile(f.owned, current) {
		return errors.Join(closeErr, errors.New("spool source identity changed before cleanup"))
	}
	if err := f.store.root.Remove(f.name); err != nil {
		return errors.Join(closeErr, err)
	}
	f.store.mu.Lock()
	delete(f.store.files, f)
	f.store.bytes -= f.bytes
	f.store.mu.Unlock()
	return closeErr
}
