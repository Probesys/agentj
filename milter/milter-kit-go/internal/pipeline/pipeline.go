package pipeline

import (
	"bytes"
	"context"
	"fmt"
	"slices"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

// Stage does not write to the MTA. It returns a decision and proposed mutations.
// The engine validates every proposal before the transport emits any action.
type Stage interface {
	Name() string
	Run(context.Context, message.Context, message.Snapshot) (Result, error)
}

// VerificationFeed receives only the original incoming bytes. It is closed at
// EOM before policy mutations so DKIM always authenticates the sender's mail.
type VerificationFeed interface {
	Header(string, []byte) error
	EndHeaders() error
	Body([]byte) error
	Finish() (message.DKIMVerifier, error)
	Abort()
}

type streamingStage interface {
	NewVerificationFeed() VerificationFeed
}

type actionStage interface{ RequiredActions() uint32 }

// Conditional stages can skip the snapshot copy as well as their work.
type conditionalStage interface{ ShouldRun(policyChanged bool) bool }

// Stages must opt out explicitly: an unknown stage is always given the body.
type bodyRequirement interface{ RequiresBody() bool }

type Decision string

const (
	Continue Decision = "continue"
	Accept   Decision = "accept"
	Reject   Decision = "reject"
	Tempfail Decision = "tempfail"
	Discard  Decision = "discard"
)

type Result struct {
	Decision       Decision
	Mutations      []message.Mutation
	Authentication *message.AuthenticationEvidence
}

type Engine struct {
	stages []Stage
	limits message.Limits
}

func New(stages []Stage, limits message.Limits) *Engine {
	return &Engine{stages: stages, limits: limits}
}

func (e *Engine) HasStages() bool { return len(e.stages) != 0 }

// RequiresBody controls transport storage, not the verification feed. Even
// when false, incoming BODY chunks are still hashed by authentication.
func (e *Engine) RequiresBody() bool {
	for _, stage := range e.stages {
		provider, ok := stage.(bodyRequirement)
		if !ok || provider.RequiresBody() {
			return true
		}
	}
	return false
}

func (e *Engine) RequiredActions() uint32 {
	var required uint32
	for _, stage := range e.stages {
		if provider, ok := stage.(actionStage); ok {
			required |= provider.RequiredActions()
		}
	}
	return required
}

func (e *Engine) NewVerificationFeed() VerificationFeed {
	for _, stage := range e.stages {
		if provider, ok := stage.(streamingStage); ok {
			return provider.NewVerificationFeed()
		}
	}
	return nil
}

// Run works on an owned snapshot. Reject, error, and tempfail never expose edits.
func (e *Engine) Run(ctx context.Context, meta message.Context, snapshot message.Snapshot) (Decision, []message.Action, error) {
	for _, stage := range e.stages {
		if err := ctx.Err(); err != nil {
			return Tempfail, nil, err
		}
		if conditional, ok := stage.(conditionalStage); ok && !conditional.ShouldRun(snapshot.PolicyChanged) {
			continue
		}
		result, err := stage.Run(ctx, meta, snapshot.Copy())
		if err != nil {
			return Tempfail, nil, fmt.Errorf("%s: %w", stage.Name(), err)
		}
		if err := ctx.Err(); err != nil {
			return Tempfail, nil, err
		}
		switch result.Decision {
		case Continue, Accept, Reject, Tempfail, Discard:
		default:
			return Tempfail, nil, fmt.Errorf("%s: unknown decision %q", stage.Name(), result.Decision)
		}
		if result.Decision == Reject || result.Decision == Tempfail || result.Decision == Discard {
			return result.Decision, nil, nil
		}
		if result.Authentication != nil {
			snapshot.Authentication = result.Authentication
		}
		trackPolicy := stage.Name() == "external-policy" && len(result.Mutations) != 0
		var previousHeaders []message.Header
		previousBody, previousStreamed := snapshot.Body, snapshot.Content != nil
		bodyReplaced := false
		if trackPolicy {
			previousHeaders = slices.Clone(snapshot.Headers)
		}
		for _, mutation := range result.Mutations {
			bodyReplaced = bodyReplaced || mutation.Type == "replace-body"
			if err := snapshot.Apply(mutation, e.limits); err != nil {
				return Tempfail, nil, fmt.Errorf("%s: %w", stage.Name(), err)
			}
		}
		if trackPolicy {
			// Treat a streamed patch as an explicit edit without rereading it.
			bodyChanged := bodyReplaced && (previousStreamed || snapshot.Content != nil || !bytes.Equal(previousBody, snapshot.Body))
			snapshot.PolicyChanged = bodyChanged || !slices.EqualFunc(previousHeaders, snapshot.Headers, equalHeader)
		}
	}
	return Accept, snapshot.Actions, nil
}

func equalHeader(a, b message.Header) bool {
	return a.Name == b.Name && bytes.Equal(a.Value, b.Value)
}
