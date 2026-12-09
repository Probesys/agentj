package config

import (
	"errors"
	"fmt"
	"net"
	"strings"
	"time"
)

// Config is the deployment boundary: no stage starts before its settings are checked.
type Config struct {
	Listen                string                `yaml:"listen"`
	Pipeline              []string              `yaml:"pipeline"`
	Limits                Limits                `yaml:"limits"`
	ExternalPolicy        ExternalPolicy        `yaml:"external_policy"`
	Authentication        Authentication        `yaml:"authentication"`
	TrustedAuthentication TrustedAuthentication `yaml:"trusted_authentication"`
	DKIMSign              DKIMSign              `yaml:"dkim_sign"`
	ARCSeal               DKIMSign              `yaml:"arc_seal"`
	Spool                 Spool                 `yaml:"spool"`
}

type TrustedAuthentication struct {
	AuthservID string   `yaml:"authserv_id"`
	Peers      []string `yaml:"peers"`
	TimeoutMS  int      `yaml:"timeout_milliseconds"`
}

type Spool struct {
	Directory string `yaml:"directory"`
	Bytes     int64  `yaml:"bytes"`
	Files     int    `yaml:"files"`
}

type Authentication struct {
	AuthservID   string `yaml:"authserv_id"`
	EnforceDMARC bool   `yaml:"enforce_dmarc"`
	TimeoutMS    int    `yaml:"timeout_milliseconds"`
}

type DKIMSign struct {
	Domain     string   `yaml:"domain"`
	Selector   string   `yaml:"selector"`
	PrivateKey string   `yaml:"private_key"`
	Headers    []string `yaml:"headers"`
	Mode       string   `yaml:"mode"`
}

const (
	SignAlways         = "always"
	SignOnPolicyChange = "on-policy-change"
)

func (s DKIMSign) ShouldSign(policyChanged bool) bool {
	return s.Mode != SignOnPolicyChange || policyChanged
}

func (a Authentication) Timeout() time.Duration { return time.Duration(a.TimeoutMS) * time.Millisecond }

type Limits struct {
	FrameBytes   int `yaml:"frame_bytes"`
	HeaderBytes  int `yaml:"header_bytes"`
	MessageBytes int `yaml:"message_bytes"`
	Headers      int `yaml:"headers"`
	Recipients   int `yaml:"recipients"`
	Connections  int `yaml:"connections"`
}

type ExternalPolicy struct {
	Version          int    `yaml:"version"`
	Socket           string `yaml:"socket"`
	TimeoutMS        int    `yaml:"timeout_milliseconds"`
	MaxRequestBytes  int    `yaml:"max_request_bytes"`
	MaxResponseBytes int    `yaml:"max_response_bytes"`
	MaxPayloadBytes  int    `yaml:"max_payload_bytes"`
	Concurrency      int    `yaml:"concurrency"`
	PoolConnections  int    `yaml:"pool_connections"`
	IdleTimeoutMS    int    `yaml:"idle_timeout_milliseconds"`
}

func (c *Config) Validate() error {
	if !(strings.HasPrefix(c.Listen, "unix:/") && len(c.Listen) > len("unix:/")) && !strings.HasPrefix(c.Listen, "tcp:") {
		return errors.New("listen must be unix:/absolute/path or tcp:host:port")
	}
	if strings.HasPrefix(c.Listen, "tcp:") {
		if _, _, err := net.SplitHostPort(strings.TrimPrefix(c.Listen, "tcp:")); err != nil {
			return fmt.Errorf("invalid TCP listen address: %w", err)
		}
	}
	if len(c.Pipeline) == 0 {
		return errors.New("pipeline must contain at least one stage")
	}
	seen := make(map[string]bool)
	for i, name := range c.Pipeline {
		if seen[name] {
			return fmt.Errorf("duplicate pipeline stage %q", name)
		}
		seen[name] = true
		switch name {
		case "passthrough", "external-policy", "authentication", "trusted-authentication", "dkim-sign", "arc-seal":
		default:
			return fmt.Errorf("unknown pipeline stage %q", name)
		}
		if name == "authentication" && i != 0 {
			return errors.New("authentication must run before any policy mutation")
		}
		if name == "trusted-authentication" && i != 0 {
			return errors.New("trusted-authentication must run before any policy mutation")
		}
		if name == "dkim-sign" {
			for _, following := range c.Pipeline[i+1:] {
				if following == "external-policy" || following == "authentication" {
					return errors.New("mutating stage cannot run after dkim-sign")
				}
			}
		}
		if name == "arc-seal" && i != len(c.Pipeline)-1 {
			return errors.New("arc-seal must be the final stage")
		}
	}
	if seen["authentication"] && seen["trusted-authentication"] {
		return errors.New("local and trusted authentication modes are mutually exclusive")
	}
	if seen["arc-seal"] && !seen["authentication"] && !seen["trusted-authentication"] {
		return errors.New("arc-seal requires local authentication or explicit trusted-authentication")
	}
	if seen["passthrough"] && len(c.Pipeline) != 1 {
		return errors.New("passthrough must be the only stage")
	}
	if c.Limits.MessageBytes == 0 {
		c.Limits.MessageBytes = 25 << 20
	}
	if c.Limits.HeaderBytes == 0 {
		c.Limits.HeaderBytes = min(128<<10, c.Limits.MessageBytes)
	}
	if c.Limits.HeaderBytes < 1024 || c.Limits.HeaderBytes > 1<<20 || c.Limits.HeaderBytes > c.Limits.MessageBytes {
		return errors.New("limits.header_bytes outside supported range")
	}
	if c.Limits.FrameBytes == 0 {
		c.Limits.FrameBytes = 1 << 20
	}
	if c.Limits.FrameBytes < 65536 || c.Limits.FrameBytes > 1<<20 {
		return errors.New("limits.frame_bytes must be 64 KiB..1 MiB")
	}
	if c.Limits.Headers == 0 {
		c.Limits.Headers = 512
	}
	if c.Limits.Recipients == 0 {
		c.Limits.Recipients = 1000
	}
	if c.Limits.Connections == 0 {
		c.Limits.Connections = 128
	}
	if c.Limits.MessageBytes < 1024 || c.Limits.MessageBytes > 100<<20 || c.Limits.Headers < 1 || c.Limits.Headers > 10000 || c.Limits.Recipients < 1 || c.Limits.Recipients > 10000 || c.Limits.Connections < 1 || c.Limits.Connections > 10000 {
		return errors.New("limits outside supported range")
	}
	if seen["external-policy"] {
		if c.ExternalPolicy.Version == 0 {
			c.ExternalPolicy.Version = 2
		}
		if c.ExternalPolicy.Version != 2 {
			return errors.New("external_policy.version must be 2")
		}
		if !strings.HasPrefix(c.ExternalPolicy.Socket, "/") || len(c.ExternalPolicy.Socket) == 1 {
			return errors.New("external_policy.socket must be an absolute Unix path")
		}
		if c.ExternalPolicy.TimeoutMS == 0 {
			c.ExternalPolicy.TimeoutMS = 10000
		}
		if c.ExternalPolicy.MaxRequestBytes == 0 {
			c.ExternalPolicy.MaxRequestBytes = 256 << 10
		}
		if c.ExternalPolicy.MaxResponseBytes == 0 {
			c.ExternalPolicy.MaxResponseBytes = 256 << 10
		}
		if c.ExternalPolicy.TimeoutMS < 1 || c.ExternalPolicy.TimeoutMS > 120000 || c.ExternalPolicy.MaxRequestBytes < 1024 || c.ExternalPolicy.MaxResponseBytes < 1024 {
			return errors.New("external_policy bounds outside supported range")
		}
		if c.Spool.Directory == "" {
			return errors.New("IPC v2 requires a dedicated spool.directory")
		}
		if c.ExternalPolicy.MaxRequestBytes != c.ExternalPolicy.MaxResponseBytes || c.ExternalPolicy.MaxRequestBytes > 1<<20 {
			return errors.New("IPC v2 requires equal request/response frame limits <= 1 MiB")
		}
		if c.ExternalPolicy.MaxPayloadBytes == 0 {
			c.ExternalPolicy.MaxPayloadBytes = 1 << 20
		}
		if c.ExternalPolicy.Concurrency == 0 {
			c.ExternalPolicy.Concurrency = 4
		}
		if c.ExternalPolicy.MaxPayloadBytes < 1 || c.ExternalPolicy.MaxPayloadBytes > 100<<20 || c.ExternalPolicy.Concurrency < 1 || c.ExternalPolicy.Concurrency > 1024 {
			return errors.New("IPC v2 payload/concurrency bounds outside supported range")
		}
		if c.ExternalPolicy.PoolConnections < 0 || c.ExternalPolicy.PoolConnections > c.ExternalPolicy.Concurrency {
			return errors.New("IPC v2 pool must fit the exchange concurrency limit")
		}
		if c.ExternalPolicy.PoolConnections > 0 {
			if c.ExternalPolicy.IdleTimeoutMS == 0 {
				c.ExternalPolicy.IdleTimeoutMS = 10000
			}
			if c.ExternalPolicy.IdleTimeoutMS < 1 || c.ExternalPolicy.IdleTimeoutMS > 60000 {
				return errors.New("IPC v2 idle timeout outside supported range")
			}
		} else if c.ExternalPolicy.IdleTimeoutMS != 0 {
			return errors.New("idle timeout without an IPC v2 pool")
		}
	}
	if c.Spool.Directory != "" {
		if !strings.HasPrefix(c.Spool.Directory, "/") || c.Spool.Directory == "/" {
			return errors.New("spool.directory must be an absolute dedicated directory")
		}
		if c.Spool.Bytes == 0 {
			c.Spool.Bytes = 512 << 20
		}
		if c.Spool.Files == 0 {
			c.Spool.Files = 128
		}
		if c.Spool.Bytes < int64(c.Limits.MessageBytes) || c.Spool.Bytes > 1<<40 || c.Spool.Files < 1 || c.Spool.Files > 10000 {
			return errors.New("spool quotas outside supported range")
		}
	} else if c.Spool != (Spool{}) {
		return errors.New("spool quotas without directory")
	}
	if seen["authentication"] {
		if err := validDomain(c.Authentication.AuthservID); err != nil {
			return fmt.Errorf("authentication.authserv_id: %w", err)
		}
		if c.Authentication.TimeoutMS == 0 {
			c.Authentication.TimeoutMS = 10000
		}
		if c.Authentication.TimeoutMS < 1 || c.Authentication.TimeoutMS > 120000 {
			return errors.New("authentication.timeout_milliseconds outside supported range")
		}
	} else if c.Authentication != (Authentication{}) {
		return errors.New("authentication settings without authentication stage")
	}
	if seen["trusted-authentication"] {
		if err := validDomain(c.TrustedAuthentication.AuthservID); err != nil {
			return fmt.Errorf("trusted_authentication.authserv_id: %w", err)
		}
		if len(c.TrustedAuthentication.Peers) == 0 || len(c.TrustedAuthentication.Peers) > 64 {
			return errors.New("trusted_authentication.peers requires explicit narrow IP prefixes")
		}
		for _, peer := range c.TrustedAuthentication.Peers {
			ip, network, err := net.ParseCIDR(peer)
			if err != nil || ip.IsUnspecified() || ip.IsMulticast() {
				return errors.New("invalid trusted_authentication peer prefix")
			}
			ones, _ := network.Mask.Size()
			if ones == 0 {
				return errors.New("trusted_authentication cannot trust all peers")
			}
		}
		if c.TrustedAuthentication.TimeoutMS == 0 {
			c.TrustedAuthentication.TimeoutMS = 10000
		}
		if c.TrustedAuthentication.TimeoutMS < 1 || c.TrustedAuthentication.TimeoutMS > 120000 {
			return errors.New("trusted_authentication timeout outside supported range")
		}
	} else if c.TrustedAuthentication.AuthservID != "" || len(c.TrustedAuthentication.Peers) != 0 || c.TrustedAuthentication.TimeoutMS != 0 {
		return errors.New("trusted_authentication settings without trusted-authentication stage")
	}
	if seen["dkim-sign"] {
		if err := validateSigning("dkim_sign", &c.DKIMSign); err != nil {
			return err
		}
		switch c.DKIMSign.Mode {
		case "":
			c.DKIMSign.Mode = SignAlways
		case SignAlways, SignOnPolicyChange:
		default:
			return errors.New("dkim_sign.mode must be always or on-policy-change")
		}
		if c.DKIMSign.Mode == SignOnPolicyChange && !seen["external-policy"] {
			return errors.New("dkim_sign.mode on-policy-change requires external-policy")
		}
	} else if c.DKIMSign.configured() {
		return errors.New("dkim_sign settings without dkim-sign stage")
	}
	if seen["arc-seal"] {
		if c.ARCSeal.Mode != "" {
			return errors.New("arc_seal does not support mode")
		}
		if err := validateSigning("arc_seal", &c.ARCSeal); err != nil {
			return err
		}
		for _, name := range c.ARCSeal.Headers {
			switch strings.ToLower(name) {
			case "authentication-results", "arc-authentication-results", "arc-message-signature", "arc-seal":
				return errors.New("arc_seal.headers cannot contain authentication/ARC fields")
			}
		}
	} else if c.ARCSeal.configured() {
		return errors.New("arc_seal settings without arc-seal stage")
	}
	return nil
}

func (s DKIMSign) configured() bool {
	return s.Domain != "" || s.Selector != "" || s.PrivateKey != "" || len(s.Headers) != 0 || s.Mode != ""
}

func validateSigning(label string, s *DKIMSign) error {
	if err := validDomain(s.Domain); err != nil {
		return fmt.Errorf("%s.domain: %w", label, err)
	}
	if err := validDomain(s.Selector); err != nil || strings.Contains(s.Selector, ".") {
		return fmt.Errorf("%s.selector must be a single DNS label", label)
	}
	if !strings.HasPrefix(s.PrivateKey, "/") || len(s.PrivateKey) == 1 {
		return fmt.Errorf("%s.private_key must be an absolute path", label)
	}
	if len(s.Headers) == 0 {
		s.Headers = []string{"From", "To", "Subject", "Date", "Message-ID", "MIME-Version", "Content-Type", "Content-Transfer-Encoding"}
	}
	seenFrom := false
	for _, header := range s.Headers {
		if !validHeaderName(header) {
			return fmt.Errorf("invalid %s signed header name", label)
		}
		seenFrom = seenFrom || strings.EqualFold(header, "From")
	}
	if !seenFrom {
		return fmt.Errorf("%s.headers must include From", label)
	}
	return nil
}

func validHeaderName(value string) bool {
	if value == "" {
		return false
	}
	for _, c := range []byte(value) {
		if c < 33 || c > 126 || c == ':' {
			return false
		}
	}
	return true
}

func validDomain(domain string) error {
	if len(domain) < 1 || len(domain) > 253 {
		return errors.New("invalid DNS domain")
	}
	for _, label := range strings.Split(domain, ".") {
		if len(label) == 0 || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
			return errors.New("invalid DNS label")
		}
		for _, c := range []byte(label) {
			if !(c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c >= '0' && c <= '9' || c == '-') {
				return errors.New("invalid DNS label")
			}
		}
	}
	return nil
}

func (p ExternalPolicy) Timeout() time.Duration { return time.Duration(p.TimeoutMS) * time.Millisecond }
