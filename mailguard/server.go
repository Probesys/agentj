package main

import (
	"context"
	"fmt"
	"log"
	"net"
	"strings"

	milter "github.com/d--j/go-milter"
)

type mailguardListener struct {
	net.Listener
	config listenerConfig
	server *milter.Server
}

func serve(ctx context.Context, settings map[string]listenerConfig) error {
	listeners := make(map[string]*mailguardListener, len(settings))
	for name, config := range settings {
		server, err := newMilterServer(ctx, config)
		if err != nil {
			return fmt.Errorf("listener %q: %w", name, err)
		}
		listener := &mailguardListener{config: config, server: server}
		defer func() {
			listener.server.Close()
			if listener.Listener != nil {
				listener.Close()
			}
		}()
		listeners[name] = listener
	}

	for name, listener := range listeners {
		address := strings.TrimPrefix(listener.config.Listen, "tcp:")
		socket, err := net.Listen("tcp", address)
		if err != nil {
			return fmt.Errorf("listen on %q: %w", name, err)
		}
		listener.Listener = socket
	}

	return serveListeners(ctx, listeners)
}

func serveListeners(ctx context.Context, listeners map[string]*mailguardListener) error {
	failures := make(chan error, len(listeners))
	for name, listener := range listeners {
		log.Printf("Mailguard listener %q listening on %s (pipeline=%v)", name, listener.Addr(), listener.config.Pipeline)
		go func() {
			if err := listener.server.Serve(listener.Listener); err != nil {
				failures <- fmt.Errorf("serve listener %q: %w", name, err)
			}
		}()
	}

	select {
	case <-ctx.Done():
		return nil
	case err := <-failures:
		return err
	}
}
