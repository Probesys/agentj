// Package policyv2 adapts bounded IPC proposals to the validated pipeline.
package policyv2

import (
	"context"
	"crypto/sha256"
	"errors"
	"io"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyipc"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
)

type Stage struct {
	client  *policyipc.Client
	store   *spool.Store
	timeout time.Duration
	slots   chan struct{}
}

func New(client *policyipc.Client, store *spool.Store, timeout time.Duration, concurrency int) (*Stage, error) {
	if client == nil || store == nil || timeout <= 0 || concurrency < 1 || concurrency > 1024 {
		return nil, errors.New("invalid IPC v2 stage dependencies or admission limit")
	}
	return &Stage{client: client, store: store, timeout: timeout, slots: make(chan struct{}, concurrency)}, nil
}

func (*Stage) Name() string            { return "external-policy" }
func (*Stage) RequiredActions() uint32 { return 0x7f }

func (s *Stage) Run(ctx context.Context, meta message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	ctx, cancel := context.WithTimeout(ctx, s.timeout)
	defer cancel()
	select {
	case s.slots <- struct{}{}:
	case <-ctx.Done():
		return pipeline.Result{}, ctx.Err()
	}
	defer func() { <-s.slots }() // release before assembly, DKIM and replay
	if snapshot.Content == nil || snapshot.Resources == nil {
		return pipeline.Result{}, errors.New("IPC v2 requires transaction-scoped body capture")
	}
	hash := sha256.New()
	var prefixSize int64
	for _, header := range snapshot.Headers {
		line := message.HeaderLine(header)
		_, _ = hash.Write(line)
		prefixSize += int64(len(line))
	}
	_, _ = hash.Write([]byte("\r\n"))
	prefixSize += 2
	var prefixHash [32]byte
	copy(prefixHash[:], hash.Sum(nil))
	var source *spool.File
	if captured, ok := snapshot.Content.(*spool.File); ok && captured.BodyOffset() == prefixSize && captured.PrefixHash() == prefixHash {
		source = captured
	}
	request := policyipc.Request{Context: meta, Message: policyipc.Metadata{Sender: snapshot.Sender, Recipients: snapshot.Recipients, Headers: snapshot.Headers, LeadingSpace: snapshot.LeadingSpace},
		Source: policyipc.Source{Size: prefixSize + int64(snapshot.Content.Size()), BodyOffset: prefixSize}}
	result, err := s.client.Exchange(ctx, request, func(ctx context.Context) (policyipc.File, error) {
		if source != nil {
			return policyipc.File{Name: source.Name()}, nil
		}
		file, err := s.store.Create()
		if err != nil {
			return policyipc.File{}, err
		}
		if err := snapshot.Resources.Add(file); err != nil {
			return policyipc.File{}, err
		}
		for _, header := range snapshot.Headers {
			if _, err := file.Write(message.HeaderLine(header)); err != nil {
				return policyipc.File{}, err
			}
		}
		if _, err := file.Write([]byte("\r\n")); err != nil {
			return policyipc.File{}, err
		}
		reader, err := snapshot.OpenBody()
		if err != nil {
			return policyipc.File{}, err
		}
		_, copyErr := io.CopyBuffer(file, &contextReader{ctx: ctx, reader: reader}, make([]byte, 32<<10))
		if err := errors.Join(copyErr, reader.Close()); err != nil {
			return policyipc.File{}, err
		}
		if file.RawSize() != request.Source.Size {
			return policyipc.File{}, errors.New("body source size changed")
		}
		if err := file.Seal(prefixSize); err != nil {
			return policyipc.File{}, err
		}
		source = file
		return policyipc.File{Name: file.Name()}, nil
	})
	if err != nil {
		return pipeline.Result{}, err
	}
	mutations := result.Mutations
	if result.Body != nil {
		size := result.Body.Size()
		mutations = append([]message.Mutation{{Type: "replace-body", Content: &patchedBody{edits: result.Body, source: source, size: size}}}, mutations...)
	}
	return pipeline.Result{Decision: result.Decision, Mutations: mutations}, nil
}

type contextReader struct {
	ctx    context.Context
	reader io.Reader
}

func (r *contextReader) Read(data []byte) (int, error) {
	if err := r.ctx.Err(); err != nil {
		return 0, err
	}
	return r.reader.Read(data)
}

type patchedBody struct {
	edits  *policyipc.BodyEdits
	source io.ReaderAt
	size   int
}

func (b *patchedBody) Size() int { return b.size }
func (b *patchedBody) Open() (io.ReadCloser, error) {
	return io.NopCloser(b.edits.Reader(b.source)), nil
}
