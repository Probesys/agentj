// Package arcseal seals final bytes using locally generated authentication
// evidence, or explicitly authorized upstream evidence, never arbitrary fields.
package arcseal

import (
	"bytes"
	"context"
	"crypto/rsa"
	"errors"
	"fmt"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/authentication"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/masa23/mmauth/arc"
)

type Sealer struct {
	settings config.DKIMSign
	key      *rsa.PrivateKey
}

func New(settings config.DKIMSign) (*Sealer, error) {
	key, err := signing.LoadRSAKey(settings.PrivateKey)
	if err != nil {
		return nil, err
	}
	return &Sealer{settings: settings, key: key}, nil
}
func (*Sealer) Name() string            { return "arc-seal" }
func (*Sealer) RequiredActions() uint32 { return 1 }

func (s *Sealer) Run(ctx context.Context, _ message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	evidence := snapshot.Authentication
	if evidence == nil || evidence.Results == "" {
		return pipeline.Result{}, errors.New("ARC sealing requires authenticated pre-mutation evidence")
	}
	if evidence.ARC.Status == "temperror" {
		return pipeline.Result{}, errors.New("ARC DNS temporary failure; do not seal an uncertain chain")
	}
	instance := evidence.ARC.Instance + 1
	if instance < 1 || instance > 50 {
		return pipeline.Result{}, errors.New("ARC chain cannot exceed 50 instances")
	}
	cv := arc.ChainValidationResultFail
	switch evidence.ARC.Status {
	case "none":
		if instance != 1 || len(evidence.ARC.Headers) != 0 {
			return pipeline.Result{}, errors.New("inconsistent ARC none evidence")
		}
		cv = arc.ChainValidationResultNone
	case "pass":
		cv = arc.ChainValidationResultPass
	case "fail":
		if instance == 1 {
			return pipeline.Result{}, errors.New("cannot safely number malformed ARC history")
		}
	default:
		return pipeline.Result{}, errors.New("invalid ARC evidence")
	}
	var history []message.Header
	var headers, selected []string
	fromCount := 0
	for _, h := range snapshot.Headers {
		if authentication.IsARCHeader(h.Name) {
			history = append(history, h)
		}
		if strings.EqualFold(h.Name, "From") {
			fromCount++
		}
		line := string(message.HeaderLine(h))
		headers = append(headers, line)
		for _, name := range s.settings.Headers {
			if strings.EqualFold(h.Name, name) {
				selected = append(selected, line)
				break
			}
		}
	}
	if fromCount != 1 {
		return pipeline.Result{}, errors.New("ARC signing requires exactly one From field")
	}
	if len(history) != len(evidence.ARC.Headers) {
		return pipeline.Result{}, errors.New("policy altered validated ARC history")
	}
	for i, h := range history {
		if !bytes.Equal(message.HeaderLine(h), message.HeaderLine(evidence.ARC.Headers[i])) {
			return pipeline.Result{}, errors.New("policy altered validated ARC history")
		}
	}
	hash, err := signing.HashBody(ctx, snapshot)
	if err != nil {
		return pipeline.Result{}, err
	}
	aar := message.Header{Name: "ARC-Authentication-Results", Value: []byte(fmt.Sprintf(" i=%d;%s", instance, evidence.Results))}
	ams := arc.ARCMessageSignature{InstanceNumber: instance, Algorithm: arc.SignatureAlgorithmRSA_SHA256, Domain: s.settings.Domain, Selector: s.settings.Selector, Canonicalization: "relaxed/relaxed", BodyHash: hash}
	if err := ams.Sign(selected, s.key); err != nil {
		return pipeline.Result{}, err
	}
	amsHeader := message.Header{Name: "ARC-Message-Signature", Value: []byte(" " + ams.String())}
	headers = append(headers, string(message.HeaderLine(aar)), string(message.HeaderLine(amsHeader)))
	seal := arc.ARCSeal{InstanceNumber: instance, Algorithm: arc.SignatureAlgorithmRSA_SHA256, Domain: s.settings.Domain, Selector: s.settings.Selector, ChainValidation: cv}
	if err := seal.Sign(headers, s.key); err != nil {
		return pipeline.Result{}, err
	}
	if err := ctx.Err(); err != nil {
		return pipeline.Result{}, err
	}
	return pipeline.Result{Decision: pipeline.Continue, Mutations: []message.Mutation{
		{Type: "insert-header", Index: 0, Header: aar},
		{Type: "insert-header", Index: 0, Header: amsHeader},
		{Type: "insert-header", Index: 0, Header: message.Header{Name: "ARC-Seal", Value: []byte(" " + seal.String())}},
	}}, nil
}
