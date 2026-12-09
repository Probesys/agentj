package config

import (
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
)

func TestLoadRejectsInvalidConfiguration(t *testing.T) {
	for _, tc := range []struct {
		name, source, want string
	}{
		{"unknown", "pipeline: [passthrough], limts: 2", "field limts not found"},
		{"unknown-nested", "pipeline: [passthrough], limits: {connection: 2}", "field connection not found"},
		{"missing-signing-domain", "pipeline: [dkim-sign]", "dkim_sign.domain"},
		{"unsafe-order", "pipeline: [dkim-sign, external-policy]", "mutating stage"},
		{"auth-after-policy", "pipeline: [external-policy, authentication]", "authentication must run before"},
		{"mixed", "pipeline: [passthrough, external-policy]", "only stage"},
		{"arc-without-local-auth", "pipeline: [arc-seal]", "requires local authentication"},
		{"arc-before-policy", "pipeline: [authentication, arc-seal, external-policy]", "final stage"},
		{"trusted-without-peers", "pipeline: [trusted-authentication], trusted_authentication: {authserv_id: mx.test}", "peers"},
		{"trusted-all-peers", "pipeline: [trusted-authentication], trusted_authentication: {authserv_id: mx.test, peers: [0.0.0.0/0]}", "peer"},
		{"trusted-after-policy", "pipeline: [external-policy, trusted-authentication]", "before any policy"},
		{"v2-without-spool", "pipeline: [external-policy], external_policy: {version: 2, socket: /policy.sock}", "spool.directory"},
		{"invalid-frame-limit", "pipeline: [passthrough], limits: {frame_bytes: 2000000}", "frame_bytes"},
		{"removed-protocol", "pipeline: [external-policy], external_policy: {version: 1, socket: /policy.sock}, spool: {directory: /source}", "external_policy.version must be 2"},
		{"unknown-protocol", "pipeline: [external-policy], external_policy: {version: 3, socket: /policy.sock}", "version"},
		{"unknown-signing-mode", "pipeline: [dkim-sign], dkim_sign: {domain: mail.test, selector: s, private_key: /key.pem, mode: sometimes}", "dkim_sign.mode"},
		{"missing-policy-for-signing-mode", "pipeline: [dkim-sign], dkim_sign: {domain: mail.test, selector: s, private_key: /key.pem, mode: on-policy-change}", "requires external-policy"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			source := "listeners:\n  sample: {listen: 'tcp:127.0.0.1:9999', " + tc.source + "}\n"
			_, err := Load(writeConfig(t, source))
			if err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("want %q, received %v", tc.want, err)
			}
		})
	}
}

func TestDKIMSigningMode(t *testing.T) {
	for value, want := range map[string]string{"": SignAlways, ", mode: always": SignAlways, ", mode: on-policy-change": SignOnPolicyChange} {
		listeners, err := Load(writeConfig(t, `listeners:
  sample:
    listen: tcp:127.0.0.1:9999
    pipeline: [external-policy, dkim-sign]
    external_policy: {socket: /policy.sock}
    spool: {directory: /source}
    dkim_sign: {domain: mail.test, selector: s, private_key: /key.pem`+value+`}`))
		if err != nil {
			t.Fatal(err)
		}
		if policy := listeners[0].Config.ExternalPolicy; policy.Version != 2 || policy.MaxRequestBytes != 256<<10 || policy.MaxResponseBytes != 256<<10 {
			t.Errorf("unexpected default policy protocol or frame limits: %+v", policy)
		}
		if got := listeners[0].Config.DKIMSign.Mode; got != want {
			t.Errorf("mode = %q, want %q", got, want)
		}
	}
}

func TestLoadRejectsAmbiguousListeners(t *testing.T) {
	const before = "  before: {listen: 'tcp:127.0.0.1:9999', pipeline: [passthrough]}\n"
	for _, tc := range []struct {
		name, source, want string
	}{
		{"empty", "listeners: {}\n", "at least one listener"},
		{"legacy-toml", "listen = 'tcp:127.0.0.1:9999'\npipeline = ['passthrough']\n", "cannot unmarshal"},
		{"duplicate-name", "listeners:\n" + before + before, "already defined"},
		{"duplicate-address", "listeners:\n" + before + strings.Replace(before, "before:", "after:", 1), "share listen address"},
		{"unknown-second", "listeners:\n" + before + "  after: {listen: 'tcp:127.0.0.1:9998', pipeline: [passthrough], extra: true}\n", "field extra not found"},
		{"invalid-address", "listeners:\n" + strings.Replace(before, ":9999", "", 1), "invalid TCP"},
		{"multiple-documents", "listeners:\n" + before + "---\nlisteners:\n" + before, "exactly one YAML document"},
		{"invalid-spool-sharing", `listeners:
  before: {listen: 'tcp:127.0.0.1:9998', pipeline: [passthrough], spool: {directory: /source}}
  after: {listen: 'tcp:127.0.0.1:9999', pipeline: [passthrough], spool: {directory: /source/.}}
`, "share spool directory"},
	} {
		t.Run(tc.name, func(t *testing.T) {
			if _, err := Load(writeConfig(t, tc.source)); err == nil || !strings.Contains(err.Error(), tc.want) {
				t.Fatalf("want %q, received %v", tc.want, err)
			}
		})
	}
}

func TestLoadKeepsListenerLimitsIndependent(t *testing.T) {
	listeners, err := Load(writeConfig(t, `listeners:
  before:
    listen: tcp:127.0.0.1:9998
    pipeline: [passthrough]
    limits: {connections: 7, message_bytes: 4096}
  after:
    listen: unix:/run/after.sock
    pipeline: [passthrough]
    limits: {frame_bytes: 65536}
`))
	if err != nil {
		t.Fatal(err)
	}
	if len(listeners) != 2 {
		t.Fatalf("want two listeners, got %d", len(listeners))
	}
	after, before := listeners[0], listeners[1]
	if after.Name != "after" || after.Config.Limits.Connections != 128 ||
		after.Config.Limits.MessageBytes != 25<<20 || after.Config.Limits.FrameBytes != 65536 {
		t.Fatalf("unexpected after listener: %+v", after)
	}
	if before.Name != "before" || before.Config.Limits.Connections != 7 ||
		before.Config.Limits.MessageBytes != 4096 || before.Config.Limits.FrameBytes != 1<<20 {
		t.Fatalf("unexpected before listener: %+v", before)
	}
}

func writeConfig(t *testing.T, source string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "settings.yaml")
	if err := os.WriteFile(path, []byte(source), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestSingleListenerProfiles(t *testing.T) {
	for _, tc := range []struct {
		name    string
		stages  []string
		usesPHP bool
	}{
		{"before-amavis.yaml", []string{"authentication"}, false},
		{"sign-only.yaml", []string{"dkim-sign"}, false},
		{"arc-seal.yaml", []string{"authentication", "dkim-sign", "arc-seal"}, false},
		{"after-amavis-arc.yaml", []string{"trusted-authentication", "external-policy", "dkim-sign", "arc-seal"}, true},
		{"external-policy-v2.yaml", []string{"external-policy"}, true},
	} {
		t.Run(tc.name, func(t *testing.T) {
			listeners, err := Load(filepath.Join("..", "..", "tests", "config", tc.name))
			if err != nil {
				t.Fatal(err)
			}
			if len(listeners) != 1 {
				t.Fatalf("want one listener, got %d", len(listeners))
			}
			settings := listeners[0].Config
			if !slices.Equal(settings.Pipeline, tc.stages) || (settings.ExternalPolicy.Socket != "") != tc.usesPHP {
				t.Fatalf("unexpected mode or PHP requirements: %+v", settings)
			}
		})
	}
}

func TestURLMilterExample(t *testing.T) {
	listeners, err := Load(filepath.Join("..", "..", "config", "urlmilter.yaml"))
	if err != nil {
		t.Fatal(err)
	}
	if len(listeners) != 2 || listeners[0].Name != "after_amavis" || listeners[1].Name != "before_amavis" {
		t.Fatalf("unexpected listeners: %+v", listeners)
	}
	after, before := listeners[0].Config, listeners[1].Config
	if !slices.Equal(after.Pipeline, []string{"trusted-authentication", "external-policy", "dkim-sign"}) ||
		!slices.Equal(before.Pipeline, []string{"authentication"}) ||
		before.Authentication.AuthservID != after.TrustedAuthentication.AuthservID ||
		after.ExternalPolicy.Version != 2 || before.ExternalPolicy.Socket != "" {
		t.Fatalf("unexpected pipeline configuration: %+v", listeners)
	}
}

func TestV2PoolAndSpoolBounds(t *testing.T) {
	base := Config{Listen: "tcp:127.0.0.1:0", Pipeline: []string{"external-policy"}, ExternalPolicy: ExternalPolicy{Version: 2, Socket: "/policy.sock"}, Spool: Spool{Directory: "/source"}}
	for _, tc := range []struct {
		name   string
		change func(*Config)
	}{
		{"pool-too-large", func(c *Config) { c.ExternalPolicy.PoolConnections = 5; c.ExternalPolicy.Concurrency = 4 }},
		{"idle-without-pool", func(c *Config) { c.ExternalPolicy.IdleTimeoutMS = 1000 }},
		{"spool-too-small", func(c *Config) { c.Spool.Bytes = 1000 }},
		{"root-spool", func(c *Config) { c.Spool.Directory = "/" }},
	} {
		t.Run(tc.name, func(t *testing.T) {
			c := base
			tc.change(&c)
			if err := c.Validate(); err == nil {
				t.Fatal("unsafe configuration accepted")
			}
		})
	}
	valid := base
	valid.ExternalPolicy.PoolConnections = 2
	if err := valid.Validate(); err != nil {
		t.Fatal(err)
	}
	if valid.ExternalPolicy.IdleTimeoutMS != 10000 || valid.ExternalPolicy.Version != 2 {
		t.Fatal("missing pool defaults")
	}
}
