// Package policyipc implements the on-demand IPC v2 proposal transport.
// It does not parse MIME, run business policy, or emit Milter actions.
package policyipc

import (
	"bytes"
	"errors"
	"io"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
)

const Version = 2

// Limits bound a single exchange, independently of the worker implementation.
type Limits struct {
	FrameBytes   int
	PayloadBytes int64
	MessageBytes int64
	Patches      int
	Mutations    int
}

func DefaultLimits() Limits {
	return Limits{FrameBytes: 256 << 10, PayloadBytes: 1 << 20, MessageBytes: 25 << 20, Patches: 1000, Mutations: 11500}
}

func (l Limits) validate() error {
	if l.FrameBytes < 256 || l.FrameBytes > 1<<20 || l.PayloadBytes < 1 || l.PayloadBytes > 100<<20 ||
		l.MessageBytes < 2 || l.MessageBytes > 100<<20 || l.Patches < 1 || l.Patches > 1000 || l.Mutations < 1 || l.Mutations > 11500 {
		return errors.New("IPC v2 limits outside supported range")
	}
	return nil
}

// Source describes an immutable RFC 5322 file. BodyOffset follows the blank
// separating CRLF; policy patches cannot change the root header block.
type Source struct {
	Size       int64 `json:"size"`
	BodyOffset int64 `json:"body_offset"`
}

type Metadata struct {
	Sender       string           `json:"sender"`
	Recipients   []string         `json:"recipients"`
	Headers      []message.Header `json:"headers"`
	LeadingSpace bool             `json:"leading_space"`
}

type Request struct {
	Context message.Context `json:"context"`
	Message Metadata        `json:"message"`
	Source  Source          `json:"source"`
}

// File is a basename below the worker's configured shared source directory,
// never an arbitrary path. Its lifetime is owned by the caller, not the client.
type File struct {
	Name string `json:"name"`
}

type patch struct {
	Start  int64 `json:"start"`
	End    int64 `json:"end"`
	Length int64 `json:"length"`
}

func (p *patch) UnmarshalJSON(data []byte) error {
	var fields struct {
		Start  *int64 `json:"start"`
		End    *int64 `json:"end"`
		Length *int64 `json:"length"`
	}
	if err := decodeStrict(data, &fields); err != nil {
		return err
	}
	if fields.Start == nil || fields.End == nil || fields.Length == nil {
		return errors.New("missing IPC v2 patch fields")
	}
	*p = patch{Start: *fields.Start, End: *fields.End, Length: *fields.Length}
	return nil
}

type Result struct {
	Decision  pipeline.Decision
	Mutations []message.Mutation
	Body      *BodyEdits // nil when the policy did not propose body changes
}

// BodyEdits retains only bounded replacement bytes and positions, not a copy
// of the source. There are no exported fields that can invalidate its ranges.
type BodyEdits struct {
	source  Source
	patches []patch
	payload []byte
}

func (b *BodyEdits) Size() int {
	size := b.source.Size - b.source.BodyOffset
	for _, p := range b.patches {
		size += p.Length - (p.End - p.Start)
	}
	return int(size)
}

// Reader streams the final BODY, excluding root headers. The caller must keep
// the immutable source open until this reader has been fully consumed.
func (b *BodyEdits) Reader(source io.ReaderAt) io.Reader {
	readers := make([]io.Reader, 0, len(b.patches)*2+1)
	cursor, used := b.source.BodyOffset, int64(0)
	for _, p := range b.patches {
		readers = append(readers, newExactSection(source, cursor, p.Start-cursor), bytes.NewReader(b.payload[used:used+p.Length]))
		cursor, used = p.End, used+p.Length
	}
	return io.MultiReader(append(readers, newExactSection(source, cursor, b.source.Size-cursor))...)
}

type exactSection struct {
	reader *io.SectionReader
	left   int64
}

func newExactSection(source io.ReaderAt, offset, size int64) *exactSection {
	return &exactSection{reader: io.NewSectionReader(source, offset, size), left: size}
}

func (s *exactSection) Read(data []byte) (int, error) {
	n, err := s.reader.Read(data)
	s.left -= int64(n)
	if err == io.EOF && s.left > 0 {
		err = io.ErrUnexpectedEOF
	}
	return n, err
}

func validateSource(s Source, limits Limits) error {
	if s.BodyOffset < 2 || s.Size < s.BodyOffset || s.Size > limits.MessageBytes {
		return errors.New("invalid IPC v2 source size or body offset")
	}
	return nil
}

func validateProposals(decision pipeline.Decision, mutations []message.Mutation, patches []patch, payloadBytes int64, source Source, limits Limits, offered bool) error {
	switch decision {
	case pipeline.Continue, pipeline.Accept, pipeline.Reject, pipeline.Tempfail, pipeline.Discard:
	default:
		return errors.New("unknown IPC v2 decision")
	}
	if len(mutations) > limits.Mutations || len(patches) > limits.Patches || payloadBytes < 0 || payloadBytes > limits.PayloadBytes {
		return errors.New("IPC v2 proposal exceeds limits")
	}
	if decision != pipeline.Continue && decision != pipeline.Accept && (len(mutations) != 0 || len(patches) != 0 || payloadBytes != 0) {
		return errors.New("terminal IPC v2 decision contains edits")
	}
	if !offered && (len(patches) != 0 || payloadBytes != 0) {
		return errors.New("body edits before source was offered")
	}
	cursor, used, output := source.BodyOffset, int64(0), source.Size
	var previousStart int64 = -1
	for _, p := range patches {
		if p.Start < cursor || p.Start <= previousStart || p.End < p.Start || p.End > source.Size ||
			p.Length < 0 || p.Length > payloadBytes-used || (p.Start == p.End && p.Length == 0) {
			return errors.New("invalid IPC v2 patch range or length")
		}
		output += p.Length - (p.End - p.Start)
		cursor, used, previousStart = p.End, used+p.Length, p.Start
	}
	if used != payloadBytes || output > limits.MessageBytes {
		return errors.New("IPC v2 payload mismatch or oversized final source")
	}
	return nil
}
