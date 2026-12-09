package authentication

import (
	"context"
	"errors"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/masa23/mmauth"
	"github.com/masa23/mmauth/arc"
	"github.com/masa23/mmauth/domainkey"
)

// VerifyARC authenticates the original message before any pipeline mutation.
// All seals and only the most recent AMS matter: older BODY signatures may
// legitimately fail after an intermediary rewrites the message.
func (f *feed) VerifyARC(ctx context.Context) (message.ARCResult, error) {
	result := message.ARCResult{Status: "none"}
	for _, raw := range f.mail.Headers {
		name, value, ok := strings.Cut(raw, ":")
		if ok && IsARCHeader(name) {
			result.Headers = append(result.Headers, message.Header{Name: name, Value: []byte(strings.TrimSuffix(value, "\r\n"))})
		}
	}
	if len(result.Headers) == 0 {
		return result, nil
	}
	signatures, err := arc.ParseARCHeaders([]string(f.mail.Headers))
	result.Status = "fail"
	if signatures != nil {
		result.Instance = signatures.GetMaxInstance()
	}
	if err != nil {
		return result, nil
	}
	resolver := keyResolver{ctx: ctx, lookup: f.lookup}
	for _, signature := range *signatures {
		if err := ctx.Err(); err != nil {
			return result, err
		}
		seal := signature.GetARCSeal()
		sealKey, err := domainkey.LookupDKIMDomainKeyWithResolver(seal.Selector, seal.Domain, resolver)
		if err != nil {
			if ctx.Err() != nil {
				return result, ctx.Err()
			}
			if errors.Is(err, domainkey.ErrDNSLookupFailed) {
				result.Status = "temperror"
			}
			return result, nil
		}
		if seal.Algorithm == arc.SignatureAlgorithmRSA_SHA1 {
			return result, nil
		}
		if seal.Verify([]string(f.mail.Headers), &sealKey).Status() != arc.VerifyStatusPass {
			return result, nil
		}
		if signature.GetInstanceNumber() == result.Instance {
			ams := signature.GetARCMessageSignature()
			if ams.Algorithm == arc.SignatureAlgorithmRSA_SHA1 {
				return result, nil
			}
			key, err := domainkey.LookupDKIMDomainKeyWithResolver(ams.Selector, ams.Domain, resolver)
			if err != nil {
				if ctx.Err() != nil {
					return result, ctx.Err()
				}
				if errors.Is(err, domainkey.ErrDNSLookupFailed) {
					result.Status = "temperror"
				}
				return result, nil
			}
			settings := ams.GetCanonicalizationAndAlgorithm()
			hash := f.mail.GetBodyHash(mmauth.BodyCanonicalizationAndAlgorithm{Body: mmauth.Canonicalization(settings.Body), Algorithm: settings.HashAlgo})
			if ams.Verify([]string(f.mail.Headers), hash, &key).Status() != arc.VerifyStatusPass {
				return result, nil
			}
		}
		want := arc.ChainValidationResultPass
		if signature.GetInstanceNumber() == 1 {
			want = arc.ChainValidationResultNone
		}
		if seal.ChainValidation != want {
			return result, nil
		}
	}
	result.Status = "pass"
	return result, ctx.Err()
}

func IsARCHeader(name string) bool {
	switch strings.ToLower(name) {
	case "arc-seal", "arc-message-signature", "arc-authentication-results":
		return true
	}
	return false
}
