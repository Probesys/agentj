// Package mime7bit makes the RFC message body safe for SMTP without 8BITMIME.
package mime7bit

import (
	"context"
	"errors"
	"io"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	milter "github.com/d--j/go-milter"
)

type Stage struct {
	signing config.DKIMSign
	store   *spool.Store
	limits  message.Limits
}

func New(signing config.DKIMSign, store *spool.Store, limits message.Limits) *Stage {
	return &Stage{signing: signing, store: store, limits: limits}
}

func (*Stage) Name() string { return "mime-7bit" }

func (*Stage) RequiredActions() uint32 {
	return uint32(milter.OptAddHeader | milter.OptChangeHeader | milter.OptChangeBody)
}

func (s *Stage) ShouldRun(policyChanged bool) bool {
	return s.signing.ShouldSign(policyChanged)
}

func (s *Stage) Run(ctx context.Context, _ message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	headers, err := messageMIMEHeaders(snapshot.Headers)
	if err != nil {
		return pipeline.Result{}, err
	}
	body, err := snapshot.OpenBody()
	if err != nil {
		return pipeline.Result{}, err
	}
	defer body.Close()
	output := rewrite{ctx: ctx, snapshot: snapshot, store: s.store, remaining: int64(s.limits.MessageBytes) - 2}
	defer output.close()

	p := parser{
		input:          newBodyLines(ctx, body),
		output:         &output,
		maxHeaderBytes: s.limits.HeaderBytes,
	}
	if p.maxHeaderBytes <= 0 {
		p.maxHeaderBytes = s.limits.MessageBytes
	}
	if err := p.entity(headers, "text/plain", 0, false); err != nil {
		return pipeline.Result{}, err
	}
	changes := p.rootChanges
	if output.writer != nil {
		body, err := output.finish(p.input.offset)
		if err != nil {
			return pipeline.Result{}, err
		}
		changes = append(changes, body)
	}
	return pipeline.Result{Decision: pipeline.Continue, Mutations: changes}, nil
}

func messageMIMEHeaders(headers []message.Header) (mimeHeaders, error) {
	var result mimeHeaders
	for _, header := range headers {
		if !result.selectField(strings.ToLower(header.Name), field{value: string(header.Value)}) {
			return mimeHeaders{}, errors.New("duplicate top-level MIME field")
		}
	}
	return result, nil
}

type contextReader struct {
	ctx context.Context
	io.Reader
}

func (r contextReader) Read(data []byte) (int, error) {
	if err := r.ctx.Err(); err != nil {
		return 0, err
	}
	return r.Reader.Read(data)
}
