package main

import (
	"context"
	"fmt"
	"log"
	"net"

	milter "github.com/d--j/go-milter"
)

func serve(ctx context.Context, addresses map[string]string) error {
	listeners := make(map[string]net.Listener, len(addresses))
	for name, address := range addresses {
		listener, err := net.Listen("tcp", address)
		if err != nil {
			return fmt.Errorf("listen on %q: %w", name, err)
		}
		defer listener.Close()
		listeners[name] = listener
	}

	return serveListeners(ctx, listeners)
}

func serveListeners(ctx context.Context, listeners map[string]net.Listener) error {
	// Passthrough needs only the end-of-message event and does not request any actions.
	server := milter.NewServer(
		milter.WithMilter(func() milter.Milter { return milter.NoOpMilter{} }),
		milter.WithProtocols(milter.OptNoConnect|milter.OptNoHelo|milter.OptNoMailFrom|
			milter.OptNoRcptTo|milter.OptNoData|milter.OptNoHeaders|milter.OptNoEOH|
			milter.OptNoBody|milter.OptNoUnknown),
	)
	defer server.Close()

	failures := make(chan error, len(listeners))
	for name, listener := range listeners {
		log.Printf("Mailguard listener %q listening on %s in passthrough mode", name, listener.Addr())
		go func() {
			if err := server.Serve(listener); err != nil {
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
