// Package kit embeds the configurable Milter runtime without CLI or signal handling.
package kit

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"os"
	"strings"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/adapter"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/arcseal"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/authentication"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/mime7bit"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyipc"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/policyv2"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/signing"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
)

type Config = config.Config
type Limits = config.Limits
type Spool = config.Spool
type Authentication = config.Authentication
type TrustedAuthentication = config.TrustedAuthentication
type Signing = config.DKIMSign
type ExternalPolicy = config.ExternalPolicy

// Check validates configuration and signing keys without opening listeners or spool.
func Check(settings Config) error {
	return CheckListeners([]Listener{{Name: "default", Config: settings}})
}

// Serve owns the configured listener, spool and policy clients until it returns.
// Cancellation stops admission and allows ten seconds for in-flight sessions.
// The caller owns signal handling and the logger; neither is modified or closed.
func Serve(ctx context.Context, settings Config, logger *slog.Logger) error {
	return ServeListeners(ctx, []Listener{{Name: "default", Config: settings}}, logger)
}

func prepareServer(settings Config, logger *slog.Logger, check bool) (_ *adapter.MilterServer, _ func(), err error) {
	var store *spool.Store
	var client *policyipc.Client
	cleanup := func() {
		if client != nil {
			client.Close()
		}
		if store != nil {
			if err := store.Close(); err != nil {
				logger.Error("spool cleanup failed", "error", err)
			}
		}
	}
	defer func() {
		if check || err != nil {
			cleanup()
		}
	}()
	if !check && settings.Spool.Directory != "" {
		store, err = spool.Open(settings.Spool.Directory, spool.Limits{Bytes: settings.Spool.Bytes, Files: settings.Spool.Files, FileBytes: int64(settings.Limits.MessageBytes)})
		if err != nil {
			return nil, nil, fmt.Errorf("spool: %w", err)
		}
	}
	limits := message.Limits{MessageBytes: settings.Limits.MessageBytes, HeaderBytes: settings.Limits.HeaderBytes, Headers: settings.Limits.Headers, Recipients: settings.Limits.Recipients}
	var stages []pipeline.Stage
	for _, name := range settings.Pipeline {
		switch name {
		case "authentication":
			stages = append(stages, authentication.New(settings.Authentication))
		case "trusted-authentication":
			stage, err := authentication.NewTrusted(settings.TrustedAuthentication)
			if err != nil {
				return nil, nil, err
			}
			stages = append(stages, stage)
		case "external-policy":
			ipcLimits := policyipc.DefaultLimits()
			ipcLimits.FrameBytes, ipcLimits.PayloadBytes, ipcLimits.MessageBytes = settings.ExternalPolicy.MaxRequestBytes, int64(settings.ExternalPolicy.MaxPayloadBytes), int64(settings.Limits.MessageBytes)
			var options []policyipc.Option
			if settings.ExternalPolicy.PoolConnections > 0 {
				options = append(options, policyipc.WithPool(settings.ExternalPolicy.PoolConnections, time.Duration(settings.ExternalPolicy.IdleTimeoutMS)*time.Millisecond))
			}
			client, err = policyipc.New(settings.ExternalPolicy.Socket, settings.ExternalPolicy.Timeout(), ipcLimits, options...)
			if err != nil {
				return nil, nil, err
			}
			if !check {
				stage, err := policyv2.New(client, store, settings.ExternalPolicy.Timeout(), settings.ExternalPolicy.Concurrency)
				if err != nil {
					return nil, nil, err
				}
				stages = append(stages, stage)
			}
		case "dkim-sign":
			stage, err := signing.New(settings.DKIMSign)
			if err != nil {
				return nil, nil, fmt.Errorf("dkim-sign: %w", err)
			}
			stages = append(stages, mime7bit.New(settings.DKIMSign, store, limits), stage)
		case "arc-seal":
			stage, err := arcseal.New(settings.ARCSeal)
			if err != nil {
				return nil, nil, fmt.Errorf("arc-seal: %w", err)
			}
			stages = append(stages, stage)
		}
	}
	if check {
		return nil, nil, nil
	}
	server := adapter.New(pipeline.New(stages, limits), limits, settings.Limits.Connections, logger, adapter.WithSpool(store), adapter.WithFrameLimit(settings.Limits.FrameBytes))
	return server, cleanup, nil
}

// Never unlink an unrelated path: a stale Unix socket needs operator attention.
func listen(address string) (net.Listener, func(), error) {
	if strings.HasPrefix(address, "tcp:") {
		ln, err := net.Listen("tcp", strings.TrimPrefix(address, "tcp:"))
		return ln, func() {
			if ln != nil {
				_ = ln.Close()
			}
		}, err
	}
	path := strings.TrimPrefix(address, "unix:")
	if _, err := os.Lstat(path); err == nil {
		return nil, nil, fmt.Errorf("refusing to overwrite socket path %s", path)
	} else if !errors.Is(err, os.ErrNotExist) {
		return nil, nil, err
	}
	ln, err := net.Listen("unix", path)
	if err != nil {
		return nil, nil, err
	}
	if err := os.Chmod(path, 0o660); err != nil {
		_ = ln.Close()
		return nil, nil, err
	}
	// net.UnixListener unlinks on Close. Turn that off to verify ownership first.
	ln.(*net.UnixListener).SetUnlinkOnClose(false)
	owned, err := os.Lstat(path)
	if err != nil {
		_ = ln.Close()
		return nil, nil, err
	}
	return ln, func() {
		_ = ln.Close()
		if current, err := os.Lstat(path); err == nil && os.SameFile(owned, current) {
			_ = os.Remove(path)
		}
	}, nil
}
