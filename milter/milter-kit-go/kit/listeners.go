package kit

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/adapter"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/config"
)

type Listener = config.Listener

// Load reads and validates a YAML document containing named listeners.
func Load(path string) ([]Listener, error) { return config.Load(path) }

// CheckListeners validates every pipeline and signing key without binding sockets or opening spools.
func CheckListeners(listeners []Listener) error {
	validated, err := config.ValidateListeners(listeners)
	if err != nil {
		return err
	}
	for _, listener := range validated {
		if _, _, err := prepareServer(listener.Config, slog.Default(), true); err != nil {
			return fmt.Errorf("listener %q: %w", listener.Name, err)
		}
	}
	return nil
}

// ServeListeners manages named listeners in one process. It binds all sockets
// before serving any of them. Cancellation or a listener failure shuts them all down.
func ServeListeners(ctx context.Context, listeners []Listener, logger *slog.Logger) error {
	validated, err := config.ValidateListeners(listeners)
	if err != nil {
		return err
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	if logger == nil {
		logger = slog.Default()
	}
	type endpoint struct {
		name    string
		server  *adapter.MilterServer
		socket  net.Listener
		address string
		log     *slog.Logger
	}
	endpoints := make([]endpoint, 0, len(validated))
	for _, listener := range validated {
		log := logger.With("listener", listener.Name)
		server, cleanup, err := prepareServer(listener.Config, log, false)
		if err != nil {
			return fmt.Errorf("listener %q: %w", listener.Name, err)
		}
		defer cleanup()
		endpoints = append(endpoints, endpoint{name: listener.Name, server: server, address: listener.Config.Listen, log: log})
	}
	for i := range endpoints {
		if err := ctx.Err(); err != nil {
			return err
		}
		endpoint := &endpoints[i]
		socket, cleanup, err := listen(endpoint.address)
		if err != nil {
			return fmt.Errorf("listener %q (%s): %w", endpoint.name, endpoint.address, err)
		}
		defer cleanup()
		endpoint.socket = socket
	}

	stopped := make(chan error, len(endpoints))
	for _, endpoint := range endpoints {
		go func() {
			if err := endpoint.server.Serve(endpoint.socket); err != nil {
				stopped <- fmt.Errorf("listener %q stopped: %w", endpoint.name, err)
			} else {
				stopped <- fmt.Errorf("listener %q stopped", endpoint.name)
			}
		}()
		endpoint.log.Info("milter listening", "address", endpoint.address)
	}

	var serveErr error
	remaining := len(endpoints)
	select {
	case <-ctx.Done():
	case serveErr = <-stopped:
		remaining--
	}
	shutdown, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	shutdownResults := make(chan error, len(endpoints))
	for _, endpoint := range endpoints {
		go func() {
			err := endpoint.server.Shutdown(shutdown)
			if err != nil {
				err = fmt.Errorf("listener %q shutdown: %w", endpoint.name, err)
			}
			shutdownResults <- err
		}()
	}
	shutdownErrors := []error{serveErr}
	for range endpoints {
		shutdownErrors = append(shutdownErrors, <-shutdownResults)
	}
	for range remaining {
		<-stopped
	}
	return errors.Join(shutdownErrors...)
}
