package mime7bit

import (
	"bufio"
	"bytes"
	"context"
	"encoding/base64"
	"errors"
	"io"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
)

const bufferSize = 32 << 10

// rewrite streams ordered edits over a second reader. It opens that reader
// and allocates an output only when a byte in the body actually changes.
type rewrite struct {
	ctx       context.Context
	snapshot  message.Snapshot
	store     *spool.Store
	input     io.ReadCloser
	source    *bufio.Reader
	writer    *bufio.Writer
	hasher    *signing.BodyHasher
	position  int64
	remaining int64
	file      *spool.File
	memory    bytes.Buffer
}

func (r *rewrite) close() {
	if r.input != nil {
		_ = r.input.Close()
	}
	if r.hasher != nil {
		_ = r.hasher.Close()
	}
}

func (r *rewrite) copyUntil(offset int64) error {
	if r.input == nil {
		var err error
		r.input, err = r.snapshot.OpenBody()
		if err != nil {
			return err
		}
		if r.store != nil {
			if r.snapshot.Resources == nil {
				return errors.New("MIME rewrite requires transaction resources")
			}
			r.file, err = r.store.Create()
			if err != nil {
				return err
			}
			if err := r.snapshot.Resources.Add(r.file); err != nil {
				return err
			}
			// This file is used only as a reopened BODY source.
			if _, err := io.WriteString(r.file, "\r\n"); err != nil {
				return err
			}
		}
		r.hasher, err = signing.NewBodyHasher()
		if err != nil {
			return err
		}
		r.source = bufio.NewReaderSize(contextReader{r.ctx, r.input}, bufferSize)
		r.writer = bufio.NewWriterSize(io.MultiWriter(r, r.hasher), bufferSize)
	}
	if offset < r.position {
		return errors.New("overlapping MIME edits")
	}
	if _, err := io.CopyN(r.writer, r.source, offset-r.position); err != nil {
		return err
	}
	r.position = offset
	return nil
}

func (r *rewrite) Write(data []byte) (int, error) {
	if int64(len(data)) > r.remaining {
		return 0, errors.New("7-bit MIME body exceeds message size limit")
	}
	r.remaining -= int64(len(data))
	if r.file != nil {
		return r.file.Write(data)
	}
	return r.memory.Write(data)
}

func (r *rewrite) header(start, end int64, value string) error {
	if err := r.copyUntil(start); err != nil {
		return err
	}
	if _, err := io.CopyN(io.Discard, r.source, end-start); err != nil {
		return err
	}
	r.position = end
	_, err := r.writer.WriteString(value)
	return err
}

func (r *rewrite) encode(start, end int64, trailingCRLF bool) error {
	if err := r.copyUntil(start); err != nil {
		return err
	}
	// Base64 preserves even binary octets and cannot synthesize a MIME
	// delimiter. The final separator before a boundary stays outside the part.
	const decodedLine = 57
	var decoded [decodedLine]byte
	var encoded [76]byte
	for remaining := end - start; remaining > 0; {
		amount := int(min(remaining, decodedLine))
		if _, err := io.ReadFull(r.source, decoded[:amount]); err != nil {
			return err
		}
		size := base64.StdEncoding.EncodedLen(amount)
		base64.StdEncoding.Encode(encoded[:size], decoded[:amount])
		if _, err := r.writer.Write(encoded[:size]); err != nil {
			return err
		}
		remaining -= int64(amount)
		if remaining > 0 || trailingCRLF {
			if _, err := r.writer.WriteString("\r\n"); err != nil {
				return err
			}
		}
	}
	r.position = end
	return nil
}

func (r *rewrite) finish(end int64) (message.Mutation, error) {
	if err := r.copyUntil(end); err != nil {
		return message.Mutation{}, err
	}
	if err := r.writer.Flush(); err != nil {
		return message.Mutation{}, err
	}
	digest, err := r.hasher.Finish()
	if err != nil {
		return message.Mutation{}, err
	}
	replacement := message.Mutation{Type: "replace-body", RelaxedBodySHA256: digest}
	if r.file != nil {
		if err := r.file.Seal(2); err != nil {
			return message.Mutation{}, err
		}
		replacement.Content = r.file
	} else {
		replacement.Body = r.memory.Bytes()
	}
	return replacement, nil
}
