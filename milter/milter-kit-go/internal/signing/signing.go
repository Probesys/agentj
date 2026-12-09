// Package signing produces RSA-SHA256 DKIM over the final policy-mutated bytes.
package signing

import (
	"context"
	"crypto/rsa"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"fmt"
	"os"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth/dkim"
)

type Signing struct {
	settings config.DKIMSign
	key      *rsa.PrivateKey
}

func New(settings config.DKIMSign) (*Signing, error) {
	key, err := LoadRSAKey(settings.PrivateKey)
	if err != nil {
		return nil, err
	}
	return &Signing{settings: settings, key: key}, nil
}

func LoadRSAKey(path string) (*rsa.PrivateKey, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	block, _ := pem.Decode(data)
	if block == nil {
		return nil, errors.New("DKIM private key is not PEM")
	}
	var key *rsa.PrivateKey
	switch block.Type {
	case "RSA PRIVATE KEY":
		key, err = x509.ParsePKCS1PrivateKey(block.Bytes)
	case "PRIVATE KEY":
		var parsed any
		parsed, err = x509.ParsePKCS8PrivateKey(block.Bytes)
		if err == nil {
			var ok bool
			key, ok = parsed.(*rsa.PrivateKey)
			if !ok {
				return nil, errors.New("DKIM key is not RSA")
			}
		}
	default:
		return nil, fmt.Errorf("unsupported private key type %q", block.Type)
	}
	if err != nil {
		return nil, fmt.Errorf("parse DKIM key: %w", err)
	}
	if key.N.BitLen() < 2048 {
		return nil, errors.New("DKIM RSA key must be at least 2048 bits")
	}
	if err := key.Validate(); err != nil {
		return nil, fmt.Errorf("invalid DKIM key: %w", err)
	}
	return key, nil
}

func (*Signing) Name() string            { return "dkim-sign" }
func (*Signing) RequiredActions() uint32 { return 0x01 } // insert DKIM-Signature at index 0

func (s *Signing) ShouldRun(policyChanged bool) bool {
	return s.settings.ShouldSign(policyChanged)
}

// Run signs the final headers and the digest of the final body.
func (s *Signing) Run(ctx context.Context, _ message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	fromCount := 0
	var selected []string
	for _, header := range snapshot.Headers {
		if strings.EqualFold(header.Name, "From") {
			fromCount++
		}
		for _, name := range s.settings.Headers {
			if strings.EqualFold(header.Name, name) {
				selected = append(selected, string(message.HeaderLine(header)))
				break
			}
		}
	}
	if fromCount != 1 {
		return pipeline.Result{}, errors.New("DKIM signing requires exactly one From field")
	}
	hash, err := HashBody(ctx, snapshot)
	if err != nil {
		return pipeline.Result{}, err
	}
	signature := dkim.Signature{
		Version: 1, Algorithm: dkim.SignatureAlgorithmRSA_SHA256,
		Canonicalization: "relaxed/relaxed", Domain: s.settings.Domain,
		Selector: s.settings.Selector, BodyHash: hash,
	}
	if err := signature.Sign(selected, s.key); err != nil {
		return pipeline.Result{}, fmt.Errorf("sign DKIM headers: %w", err)
	}
	return pipeline.Result{
		Decision: pipeline.Continue,
		Mutations: []message.Mutation{{Type: "insert-header", Index: 0, Header: message.Header{
			Name: "DKIM-Signature", Value: []byte(" " + signature.String()),
		}}},
	}, nil
}

var _ pipeline.Stage = (*Signing)(nil)
