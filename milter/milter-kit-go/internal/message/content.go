package message

import (
	"bytes"
	"errors"
	"io"
	"sync"
)

// BodyContent is immutable, reopenable BODY data. Ownership stays with the
// transaction, not with snapshots or stages borrowing it.
type BodyContent interface {
	Size() int
	Open() (io.ReadCloser, error)
}

func (s Snapshot) OpenBody() (io.ReadCloser, error) {
	if s.Content != nil {
		if s.Content.Size() < 0 {
			return nil, errors.New("negative body size")
		}
		reader, err := s.Content.Open()
		if err != nil {
			return nil, err
		}
		return &exactBodyReader{reader: io.LimitedReader{R: reader, N: int64(s.Content.Size())}, closer: reader}, nil
	}
	if s.BodyBytes > len(s.Body) {
		return nil, errors.New("body bytes were not retained")
	}
	return io.NopCloser(bytes.NewReader(s.Body)), nil
}

type exactBodyReader struct {
	reader io.LimitedReader
	closer io.Closer
}

func (r *exactBodyReader) Read(data []byte) (int, error) {
	n, err := r.reader.Read(data)
	if err == io.EOF && r.reader.N > 0 {
		err = io.ErrUnexpectedEOF
	}
	return n, err
}
func (r *exactBodyReader) Close() error { return r.closer.Close() }

// Resources binds stage-created files to the SMTP transaction. Abort, error,
// success and connection cleanup all close the same scope exactly once.
type Resources struct {
	mu      sync.Mutex
	closed  bool
	closers []io.Closer
}

func (r *Resources) Add(closer io.Closer) error {
	r.mu.Lock()
	if r.closed {
		r.mu.Unlock()
		return errors.Join(errors.New("message resources already closed"), closer.Close())
	}
	r.closers = append(r.closers, closer)
	r.mu.Unlock()
	return nil
}

func (r *Resources) Close() error {
	r.mu.Lock()
	if r.closed {
		r.mu.Unlock()
		return nil
	}
	r.closed = true
	closers := r.closers
	r.closers = nil
	r.mu.Unlock()
	var result error
	for i := len(closers) - 1; i >= 0; i-- {
		result = errors.Join(result, closers[i].Close())
	}
	return result
}
