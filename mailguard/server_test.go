package main

import (
	"context"
	"net"
	"strings"
	"testing"
	"time"

	milter "github.com/d--j/go-milter"
)

func TestPassthroughOnNamedListeners(t *testing.T) {
	const timeout = 5 * time.Second
	listeners := make(map[string]net.Listener)
	for _, name := range []string{"before_amavis", "after_amavis"} {
		listener, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { listener.Close() })
		listeners[name] = listener
	}

	ctx, cancel := context.WithCancel(t.Context())
	done := make(chan error, 1)
	go func() { done <- serveListeners(ctx, listeners) }()
	t.Cleanup(func() {
		cancel()
		select {
		case err := <-done:
			if err != nil {
				t.Errorf("server stopped with an error: %v", err)
			}
		case <-time.After(timeout):
			t.Error("server did not stop after cancellation")
		}
	})

	for name, listener := range listeners {
		t.Run(name, func(t *testing.T) {
			client := milter.NewClient("tcp", listener.Addr().String(),
				milter.WithDialer(&net.Dialer{Timeout: timeout}),
				milter.WithReadTimeout(timeout),
				milter.WithWriteTimeout(timeout),
			)
			session, err := client.Session(nil)
			if err != nil {
				t.Fatal(err)
			}
			defer session.Close()

			if session.ActionOption(milter.AllClientSupportedActionMasks) {
				t.Error("passthrough negotiated actions that can modify the message")
			}
			if !session.ProtocolOption(milter.OptNoHeaders) || !session.ProtocolOption(milter.OptNoBody) {
				t.Error("passthrough did not opt out of receiving headers and body")
			}

			checkContinue := func(action *milter.Action, err error) {
				t.Helper()
				if err != nil {
					t.Fatal(err)
				}
				if action.Type != milter.ActionContinue {
					t.Fatalf("expected continue, got %v", action.Type)
				}
			}
			checkContinue(session.Conn("sender.test", milter.FamilyInet, 25, "127.0.0.1"))
			checkContinue(session.Helo("sender.test"))
			checkContinue(session.Mail("sender@sender.test", ""))
			checkContinue(session.Rcpt("recipient@receiver.test", ""))
			checkContinue(session.DataStart())
			checkContinue(session.HeaderField("Subject", "Passthrough", nil))
			checkContinue(session.HeaderEnd())
			changes, action, err := session.BodyReadFrom(strings.NewReader("Unchanged message\r\n"))
			if err != nil {
				t.Fatal(err)
			}
			if action.Type != milter.ActionAccept || len(changes) != 0 {
				t.Fatalf("expected accept without changes, got %v with %v", action.Type, changes)
			}
		})
	}
}
