package authentication

import (
	"context"
	"errors"
	"fmt"
	"net"
	"strconv"
	"strings"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth/arc"
	"github.com/masa23/mmauth/domainkey"
)

// Trusted imports only the strict dialect emitted by our authentication stage.
// Peer authorization is mandatory and complements the MTA's closed reinjection
// listener; it is not cryptographic authentication of an arbitrary SMTP header.
type Trusted struct {
	settings config.TrustedAuthentication
	peers    []*net.IPNet
	lookup   TXTLookup
}

func NewTrusted(settings config.TrustedAuthentication) (*Trusted, error) {
	return NewTrustedWithLookup(settings, net.DefaultResolver.LookupTXT)
}
func NewTrustedWithLookup(settings config.TrustedAuthentication, lookup TXTLookup) (*Trusted, error) {
	if lookup == nil {
		return nil, errors.New("trusted authentication requires a DNS lookup function")
	}
	probe := config.Config{Listen: "tcp:127.0.0.1:0", Pipeline: []string{"trusted-authentication"}, TrustedAuthentication: settings}
	if err := probe.Validate(); err != nil {
		return nil, err
	}
	t := &Trusted{settings: probe.TrustedAuthentication, lookup: lookup}
	for _, peer := range t.settings.Peers {
		_, network, _ := net.ParseCIDR(peer)
		t.peers = append(t.peers, network)
	}
	return t, nil
}
func (*Trusted) Name() string       { return "trusted-authentication" }
func (*Trusted) RequiresBody() bool { return false }

func (t *Trusted) Run(parent context.Context, meta message.Context, snapshot message.Snapshot) (pipeline.Result, error) {
	if meta.IP == nil {
		return pipeline.Result{}, errors.New("trusted authentication requires original SMTP peer IP from Milter CONNECT")
	}
	ip := net.ParseIP(*meta.IP)
	allowed := false
	for _, peer := range t.peers {
		allowed = allowed || peer.Contains(ip)
	}
	if !allowed {
		return pipeline.Result{}, errors.New("SMTP peer is not authorized to supply authentication results")
	}
	ctx, cancel := context.WithTimeout(parent, time.Duration(t.settings.TimeoutMS)*time.Millisecond)
	defer cancel()
	var selected *message.Header
	for _, header := range snapshot.Headers {
		if !strings.EqualFold(header.Name, "Authentication-Results") {
			continue
		}
		// Classify quoted/commented/versioned claims as owned too, just like
		// ingress spoof removal. The actual imported dialect remains strict.
		if !strings.EqualFold(claimedAuthservID(string(header.Value)), t.settings.AuthservID) {
			continue
		}
		if selected != nil {
			return pipeline.Result{}, errors.New("ambiguous trusted Authentication-Results")
		}
		copy := header
		selected = &copy
	}
	if selected == nil {
		return pipeline.Result{}, errors.New("missing trusted Authentication-Results")
	}
	status, err := parseTrustedResults(string(selected.Value), t.settings.AuthservID)
	if err != nil {
		return pipeline.Result{}, err
	}
	result := message.ARCResult{Status: status}
	var raw []string
	for _, header := range snapshot.Headers {
		if IsARCHeader(header.Name) {
			result.Headers = append(result.Headers, header)
			raw = append(raw, string(message.HeaderLine(header)))
		}
	}
	if status == "none" {
		if len(raw) != 0 {
			return pipeline.Result{}, errors.New("upstream ARC none conflicts with received ARC history")
		}
	} else {
		sets, parseErr := arc.ParseARCHeaders(raw)
		if sets != nil {
			result.Instance = sets.GetMaxInstance()
		}
		if len(raw) == 0 || result.Instance < 1 {
			return pipeline.Result{}, errors.New("upstream ARC result has no recognizable history")
		}
		if status == "pass" {
			if parseErr != nil {
				return pipeline.Result{}, fmt.Errorf("trusted ARC history changed: %w", parseErr)
			}
			// Check the header-only seals again after Amavis. Deliberately do not
			// recheck the latest AMS against a BODY Amavis may have changed.
			for _, set := range *sets {
				seal := set.GetARCSeal()
				want := arc.ChainValidationResultPass
				if set.GetInstanceNumber() == 1 {
					want = arc.ChainValidationResultNone
				}
				if seal.ChainValidation != want || seal.Algorithm == arc.SignatureAlgorithmRSA_SHA1 {
					return pipeline.Result{}, errors.New("invalid trusted ARC seal history")
				}
				key, err := domainkey.LookupDKIMDomainKeyWithResolver(seal.Selector, seal.Domain, keyResolver{ctx: ctx, lookup: t.lookup})
				if err != nil {
					return pipeline.Result{}, fmt.Errorf("recheck trusted ARC seal key: %w", err)
				}
				if seal.Verify(raw, &key).Status() != arc.VerifyStatusPass {
					return pipeline.Result{}, errors.New("trusted ARC seal history was altered")
				}
			}
		}
	}
	if err := ctx.Err(); err != nil {
		return pipeline.Result{}, err
	}
	return pipeline.Result{Decision: pipeline.Continue, Authentication: &message.AuthenticationEvidence{Results: string(selected.Value), ARC: result}}, nil
}

// The accepted grammar is deliberately the producer's restricted format:
// authserv-id; method=result [property="quoted value"]... . No comments or
// alternate authserv-id encodings are interpreted as trusted evidence.
func parseTrustedResults(value, authservID string) (string, error) {
	bad := func() (string, error) {
		return "", errors.New("malformed or unsupported trusted Authentication-Results")
	}
	if len(value) > 128<<10 {
		return bad()
	}
	// Postfix may deliver folded field values with LF instead of CRLF over
	// Milter. Accept that representation only when the newline is followed by
	// whitespace, exactly like our normal header validation/serialization.
	if err := message.ValidHeader(message.Header{Name: "Authentication-Results", Value: []byte(value)}); err != nil {
		return bad()
	}
	unfolded := strings.ReplaceAll(strings.ReplaceAll(value, "\r\n", "\n"), "\n", " ")
	// Split clauses outside quoted property strings, not at attacker-controlled
	// semicolons inside smtp.mailfrom/helo quoted values.
	var clauses []string
	start := 0
	quoted, escaped := false, false
	for i, c := range unfolded {
		if escaped {
			escaped = false
			continue
		}
		if quoted && c == '\\' {
			escaped = true
			continue
		}
		if c == '"' {
			quoted = !quoted
			continue
		}
		if c == ';' && !quoted {
			clauses = append(clauses, unfolded[start:i])
			start = i + 1
		}
	}
	if quoted || escaped {
		return bad()
	}
	clauses = append(clauses, unfolded[start:])
	if len(clauses) < 5 || !strings.EqualFold(strings.TrimSpace(clauses[0]), authservID) {
		return bad()
	}
	counts := map[string]int{}
	arcStatus := ""
	dkimNone := false
	for _, clause := range clauses[1:] {
		clause = strings.TrimSpace(clause)
		method, rest, ok := strings.Cut(clause, "=")
		if !ok {
			return bad()
		}
		end := strings.IndexAny(rest, " \t")
		result := rest
		if end >= 0 {
			result = rest[:end]
			rest = strings.TrimSpace(rest[end:])
		} else {
			rest = ""
		}
		valid := false
		switch method {
		case "spf":
			valid = oneOf(result, "none", "neutral", "pass", "fail", "softfail", "temperror", "permerror")
		case "dkim":
			valid = oneOf(result, "none", "neutral", "pass", "fail", "temperror", "permerror")
		case "dmarc":
			valid = oneOf(result, "none", "pass", "fail", "temperror", "permerror")
		case "arc":
			valid = oneOf(result, "none", "pass", "fail")
			arcStatus = result
		default:
			return bad()
		}
		if !valid {
			return bad()
		}
		counts[method]++
		if method == "dkim" && result == "none" {
			dkimNone = true
		}
		if method != "dkim" && counts[method] > 1 {
			return bad()
		}
		if method == "arc" && rest != "" {
			return bad()
		}
		properties := map[string]bool{}
		for rest != "" {
			key, tail, ok := strings.Cut(rest, "=")
			if !ok {
				return bad()
			}
			if properties[key] {
				return bad()
			}
			properties[key] = true
			if !(method == "spf" && oneOf(key, "smtp.mailfrom", "smtp.helo") || method == "dkim" && oneOf(key, "header.d", "header.s") || method == "dmarc" && oneOf(key, "header.from", "policy.dmarc")) {
				return bad()
			}
			if tail == "" {
				return bad()
			}
			if (key == "policy.dmarc") == (tail[0] == '"') {
				return bad()
			}
			if tail[0] == '"' {
				end := 1
				escape := false
				for ; end < len(tail); end++ {
					if escape {
						escape = false
						continue
					}
					if tail[end] == '\\' {
						escape = true
						continue
					}
					if tail[end] == '"' {
						break
					}
				}
				if end == len(tail) {
					return bad()
				}
				if _, err := strconv.Unquote(tail[:end+1]); err != nil {
					return bad()
				}
				rest = tail[end+1:]
			} else {
				end := strings.IndexAny(tail, " \t")
				if end < 0 {
					rest = ""
				} else {
					rest = tail[end:]
				}
				token := tail
				if end >= 0 {
					token = tail[:end]
				}
				if !oneOf(token, "none", "quarantine", "reject") {
					return bad()
				}
			}
			if rest != "" && rest[0] != ' ' && rest[0] != '\t' {
				return bad()
			}
			rest = strings.TrimSpace(rest)
		}
		if method == "spf" && len(properties) != 1 || method == "dkim" && result == "none" && len(properties) != 0 || method == "dkim" && result != "none" && len(properties) != 2 || method == "dmarc" && len(properties) != 2 {
			return bad()
		}
	}
	if counts["spf"] != 1 || counts["dkim"] < 1 || counts["dmarc"] != 1 || counts["arc"] != 1 {
		return bad()
	}
	if dkimNone && counts["dkim"] != 1 {
		return bad()
	}
	return arcStatus, nil
}
func oneOf(value string, allowed ...string) bool {
	for _, candidate := range allowed {
		if value == candidate {
			return true
		}
	}
	return false
}

// Read the leading authserv-id for ownership classification, not authentication.
// Recognize RFC quoted strings and leading comments/CFWS so spelling variants
// cannot evade ingress removal or create an unnoticed ambiguous trusted claim.
func claimedAuthservID(value string) string {
	i := 0
	for i < len(value) {
		if strings.ContainsRune(" \t\r\n", rune(value[i])) {
			i++
			continue
		}
		if value[i] != '(' {
			break
		}
		depth := 1
		i++
		for i < len(value) && depth > 0 {
			if value[i] == '\\' {
				i += 2
				continue
			}
			if value[i] == '(' {
				depth++
			}
			if value[i] == ')' {
				depth--
			}
			i++
		}
		if depth != 0 {
			return ""
		}
	}
	if i >= len(value) {
		return ""
	}
	if value[i] == '"' {
		i++
		var id strings.Builder
		for i < len(value) {
			c := value[i]
			i++
			if c == '"' {
				return id.String()
			}
			if c == '\\' {
				if i >= len(value) {
					return ""
				}
				c = value[i]
				i++
			}
			if c < 32 || c == 127 {
				return ""
			}
			id.WriteByte(c)
		}
		return ""
	}
	start := i
	for i < len(value) && !strings.ContainsRune(" \t\r\n;()\"\\", rune(value[i])) {
		i++
	}
	return value[start:i]
}
