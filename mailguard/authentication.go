package main

import (
	"context"
	"mime"
	"net"
	"net/mail"
	"net/netip"
	"regexp"
	"strings"
	"sync"
	"time"

	"github.com/emersion/go-msgauth/authres"
	"github.com/ix64/spf"
	"github.com/rest-mail/go-dmarc/pkg/dmarc"
	"golang.org/x/net/html/charset"
	"golang.org/x/net/idna"
	"golang.org/x/sync/singleflight"
)

// Leave time to send the result before Postfix's 5s content timeout.
const authenticationTimeout = 4 * time.Second

type authentication struct {
	resolver     spf.Resolver
	authservID   string
	domainExists func(context.Context, string) (bool, error)
}

func (a authentication) results(ctx context.Context, ip net.IP, helo, sender, from string, signatures []*authres.DKIMResult) string {
	spfProperty := "smtp.mailfrom"
	spfDomain := mailboxDomain(sender)
	if sender == "" {
		spfProperty = "smtp.helo"
		spfDomain = domainName(helo)
	}

	// Policy discovery and DKIM alignment can proceed while SPF does DNS I/O.
	spfResult := spf.ResultNone
	spfDone := make(chan struct{})
	if clientIP, ok := netip.AddrFromSlice(ip); spfDomain != "" && ok {
		go func() {
			defer close(spfDone)
			checker := spf.Checker{Resolver: a.resolver}
			if sender == "" {
				spfResult = checker.CheckHelo(ctx, clientIP.Unmap(), spfDomain).Result
				return
			}
			local := sender[:strings.LastIndexByte(sender, '@')]
			spfResult = checker.CheckMailFrom(ctx, clientIP.Unmap(), local+"@"+spfDomain, helo).Result
		}()
	} else {
		close(spfDone)
	}

	awaitSPF := func() spf.Result {
		<-spfDone
		return spfResult
	}
	status, policy := a.dmarcResult(ctx, from, spfDomain, awaitSPF, signatures)
	<-spfDone

	parts := []string{a.authservID, "spf=" + string(spfResult)}
	if spfDomain != "" {
		parts[1] += " " + spfProperty + "=" + spfDomain
	}
	for _, signature := range signatures {
		result := "dkim=" + string(signature.Value)
		if signature.Domain != "" {
			result += " header.d=" + signature.Domain
		}
		parts = append(parts, result)
	}

	result := "dmarc=" + status
	if from != "" {
		result += " header.from=" + from
	}
	if policy != "" {
		result += " policy.dmarc=" + policy
	}
	return strings.Join(append(parts, result), ";\r\n\t")
}

func openDKIMResults(value string, hasSignature bool) []*authres.DKIMResult {
	var results []*authres.DKIMResult
	if value, ok := cleanOpenDKIMResults(value); ok && value != "" {
		_, parsed, err := authres.Parse(value)
		if err == nil {
			for _, entry := range parsed {
				signature, ok := entry.(*authres.DKIMResult)
				if !ok {
					continue
				}
				signature.Domain = domainName(signature.Domain)
				switch signature.Value {
				case "pass":
					if signature.Domain == "" {
						signature.Value = "temperror"
					}
				case "none", "fail", "neutral", "policy", "temperror", "permerror":
				default:
					signature.Value = "temperror"
				}
				results = append(results, signature)
			}
		}
	}
	if len(results) != 0 {
		return results
	}
	if hasSignature {
		return []*authres.DKIMResult{{Value: "temperror"}}
	}
	return []*authres.DKIMResult{{Value: "none"}}
}

// go-msgauth splits inside comments and quoted strings:
// https://github.com/emersion/go-msgauth/issues/74 and https://github.com/emersion/go-msgauth/issues/32.
// OpenDKIM emits the verdict and header.d as bare tokens, so the parser
// only needs a copy without comments or the contents of quoted strings.
func cleanOpenDKIMResults(value string) (string, bool) {
	var cleaned strings.Builder
	start, depth := 0, 0
	quoted := false
	for i := 0; i < len(value); i++ {
		switch char := value[i]; {
		case char == '\\' && (quoted || depth > 0):
			i++ // A quoted-pair cannot open or close a comment or string.
		case char == '"' && quoted:
			quoted = false
			start = i + 1
		case char == '"' && depth == 0:
			cleaned.WriteString(value[start:i])
			cleaned.WriteString(`""`)
			quoted = true
		case char == '(' && !quoted:
			if depth == 0 {
				cleaned.WriteString(value[start:i])
				cleaned.WriteByte(' ')
			}
			depth++
		case char == ')' && !quoted:
			if depth == 0 {
				return "", false
			}
			depth--
			if depth == 0 {
				start = i + 1
			}
		}
	}
	if depth != 0 || quoted {
		return "", false
	}
	if start == 0 {
		return value, true
	}
	cleaned.WriteString(value[start:])
	return cleaned.String(), true
}

func (a authentication) dmarcResult(ctx context.Context, from, spfDomain string, awaitSPF func() spf.Result, signatures []*authres.DKIMResult) (status, disposition string) {
	if from == "" {
		return "permerror", ""
	}

	ctx, cancel := context.WithCancel(ctx)
	defer cancel()
	lookup := a.dmarcLookup(ctx)
	policy, err := dmarc.Discover(from, lookup, nil)
	if err != nil {
		return "temperror", ""
	}
	if policy.Raw == "" {
		return "none", ""
	}

	// Either alignment can establish a pass. Buffer both results so the
	// other check can finish after a pass cancels its DNS lookups.
	alignments := make(chan string, 2)
	go func() {
		alignments <- dmarcDKIMAlignment(from, signatures, policy.Record.ADKIM, lookup)
	}()
	go func() {
		alignments <- dmarcSPFAlignment(from, spfDomain, awaitSPF(), policy.Record.ASPF, lookup)
	}()

	status = "fail"
	for range 2 {
		switch <-alignments {
		case "pass":
			return "pass", ""
		case "temperror":
			status = "temperror"
		}
	}
	if status != "fail" {
		return status, ""
	}
	if policy.Inherited && policy.Record.NonExistentPolicy != "" {
		// The TXT answers are cached. Resolve existence only when it can
		// affect the disposition of a message that failed alignment.
		policy, err = dmarc.Discover(from, lookup, func(domain string) (bool, error) {
			return a.domainExists(ctx, domain)
		})
		if err != nil {
			return status, ""
		}
	}
	return status, policy.Applied
}

func dmarcDKIMAlignment(from string, signatures []*authres.DKIMResult, mode dmarc.AlignmentMode, lookup dmarc.TXTResolver) string {
	status := "fail"
	passedByDomain := make(map[string]bool)
	for _, signature := range signatures {
		domain := signature.Domain
		switch signature.Value {
		case authres.ResultPass:
			if domain == from {
				return "pass"
			}
			passedByDomain[domain] = true
		case authres.ResultTempError:
			if domain == "" || domain == from {
				status = "temperror"
			} else if _, seen := passedByDomain[domain]; !seen {
				passedByDomain[domain] = false
			}
		}
	}
	if mode == dmarc.AlignmentStrict || len(passedByDomain) == 0 {
		return status
	}

	// Each signing domain can establish alignment independently. Buffer the
	// results so pending checks can finish after a pass cancels the lookups.
	alignments := make(chan string, len(passedByDomain))
	for domain, passed := range passedByDomain {
		go func() {
			alignments <- dmarcAlignment(from, domain, passed, mode, lookup)
		}()
	}
	for range passedByDomain {
		switch <-alignments {
		case "pass":
			return "pass"
		case "temperror":
			status = "temperror"
		}
	}
	return status
}

func dmarcSPFAlignment(from, domain string, result spf.Result, mode dmarc.AlignmentMode, lookup dmarc.TXTResolver) string {
	if result != spf.ResultPass && result != spf.ResultTempError {
		return "fail"
	}
	return dmarcAlignment(from, domain, result == spf.ResultPass, mode, lookup)
}

func dmarcAlignment(from, domain string, passed bool, mode dmarc.AlignmentMode, lookup dmarc.TXTResolver) string {
	aligned, err := dmarc.AlignedMode(domain, from, mode, lookup)
	switch {
	case aligned && passed:
		return "pass"
	case err != nil || aligned:
		return "temperror"
	default:
		return "fail"
	}
}

func (a authentication) dmarcLookup(ctx context.Context) dmarc.TXTResolver {
	type answer struct {
		records []string
		err     error
	}
	// Share ongoing lookups and completed answers within the message,
	// including negative answers.
	var mu sync.Mutex
	var pending singleflight.Group
	answers := make(map[string]answer)
	return func(name string) ([]string, error) {
		value, _, _ := pending.Do(name, func() (any, error) {
			mu.Lock()
			cached, ok := answers[name]
			mu.Unlock()
			if ok {
				return cached, nil
			}
			if err := ctx.Err(); err != nil {
				return answer{err: err}, nil
			}

			records, err := a.resolver.LookupTXT(ctx, name+".")
			resolved := answer{records: records, err: err}
			mu.Lock()
			answers[name] = resolved
			mu.Unlock()
			return resolved, nil
		})
		resolved := value.(answer)
		return resolved.records, resolved.err
	}
}

var headerFold = regexp.MustCompile(`\r?\n([ \t])`)

var fromAddressParser = mail.AddressParser{
	WordDecoder: &mime.WordDecoder{CharsetReader: charset.NewReaderLabel},
}

func fromDomain(value string) string {
	// Postfix can pass folded header values with LF instead of CRLF.
	addresses, err := fromAddressParser.ParseList(headerFold.ReplaceAllString(value, "$1"))
	if err != nil || len(addresses) == 0 {
		return ""
	}

	domain := mailboxDomain(addresses[0].Address)
	for _, address := range addresses[1:] {
		if mailboxDomain(address.Address) != domain {
			return ""
		}
	}
	return domain
}

func mailboxDomain(address string) string {
	if at := strings.LastIndexByte(address, '@'); at >= 0 {
		return domainName(address[at+1:])
	}
	return ""
}

var domainLabel = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$`)

func domainName(name string) string {
	ascii, err := idna.Lookup.ToASCII(name)
	ascii = strings.ToLower(strings.TrimSuffix(ascii, "."))
	if err != nil || len(ascii) > 253 || net.ParseIP(ascii) != nil {
		return ""
	}
	for _, label := range strings.Split(ascii, ".") {
		if !domainLabel.MatchString(label) {
			return ""
		}
	}
	return ascii
}
