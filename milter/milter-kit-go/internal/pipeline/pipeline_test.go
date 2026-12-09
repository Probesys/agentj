package pipeline

import (
	"context"
	"errors"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

type stage struct {
	name string
	run  func(message.Snapshot) (Result, error)
}

type bodyIndependentStage struct{ stage }

func (bodyIndependentStage) RequiresBody() bool { return false }

type policyChangeStage struct{ stage }

func (policyChangeStage) ShouldRun(policyChanged bool) bool { return policyChanged }

func TestPolicyChangeOnlyTracksPolicyMessageEdits(t *testing.T) {
	headers := message.Header{Name: "Subject", Value: []byte(" Hello")}
	same, different := headers.Value, []byte(" Changed")
	for _, test := range []struct {
		name   string
		policy []message.Mutation
		want   bool
	}{
		{"authentication-only", nil, false},
		{"envelope", []message.Mutation{{Type: "add-recipient", Recipient: "other@example.test"}}, false},
		{"same-header", []message.Mutation{{Type: "change-header", Name: "Subject", Index: 1, Value: &same}}, false},
		{"same-body", []message.Mutation{{Type: "replace-body", Body: []byte("Original\r\n")}}, false},
		{"header", []message.Mutation{{Type: "change-header", Name: "Subject", Index: 1, Value: &different}}, true},
		{"body", []message.Mutation{{Type: "replace-body", Body: []byte("Changed café\r\n")}}, true},
	} {
		t.Run(test.name, func(t *testing.T) {
			called := false
			stages := []Stage{
				stage{"authentication", func(message.Snapshot) (Result, error) {
					return Result{Decision: Continue, Mutations: []message.Mutation{{Type: "add-header",
						Header: message.Header{Name: "Authentication-Results", Value: []byte(" mx.example.test; dkim=pass")}}}}, nil
				}},
				stage{"external-policy", func(message.Snapshot) (Result, error) {
					return Result{Decision: Continue, Mutations: test.policy}, nil
				}},
				policyChangeStage{stage{"mime-7bit", func(message.Snapshot) (Result, error) {
					called = true
					return Result{Decision: Continue, Mutations: []message.Mutation{
						{Type: "replace-body", Body: []byte("Final\r\n")}}}, nil
				}}},
			}
			snapshot := message.Snapshot{Headers: []message.Header{headers}, Body: []byte("Original\r\n")}
			engine := New(stages, message.Limits{Headers: 10, MessageBytes: 1024, Recipients: 2})
			decision, actions, err := engine.Run(context.Background(), message.Context{}, snapshot)
			if err != nil || decision != Accept || called != test.want {
				t.Fatalf("decision %s, error %v, conditional stage called %v, want %v", decision, err, called, test.want)
			}
			if test.name == "body" && (len(actions) != 2 || string(actions[1].Body) != "Final\r\n") {
				t.Fatalf("replay must send only the final body: %+v", actions)
			}
		})
	}
}

func TestBodyRetentionIsConservativeForNewStages(t *testing.T) {
	defaultStage := stage{name: "unknown"}
	independent := bodyIndependentStage{stage{name: "streamed"}}
	for _, test := range []struct {
		name   string
		stages []Stage
		want   bool
	}{
		{"no-stages", nil, false},
		{"streamed-only", []Stage{independent}, false},
		{"unknown-stage", []Stage{defaultStage}, true},
		{"mixed", []Stage{independent, defaultStage}, true},
	} {
		t.Run(test.name, func(t *testing.T) {
			if got := New(test.stages, message.Limits{}).RequiresBody(); got != test.want {
				t.Fatalf("RequiresBody() = %v, want %v", got, test.want)
			}
		})
	}
}

func (s stage) Name() string { return s.name }
func (s stage) Run(_ context.Context, _ message.Context, snapshot message.Snapshot) (Result, error) {
	return s.run(snapshot)
}

func TestAcceptContinuesButRejectDiscardsAllEdits(t *testing.T) {
	limits := message.Limits{MessageBytes: 1024, Headers: 5, Recipients: 2}
	first := stage{"first", func(snapshot message.Snapshot) (Result, error) {
		return Result{Decision: Accept, Mutations: []message.Mutation{{Type: "add-header", Header: message.Header{Name: "X-First", Value: []byte(" yes")}}}}, nil
	}}
	second := stage{"second", func(snapshot message.Snapshot) (Result, error) {
		if len(snapshot.Headers) != 1 || snapshot.Headers[0].Name != "X-First" {
			return Result{}, errors.New("preceding mutation not visible")
		}
		return Result{Decision: Reject, Mutations: []message.Mutation{{Type: "add-header", Header: message.Header{Name: "X-Second", Value: []byte(" ignored")}}}}, nil
	}}
	decision, actions, err := New([]Stage{first, second}, limits).Run(context.Background(), message.Context{}, message.Snapshot{Body: []byte{}, Headers: []message.Header{}, Recipients: []string{}})
	if err != nil || decision != Reject || len(actions) != 0 {
		t.Fatalf("decision %s, actions %+v, error %v", decision, actions, err)
	}
}

func TestFailedMutationDoesNotReachTransport(t *testing.T) {
	limits := message.Limits{MessageBytes: 1024, Headers: 1, Recipients: 2}
	s := stage{"policy", func(message.Snapshot) (Result, error) {
		return Result{Decision: Accept, Mutations: []message.Mutation{
			{Type: "add-header", Header: message.Header{Name: "X-First", Value: []byte(" yes")}},
			{Type: "add-header", Header: message.Header{Name: "X-Overflow", Value: []byte(" no")}},
		}}, nil
	}}
	decision, actions, err := New([]Stage{s}, limits).Run(context.Background(), message.Context{}, message.Snapshot{Body: []byte{}, Headers: []message.Header{}, Recipients: []string{}})
	if err == nil || decision != Tempfail || len(actions) != 0 {
		t.Fatalf("decision %s, actions %+v, error %v", decision, actions, err)
	}
}

func TestCancellationDiscardsEvenSuccessfulStageProposals(t *testing.T) {
	for _, cancelBefore := range []bool{true, false} {
		ctx, cancel := context.WithCancel(context.Background())
		called := false
		s := stage{"cancelled", func(message.Snapshot) (Result, error) {
			called = true
			cancel()
			return Result{Decision: Accept, Mutations: []message.Mutation{{Type: "add-header", Header: message.Header{Name: "X-Test", Value: []byte(" yes")}}}}, nil
		}}
		if cancelBefore {
			cancel()
		}
		decision, actions, err := New([]Stage{s}, message.Limits{MessageBytes: 1024, Headers: 10}).Run(ctx, message.Context{}, message.Snapshot{})
		cancel()
		if !errors.Is(err, context.Canceled) || decision != Tempfail || len(actions) != 0 {
			t.Fatalf("cancelled proposal escaped: %v %s %+v", err, decision, actions)
		}
		if called == cancelBefore {
			t.Fatal("stage invocation did not respect cancellation boundary")
		}
	}
}
