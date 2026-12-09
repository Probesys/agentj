package authentication

import (
	"context"
	"fmt"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/masa23/mmauth"
	"github.com/masa23/mmauth/domainkey"
)

// feed pushes Milter callback bytes into mmauth's incremental canonicalizer.
// The parser stores headers and body hashes, never a second copy of the body.
type feed struct {
	mail   *mmauth.MMAuth
	lookup TXTLookup
	ended  bool
	closed bool
}

func (a *Authentication) NewVerificationFeed() pipeline.VerificationFeed {
	return &feed{mail: mmauth.NewMMAuth(), lookup: a.lookup}
}

func (a *Authentication) RequiredActions() uint32 {
	if a.settings.EnforceDMARC {
		return 0x11 | 0x20
	}
	return 0x11 // add and remove Authentication-Results
}
func (*Authentication) Name() string { return "authentication" }

// DKIM hashes the original BODY callbacks through VerificationFeed; SPF and
// DMARC use envelope data and headers, not a retained body snapshot.
func (*Authentication) RequiresBody() bool { return false }

func (f *feed) Header(name string, value []byte) error {
	if f.ended {
		return fmt.Errorf("DKIM header after end-of-headers")
	}
	_, err := f.mail.Write(message.HeaderLine(message.Header{Name: name, Value: value}))
	return err
}

func (f *feed) EndHeaders() error {
	if f.ended {
		return fmt.Errorf("duplicate end-of-headers")
	}
	f.ended = true
	_, err := f.mail.Write([]byte("\r\n"))
	return err
}

func (f *feed) Body(chunk []byte) error {
	if !f.ended {
		return fmt.Errorf("body before end-of-headers")
	}
	_, err := f.mail.Write(chunk)
	return err
}

func (f *feed) Finish() (message.DKIMVerifier, error) {
	if !f.ended {
		if err := f.EndHeaders(); err != nil {
			return nil, err
		}
	}
	if err := f.mail.Close(); err != nil {
		return nil, err
	}
	f.closed = true
	return f, nil
}

func (f *feed) Abort() {
	if !f.closed {
		_ = f.mail.Close()
		f.closed = true
	}
}

type keyResolver struct {
	ctx    context.Context
	lookup TXTLookup
}

func (r keyResolver) LookupTXT(ctx context.Context, name string) ([]string, error) {
	// mmauth imposes its own 5s per-key lookup; the stage deadline may be shorter.
	if deadline, ok := r.ctx.Deadline(); ok {
		if childDeadline, childOK := ctx.Deadline(); !childOK || deadline.Before(childDeadline) {
			return r.lookup(r.ctx, name)
		}
	}
	return r.lookup(ctx, name)
}

func (f *feed) Verify(ctx context.Context) []message.DKIMResult {
	var results []message.DKIMResult
	if f.mail.AuthenticationHeaders == nil || f.mail.AuthenticationHeaders.DKIMSignatures == nil {
		return results
	}
	for _, signature := range *f.mail.AuthenticationHeaders.DKIMSignatures {
		if signature == nil {
			continue
		}
		var bodyHash string
		if settings := signature.GetCanonicalizationAndAlgorithm(); settings != nil {
			bodyHash = f.mail.GetBodyHash(mmauth.BodyCanonicalizationAndAlgorithm{
				Body: mmauth.Canonicalization(settings.Body), Algorithm: settings.HashAlgo,
				Limit: signature.Limit, LimitSet: signature.LimitSet,
			})
		}
		// Resolve each signature under the authentication stage's deadline. No
		// DNS or full-body parsing is performed during Milter BODY callbacks.
		signature.VerifyWithResolver([]string(f.mail.Headers), bodyHash, nil, keyResolver{ctx, f.lookup})
		status := "permerror"
		if signature.VerifyResult != nil {
			status = string(signature.VerifyResult.Status())
		}
		results = append(results, message.DKIMResult{
			Domain: strings.ToLower(signature.Domain), Selector: signature.Selector, Status: status,
		})
		if ctx.Err() != nil {
			break
		}
	}
	return results
}

var _ message.DKIMVerifier = (*feed)(nil)
var _ domainkey.TXTResolver = keyResolver{}
