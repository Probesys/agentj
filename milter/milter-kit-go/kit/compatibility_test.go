package kit_test

import (
	"context"
	"log/slog"
	"testing"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/kit"
)

var _ func(string) ([]kit.Listener, error) = kit.Load
var _ func(kit.Config) error = kit.Check
var _ func(context.Context, kit.Config, *slog.Logger) error = kit.Serve
var _ func([]kit.Listener) error = kit.CheckListeners
var _ func(context.Context, []kit.Listener, *slog.Logger) error = kit.ServeListeners

func TestBaselineConfigurationSurface(t *testing.T) {
	settings := kit.Config{
		Listen: "tcp:127.0.0.1:0", Pipeline: []string{"passthrough"},
		Limits:         kit.Limits{FrameBytes: 1048576, HeaderBytes: 131072, MessageBytes: 26214400, Headers: 1000, Recipients: 1000, Connections: 32},
		Spool:          kit.Spool{Directory: "", Bytes: 0, Files: 0},
		Authentication: kit.Authentication{}, TrustedAuthentication: kit.TrustedAuthentication{},
		ExternalPolicy: kit.ExternalPolicy{}, DKIMSign: kit.Signing{}, ARCSeal: kit.Signing{},
	}
	if err := settings.Validate(); err != nil {
		t.Fatal(err)
	}
	if err := kit.Check(settings); err != nil {
		t.Fatal(err)
	}
	auth := kit.Authentication{AuthservID: "mx.example.test", EnforceDMARC: true, TimeoutMS: 1000}
	if auth.Timeout() != time.Second {
		t.Fatal("authentication timeout changed")
	}
	_ = kit.TrustedAuthentication{AuthservID: "mx.example.test", Peers: []string{"192.0.2.7/32"}, TimeoutMS: 1000}
	_ = kit.Signing{Domain: "example.test", Selector: "mail", PrivateKey: "/keys/key.pem", Headers: []string{"From"}}
	_ = kit.ExternalPolicy{Version: 2, Socket: "/run/policy.sock", TimeoutMS: 1000, MaxRequestBytes: 262144,
		MaxResponseBytes: 262144, MaxPayloadBytes: 1048576, Concurrency: 4, PoolConnections: 2, IdleTimeoutMS: 1000}
}
