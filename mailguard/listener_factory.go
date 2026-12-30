package main

import (
	"context"
	"fmt"
	"net"
	"strings"

	milter "github.com/d--j/go-milter"
)

type milterStage string

const stageAuthentication milterStage = "authentication"

func newMilterServer(ctx context.Context, config listenerConfig) (*milter.Server, error) {
	const unusedEvents = milter.OptNoRcptTo | milter.OptNoData | milter.OptNoEOH |
		milter.OptNoBody | milter.OptNoUnknown

	pipeline := config.Pipeline
	if len(pipeline) == 0 {
		return milter.NewServer(
			milter.WithMilter(func() milter.Milter { return milter.NoOpMilter{} }),
			milter.WithProtocols(unusedEvents|milter.OptNoConnect|milter.OptNoHelo|
				milter.OptNoMailFrom|milter.OptNoHeaders),
		), nil
	}
	if len(pipeline) > 1 {
		return nil, fmt.Errorf("multiple milter stages are not supported yet: %q", pipeline)
	}

	switch stage := pipeline[0]; stage {
	case stageAuthentication:
		mailguardID := "mailguard." + config.authservDomain
		normalizedID := domainName(mailguardID)
		if len(mailguardID) != len(normalizedID) || !strings.EqualFold(mailguardID, normalizedID) {
			return nil, fmt.Errorf("invalid AUTHSERV_DOMAIN (or DOMAIN) %q: expected a DNS hostname of at most 243 ASCII characters", config.authservDomain)
		}
		authenticator := authentication{
			resolver:     net.DefaultResolver,
			authservID:   mailguardID,
			domainExists: dmarcDomainExists,
		}
		openDKIMID := "opendkim." + config.authservDomain
		return milter.NewServer(
			milter.WithMilter(func() milter.Milter {
				return &authenticationMilter{
					ctx:                ctx,
					authentication:     authenticator,
					openDKIMAuthservID: openDKIMID,
				}
			}),
			milter.WithActions(milter.OptAddHeader),
			milter.WithProtocols(unusedEvents),
		), nil
	default:
		return nil, fmt.Errorf("unknown milter stage %q", stage)
	}
}
