package main

import (
	"context"
	"errors"
	"net"
	"slices"
	"strings"
	"testing"
	"testing/synctest"
	"time"

	"github.com/ix64/spf"
)

type authenticationDNS struct {
	spf.Resolver
	records map[string][]string
}

func (d authenticationDNS) LookupTXT(_ context.Context, name string) ([]string, error) {
	if records, ok := d.records[strings.TrimSuffix(name, ".")]; ok {
		return records, nil
	}
	return nil, &net.DNSError{Name: name, IsNotFound: true}
}

func TestAuthenticationResults(t *testing.T) {
	evaluator := authentication{
		authservID: "mailguard.mx.installation.example",
		resolver: authenticationDNS{records: map[string][]string{
			"sender.example":                     {"v=spf1 ip4:192.0.2.1 -all"},
			"_dmarc.sender.example":              {"v=DMARC1; p=reject; adkim=s; aspf=s"},
			"_dmarc.recipient.example":           {"v=DMARC1; p=reject"},
			"dept.recipient.example":             {"v=spf1 redirect=%{o}.spf.example"},
			"dept.recipient.example.spf.example": {"v=spf1 ip4:192.0.2.1 -all"},
			"_dmarc.dept.recipient.example":      {"v=DMARC1; p=reject; psd=n"},
			"_dmarc.policy.example":              {"v=DMARC1; p=reject; sp=quarantine; np=reject; t=y; psd=n"},
		}},
		domainExists: func(_ context.Context, domain string) (bool, error) {
			switch domain {
			case "existing.policy.example":
				return true, nil
			case "missing.policy.example":
				return false, nil
			default:
				return false, errors.New("DNS unavailable")
			}
		},
	}

	for _, tt := range []struct {
		name        string
		sender      string
		from        string
		openDKIM    string
		signed      bool
		wantClauses []string
	}{
		{
			name:        "valid aligned SPF and DKIM",
			sender:      "alice@sender.example",
			from:        "sender.example",
			openDKIM:    "opendkim.agentj;\r\n\tdkim=pass (2048-bit key) header.d=sender.example header.s=mail",
			signed:      true,
			wantClauses: []string{"spf=pass smtp.mailfrom=sender.example", "dkim=pass header.d=sender.example", "dmarc=pass header.from=sender.example"},
		},
		{
			name:        "DKIM with a DNSSEC comment passes DMARC without SPF",
			sender:      "alice@bounce.example",
			from:        "sender.example",
			openDKIM:    "opendkim.agentj;\r\n\tdkim=pass (2048-bit key; unprotected) header.d=sender.example;\r\n\tdkim-atps=neutral",
			signed:      true,
			wantClauses: []string{"spf=none smtp.mailfrom=bounce.example", "dkim=pass header.d=sender.example", "dmarc=pass header.from=sender.example"},
		},
		{
			name:        "DKIM with a quoted local part passes DMARC without SPF",
			sender:      "alice@bounce.example",
			from:        "sender.example",
			openDKIM:    "opendkim.agentj;\r\n\tdkim=pass (2048-bit key; unprotected) header.d=sender.example header.i=\"team;alerts\"@sender.example;\r\n\tdkim-atps=neutral",
			signed:      true,
			wantClauses: []string{"spf=none smtp.mailfrom=bounce.example", "dkim=pass header.d=sender.example", "dmarc=pass header.from=sender.example"},
		},
		{
			name:        "valid SPF and DKIM from an unaligned domain",
			sender:      "alice@sender.example",
			from:        "recipient.example",
			openDKIM:    "opendkim.agentj; dkim=pass header.d=sender.example header.i=@recipient.example",
			signed:      true,
			wantClauses: []string{"spf=pass smtp.mailfrom=sender.example", "dkim=pass header.d=sender.example", "dmarc=fail header.from=recipient.example policy.dmarc=reject"},
		},
		{
			name:        "one aligned signature among multiple signatures",
			sender:      "alice@sender.example",
			from:        "recipient.example",
			openDKIM:    "opendkim.agentj; dkim=pass header.d=sender.example; dkim=pass header.d=mail.recipient.example",
			signed:      true,
			wantClauses: []string{"dkim=pass header.d=sender.example", "dkim=pass header.d=mail.recipient.example", "dmarc=pass header.from=recipient.example"},
		},
		{
			name:        "invalid signature",
			sender:      "alice@sender.example",
			from:        "recipient.example",
			openDKIM:    `opendkim.agentj; dkim=fail reason="signature invalid; verification failed" header.d=recipient.example`,
			signed:      true,
			wantClauses: []string{"dkim=fail header.d=recipient.example", "dmarc=fail header.from=recipient.example policy.dmarc=reject"},
		},
		{
			name:        "null reverse path uses HELO",
			from:        "sender.example",
			openDKIM:    "opendkim.agentj; dkim=none",
			wantClauses: []string{"spf=pass smtp.helo=sender.example", "dkim=none", "dmarc=pass header.from=sender.example"},
		},
		{
			name:        "quoted envelope sender and inherited policy",
			sender:      `"local@label"@dept.recipient.example`,
			from:        "news.dept.recipient.example",
			wantClauses: []string{"spf=pass smtp.mailfrom=dept.recipient.example", "dmarc=pass header.from=news.dept.recipient.example"},
		},
		{
			name:        "independent organizational domain does not align with its parent",
			sender:      "alice@dept.recipient.example",
			from:        "recipient.example",
			wantClauses: []string{"spf=pass smtp.mailfrom=dept.recipient.example", "dmarc=fail header.from=recipient.example policy.dmarc=reject"},
		},
		{
			name:        "no upstream result on a signed message",
			sender:      "alice@sender.example",
			from:        "recipient.example",
			signed:      true,
			wantClauses: []string{"dkim=temperror", "dmarc=temperror header.from=recipient.example"},
		},
		{
			name:        "domain without a DMARC policy",
			sender:      "alice@sender.example",
			from:        "unknown.example",
			wantClauses: []string{"dkim=none", "dmarc=none header.from=unknown.example"},
		},
		{
			name:        "existing subdomain uses sp and test mode",
			sender:      "alice@sender.example",
			from:        "existing.policy.example",
			wantClauses: []string{"dmarc=fail header.from=existing.policy.example policy.dmarc=none"},
		},
		{
			name:        "non-existent subdomain uses np and test mode",
			sender:      "alice@sender.example",
			from:        "missing.policy.example",
			wantClauses: []string{"dmarc=fail header.from=missing.policy.example policy.dmarc=quarantine"},
		},
		{
			name:        "unavailable existence check leaves policy unknown",
			sender:      "alice@sender.example",
			from:        "unavailable.policy.example",
			wantClauses: []string{"dmarc=fail header.from=unavailable.policy.example"},
		},
	} {
		t.Run(tt.name, func(t *testing.T) {
			signatures := openDKIMResults(tt.openDKIM, tt.signed)
			got := evaluator.results(t.Context(), net.ParseIP("192.0.2.1"), "sender.example", tt.sender, tt.from, signatures)
			if !strings.HasPrefix(got, "mailguard.mx.installation.example;") {
				t.Fatalf("unexpected authserv-id: %s", got)
			}
			clauses := strings.Split(got, ";\r\n\t")
			for _, clause := range tt.wantClauses {
				if !slices.Contains(clauses, clause) {
					t.Errorf("missing clause %q in %s", clause, got)
				}
			}
		})
	}
}

func TestCleanOpenDKIMResults(t *testing.T) {
	for _, tt := range []struct {
		name  string
		value string
		want  string
		valid bool
	}{
		{
			name:  "nested comments and escaped parentheses",
			value: `dkim=pass (2048-bit key (DNSSEC \)); unprotected) header.d=sender.example`,
			want:  "dkim=pass   header.d=sender.example",
			valid: true,
		},
		{
			name:  "quoted content is masked",
			value: `dkim=fail reason="a \"quote\" and (parentheses; preserved)" (comment) header.d=sender.example`,
			want:  `dkim=fail reason=""   header.d=sender.example`,
			valid: true,
		},
		{
			name:  "quoted local part before another result",
			value: `dkim=pass header.i="team;alerts"@sender.example header.d=sender.example; dkim=fail header.d=other.example`,
			want:  `dkim=pass header.i=""@sender.example header.d=sender.example; dkim=fail header.d=other.example`,
			valid: true,
		},
		{
			name:  "unclosed comment",
			value: `dkim=pass (2048-bit key; unprotected`,
		},
		{
			name:  "unexpected closing parenthesis",
			value: `dkim=pass (2048-bit key); unprotected) header.d=sender.example`,
		},
		{
			name:  "unclosed quoted string",
			value: `dkim=pass header.i="team;alerts\"@sender.example header.d=sender.example`,
		},
	} {
		t.Run(tt.name, func(t *testing.T) {
			got, valid := cleanOpenDKIMResults(tt.value)
			if got != tt.want || valid != tt.valid {
				t.Fatalf("got (%q, %t), want (%q, %t)", got, valid, tt.want, tt.valid)
			}
		})
	}
}

type slowAuthenticationDNS struct {
	authenticationDNS
	slowName string
}

func (d slowAuthenticationDNS) LookupTXT(ctx context.Context, name string) ([]string, error) {
	if name == d.slowName {
		<-ctx.Done()
		return nil, ctx.Err()
	}
	if err := ctx.Err(); err != nil {
		return nil, err
	}
	return d.authenticationDNS.LookupTXT(ctx, name)
}

func TestAuthenticationResultsSlowSPFWithAlignedDKIM(t *testing.T) {
	evaluator := authentication{authservID: "mailguard.mx.installation.example", resolver: slowAuthenticationDNS{
		authenticationDNS: authenticationDNS{records: map[string][]string{
			"_dmarc.sender.example": {"v=DMARC1; p=reject; psd=n"},
		}},
		slowName: "slow.example.",
	}}
	ctx, cancel := context.WithTimeout(t.Context(), 100*time.Millisecond)
	defer cancel()
	signatures := openDKIMResults("opendkim.agentj; dkim=pass header.d=mail.sender.example", true)
	got := evaluator.results(ctx, net.ParseIP("192.0.2.1"), "mail.example", "alice@slow.example", "sender.example", signatures)
	if !strings.Contains(got, "spf=temperror smtp.mailfrom=slow.example") ||
		!strings.Contains(got, "dmarc=pass header.from=sender.example") {
		t.Fatalf("expected SPF timeout and DMARC pass by DKIM, got %s", got)
	}
}

func TestAuthenticationResultsSlowDKIMWithAlignedSPF(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		evaluator := authentication{authservID: "mailguard.mx.installation.example", resolver: slowAuthenticationDNS{
			authenticationDNS: authenticationDNS{records: map[string][]string{
				"_dmarc.author.example": {"v=DMARC1; p=reject; psd=n"},
				"bounce.author.example": {"v=spf1 ip4:192.0.2.1 -all"},
			}},
			slowName: "_dmarc.signing.example.",
		}}
		ctx, cancel := context.WithTimeout(t.Context(), time.Second)
		defer cancel()
		signatures := openDKIMResults("opendkim.agentj; dkim=pass header.d=signing.example", true)
		got := evaluator.results(ctx, net.ParseIP("192.0.2.1"), "mail.example", "alice@bounce.author.example", "author.example", signatures)
		if !strings.Contains(got, "spf=pass smtp.mailfrom=bounce.author.example") ||
			!strings.Contains(got, "dmarc=pass header.from=author.example") {
			t.Fatalf("expected DMARC pass by SPF, got %s", got)
		}
		if ctx.Err() != nil {
			t.Fatal("DMARC waited for the DKIM alignment to time out")
		}
	})
}

func TestAuthenticationResultsSlowDKIMWithAlignedSecondSignature(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		evaluator := authentication{authservID: "mailguard.mx.installation.example", resolver: slowAuthenticationDNS{
			authenticationDNS: authenticationDNS{records: map[string][]string{
				"_dmarc.author.example": {"v=DMARC1; p=reject; psd=n"},
				"bounce.example":        {"v=spf1 -all"},
			}},
			slowName: "_dmarc.signing.example.",
		}}
		ctx, cancel := context.WithTimeout(t.Context(), time.Second)
		defer cancel()
		signatures := openDKIMResults("opendkim.agentj; dkim=pass header.d=signing.example; dkim=pass header.d=mail.author.example", true)
		got := evaluator.results(ctx, net.ParseIP("192.0.2.1"), "mail.example", "alice@bounce.example", "author.example", signatures)
		if !strings.Contains(got, "spf=fail smtp.mailfrom=bounce.example") ||
			!strings.Contains(got, "dmarc=pass header.from=author.example") {
			t.Fatalf("expected DMARC pass by the second signature, got %s", got)
		}
		if ctx.Err() != nil {
			t.Fatal("DMARC waited for the first DKIM alignment to time out")
		}
	})
}

type blockingAuthenticationDNS struct {
	authenticationDNS
	calls   chan<- string
	release <-chan struct{}
}

func (d blockingAuthenticationDNS) LookupTXT(ctx context.Context, name string) ([]string, error) {
	d.calls <- name
	<-d.release
	return d.authenticationDNS.LookupTXT(ctx, name)
}

func TestDMARCLookupSharesConcurrentAndCachedAnswers(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		calls := make(chan string, 3)
		release := make(chan struct{})
		evaluator := authentication{resolver: blockingAuthenticationDNS{calls: calls, release: release}}
		lookup := evaluator.dmarcLookup(t.Context())
		const name = "_dmarc.shared.example"

		results := make(chan error, 2)
		for range 2 {
			go func() {
				_, err := lookup(name)
				results <- err
			}()
		}
		synctest.Wait()
		close(release)

		checkNotFound := func(err error) {
			t.Helper()
			if dnsErr, ok := err.(*net.DNSError); !ok || !dnsErr.IsNotFound || dnsErr.Name != name+"." {
				t.Errorf("expected a not-found answer for %s, got %v", name, err)
			}
		}
		checkNotFound(<-results)
		checkNotFound(<-results)
		_, err := lookup(name)
		checkNotFound(err)
		if got := len(calls); got != 1 {
			t.Errorf("expected one DNS request for %s, got %d", name, got)
		}
	})
}

func TestAuthenticationMilterAuthorDomain(t *testing.T) {
	for _, tt := range []struct {
		name        string
		fromHeaders []string
		want        string
	}{
		{
			name:        "single author",
			fromHeaders: []string{"Alice <alice@author.example>"},
			want:        "author.example",
		},
		{
			name:        "folded single author",
			fromHeaders: []string{"Alice Example\n <alice@author.example>"},
			want:        "author.example",
		},
		{
			name:        "Windows-1252 display name",
			fromHeaders: []string{"=?Windows-1252?Q?Andr=E9?= <andre@author.example>"},
			want:        "author.example",
		},
		{
			name:        "multiple authors with one domain",
			fromHeaders: []string{"Alice <alice@author.example>,\r\n\tBob <bob@AUTHOR.EXAMPLE>"},
			want:        "author.example",
		},
		{
			name:        "multiple author domains",
			fromHeaders: []string{"alice@author.example, bob@other.example"},
		},
		{
			name:        "duplicate From fields",
			fromHeaders: []string{"alice@author.example", "bob@author.example"},
		},
		{
			name:        "malformed address list",
			fromHeaders: []string{"alice@author.example, Bob <bob@author.example"},
		},
	} {
		t.Run(tt.name, func(t *testing.T) {
			m := &authenticationMilter{}
			for _, value := range tt.fromHeaders {
				m.Header("From", value, nil)
			}
			if got := m.message.from; got != tt.want {
				t.Fatalf("author domain = %q, want %q", got, tt.want)
			}
		})
	}
}

func TestAuthenticationMilterSelectsOpenDKIMResult(t *testing.T) {
	m := &authenticationMilter{openDKIMAuthservID: "opendkim.mx.installation.example"}
	m.Header("Authentication-Results", "opendkim.other.example; dkim=pass header.d=sender.example", nil)
	m.Header("ARC-Authentication-Results", "i=1; opendkim.mx.installation.example; dkim=pass header.d=sender.example", nil)
	m.Header("Authentication-Results", `"opendkim.mx.installation.example"; dkim=pass header.d=sender.example`, nil)
	if m.message.openDKIM != "" {
		t.Fatal("foreign result was accepted")
	}
	m.Header("Authentication-Results", "opendkim.mx.installation.example; dkim=none", nil)
	if m.message.openDKIM == "" {
		t.Fatal("local result was ignored")
	}
	m.Header("Authentication-Results", "opendkim.mx.installation.example; dkim=pass header.d=sender.example", nil)
	if m.message.openDKIM != "" {
		t.Fatal("ambiguous local result was accepted")
	}
	m.MailFrom("", "", nil)
	if m.message.openDKIMCount != 0 {
		t.Fatal("OpenDKIM state leaked between messages")
	}
}
