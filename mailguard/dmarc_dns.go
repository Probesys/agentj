package main

import (
	"context"
	"fmt"
	"net"
	"strings"

	"github.com/miekg/dns"
)

func dmarcDomainExists(ctx context.Context, domain string) (bool, error) {
	// net.Resolver reports both NXDOMAIN and NOERROR with no answer as
	// IsNotFound. DMARC's np= applies only to NXDOMAIN.
	config, err := dns.ClientConfigFromFile("/etc/resolv.conf")
	if err != nil {
		return false, err
	}
	query := new(dns.Msg).SetQuestion(dns.Fqdn(domain), dns.TypeA)
	udp, tcp := dns.Client{}, dns.Client{Net: "tcp"}
	for _, server := range config.Servers {
		address := net.JoinHostPort(server, config.Port)
		reply, _, err := udp.ExchangeContext(ctx, query, address)
		if err == nil && reply.Truncated {
			reply, _, err = tcp.ExchangeContext(ctx, query, address)
		}
		if err != nil {
			continue
		}
		switch reply.Rcode {
		case dns.RcodeSuccess:
			return true, nil
		case dns.RcodeNameError:
			// With a CNAME, NXDOMAIN can refer to the target, not the
			// author domain that owns the alias.
			for _, answer := range reply.Answer {
				if alias, ok := answer.(*dns.CNAME); ok && strings.EqualFold(alias.Hdr.Name, query.Question[0].Name) {
					return true, nil
				}
			}
			return false, nil
		}
	}
	return false, fmt.Errorf("no DNS existence answer for %s", domain)
}
