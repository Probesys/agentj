// Package authentication evaluates the original message before policy edits.
package authentication

import (
	"context"
	"crypto/rand"
	"errors"
	"fmt"
	"math/big"
	"net"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth/dmarc"
	"github.com/masa23/mmauth/spf"
	"golang.org/x/net/publicsuffix"
)

type TXTLookup func(context.Context, string) ([]string, error)
type SPFCheck func(net.IP, string, string, string) *spf.Result

type Authentication struct {
	settings config.Authentication
	lookup   TXTLookup
	checkSPF SPFCheck
}

func New(settings config.Authentication) *Authentication {
	return NewWithLookups(settings, net.DefaultResolver.LookupTXT, spf.CheckSPF)
}

// NewWithLookups uses per-stage injected DNS for deterministic local tests.
// mmauth's SPF evaluator exposes only package-wide DNS hooks, so the supplied
// SPF checker must itself arrange the desired resolver.
func NewWithLookups(settings config.Authentication, lookup TXTLookup, check SPFCheck) *Authentication {
	return &Authentication{settings: settings, lookup: lookup, checkSPF: check}
}

// Constrain synchronous SPF lookups so timed-out requests cannot spawn an
// unbounded number of still-running DNS goroutines under hostile traffic.
var spfSlots = make(chan struct{}, 64)

func (a *Authentication) evaluateSPF(ctx context.Context, meta message.Context, sender string) (spf.Status, string, string, error) {
	var ip net.IP
	if meta.IP != nil {
		ip = net.ParseIP(*meta.IP)
	}
	if ip == nil {
		return spf.None, "", "", errors.New("SPF requires client IP from Milter CONNECT")
	}
	identity, property, domain := sender, "smtp.mailfrom", ""
	if sender == "" {
		identity, property, domain = meta.Helo, "smtp.helo", meta.Helo
	} else if at := strings.LastIndexByte(sender, '@'); at >= 0 {
		domain = sender[at+1:]
	}
	if domain == "" {
		return spf.None, property, identity, nil
	}
	select {
	case spfSlots <- struct{}{}:
	case <-ctx.Done():
		return spf.TempError, property, identity, ctx.Err()
	}
	type answer struct {
		value *spf.Result
		err   error
	}
	result := make(chan answer, 1)
	go func() {
		defer func() { <-spfSlots }()
		defer func() {
			if failure := recover(); failure != nil {
				result <- answer{err: fmt.Errorf("SPF evaluator panic: %v", failure)}
			}
		}()
		result <- answer{value: a.checkSPF(ip, domain, sender, meta.Helo)}
	}()
	select {
	case evaluated := <-result:
		if evaluated.err != nil {
			return spf.TempError, property, identity, evaluated.err
		}
		if evaluated.value == nil {
			return spf.TempError, property, identity, errors.New("SPF checker returned no result")
		}
		return evaluated.value.Status, property, identity, nil
	case <-ctx.Done():
		return spf.TempError, property, identity, ctx.Err()
	}
}

type dmarcResult struct {
	status string
	policy dmarc.PolicyType
	pct    int
}

func (a *Authentication) evaluateDMARC(ctx context.Context, from, senderDomain string, spfStatus spf.Status, signs []message.DKIMResult) dmarcResult {
	none := dmarcResult{status: "none", policy: dmarc.PolicyNone, pct: 100}
	if from == "" {
		return none
	}
	record, status := a.lookupDMARC(ctx, from)
	if status == "none" {
		org, err := publicsuffix.EffectiveTLDPlusOne(from)
		if err != nil {
			return dmarcResult{status: "permerror", policy: dmarc.PolicyNone, pct: 100}
		}
		if !strings.EqualFold(from, org) {
			record, status = a.lookupDMARC(ctx, org)
			if record != nil {
				record.IsSubdomainPolicy = true
			}
		}
	}
	if status != "" {
		none.status = status
		return none
	}
	result := dmarcResult{status: "fail", policy: record.EffectivePolicy(), pct: record.Percent}
	if (spfStatus == spf.Pass && aligned(from, senderDomain, record.AlignmentSPF)) || hasAlignedSignature(from, signs, record.AlignmentDKIM) {
		result.status = "pass"
	} else if spfStatus == spf.TempError || anyTempError(signs) {
		result.status = "temperror"
	}
	return result
}

func (a *Authentication) lookupDMARC(ctx context.Context, domain string) (*dmarc.Record, string) {
	answer, err := a.lookup(ctx, "_dmarc."+domain)
	if err != nil {
		var dns *net.DNSError
		if errors.As(err, &dns) && dns.IsNotFound {
			return nil, "none"
		}
		return nil, "temperror"
	}
	var found *dmarc.Record
	for _, txt := range answer {
		first, _, _ := strings.Cut(strings.TrimSpace(txt), ";")
		if !strings.EqualFold(strings.ReplaceAll(strings.TrimSpace(first), " ", ""), "v=DMARC1") {
			continue
		}
		if found != nil {
			return nil, "permerror"
		}
		found, err = dmarc.ParseRecord(txt)
		if err != nil {
			return nil, "permerror"
		}
	}
	if found == nil {
		return nil, "none"
	}
	return found, ""
}

func aligned(from, candidate string, mode dmarc.AlignmentMode) bool {
	if strings.EqualFold(from, candidate) && from != "" {
		return true
	}
	if mode == dmarc.AlignmentStrict || from == "" || candidate == "" {
		return false
	}
	a, errA := publicsuffix.EffectiveTLDPlusOne(from)
	b, errB := publicsuffix.EffectiveTLDPlusOne(candidate)
	return errA == nil && errB == nil && strings.EqualFold(a, b)
}

func hasAlignedSignature(from string, signs []message.DKIMResult, mode dmarc.AlignmentMode) bool {
	for _, result := range signs {
		if result.Status == "pass" && aligned(from, result.Domain, mode) {
			return true
		}
	}
	return false
}

func anyTempError(signs []message.DKIMResult) bool {
	for _, result := range signs {
		if result.Status == "temperror" {
			return true
		}
	}
	return false
}

func quote(value string) string {
	var s strings.Builder
	s.WriteByte('"')
	for _, c := range []byte(value) {
		switch {
		case c == '\\' || c == '"':
			s.WriteByte('\\')
			s.WriteByte(c)
		case c < 32 || c == 127:
			fmt.Fprintf(&s, "\\x%02X", c)
		default:
			s.WriteByte(c)
		}
	}
	s.WriteByte('"')
	return s.String()
}

func (a *Authentication) Run(parent context.Context, meta message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	ctx, cancel := context.WithTimeout(parent, a.settings.Timeout())
	defer cancel()
	if snapshot.Verifier == nil {
		return pipeline.Result{}, errors.New("missing streaming DKIM verification feed")
	}
	signs := snapshot.Verifier.Verify(ctx)
	if err := ctx.Err(); err != nil {
		return pipeline.Result{}, err
	}
	arcResult := message.ARCResult{Status: "none"}
	if verifier, ok := snapshot.Verifier.(message.ARCVerifier); ok {
		var err error
		arcResult, err = verifier.VerifyARC(ctx)
		if err != nil {
			return pipeline.Result{}, err
		}
		if arcResult.Status == "temperror" {
			return pipeline.Result{}, errors.New("temporary ARC verification failure; retry at ingress")
		}
	}
	spfStatus, property, identity, err := a.evaluateSPF(ctx, meta, snapshot.Sender)
	if err != nil {
		return pipeline.Result{}, err
	}
	senderDomain := meta.Helo
	if at := strings.LastIndexByte(snapshot.Sender, '@'); at >= 0 {
		senderDomain = snapshot.Sender[at+1:]
	}
	from, fromErr := message.FromDomain(snapshot.Headers)
	result := dmarcResult{status: "permerror", policy: dmarc.PolicyNone, pct: 100}
	if fromErr == nil {
		result = a.evaluateDMARC(ctx, from, senderDomain, spfStatus, signs)
	}
	if err := ctx.Err(); err != nil {
		return pipeline.Result{}, err
	}
	var text strings.Builder
	fmt.Fprintf(&text, " %s;\r\n\tspf=%s %s=%s", a.settings.AuthservID, spfStatus, property, quote(identity))
	if len(signs) == 0 {
		text.WriteString(";\r\n\tdkim=none")
	}
	for _, sign := range signs {
		fmt.Fprintf(&text, ";\r\n\tdkim=%s header.d=%s header.s=%s", sign.Status, quote(sign.Domain), quote(sign.Selector))
	}
	fmt.Fprintf(&text, ";\r\n\tdmarc=%s header.from=%s policy.dmarc=%s", result.status, quote(from), result.policy)
	fmt.Fprintf(&text, ";\r\n\tarc=%s", arcResult.Status)

	var changes []message.Mutation
	occurrence := 0
	for _, header := range snapshot.Headers {
		if strings.EqualFold(header.Name, "Authentication-Results") {
			occurrence++
		}
	}
	for i := len(snapshot.Headers) - 1; i >= 0; i-- {
		header := snapshot.Headers[i]
		if !strings.EqualFold(header.Name, "Authentication-Results") {
			continue
		}
		if strings.EqualFold(claimedAuthservID(string(header.Value)), a.settings.AuthservID) {
			changes = append(changes, message.Mutation{Type: "change-header", Name: header.Name, Index: occurrence})
		}
		occurrence--
	}
	changes = append(changes, message.Mutation{Type: "add-header", Header: message.Header{Name: "Authentication-Results", Value: []byte(text.String())}})
	decision := pipeline.Continue
	if a.settings.EnforceDMARC {
		if fromErr != nil {
			decision = pipeline.Reject // Multiple/missing From must not bypass DMARC enforcement.
		}
		if result.status == "temperror" {
			decision = pipeline.Tempfail
		}
		if result.status == "fail" {
			roll, err := rand.Int(rand.Reader, big.NewInt(100))
			if err != nil {
				return pipeline.Result{}, err
			}
			sampled := int(roll.Int64()) < result.pct
			if sampled && result.policy == dmarc.PolicyReject {
				decision = pipeline.Reject
			} else if (sampled && result.policy == dmarc.PolicyQuarantine) || (!sampled && result.policy == dmarc.PolicyReject) {
				changes = append(changes, message.Mutation{Type: "quarantine", Reason: "DMARC policy quarantine"})
			}
		}
	}
	return pipeline.Result{Decision: decision, Mutations: changes, Authentication: &message.AuthenticationEvidence{Results: text.String(), ARC: arcResult}}, nil
}

var _ pipeline.Stage = (*Authentication)(nil)
