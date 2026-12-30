package main

import (
	"context"
	"net"
	"strings"
	"testing"
	"time"

	milter "github.com/d--j/go-milter"
)

func TestNamedListenerModes(t *testing.T) {
	const timeout = 5 * time.Second
	ctx, cancel := context.WithCancel(t.Context())
	defer cancel()

	listeners := make(map[string]*mailguardListener)
	for name, config := range map[string]listenerConfig{
		"before_amavis": {Pipeline: []milterStage{stageAuthentication}, authservDomain: "mx.installation.example"},
		"after_amavis":  {},
	} {
		listener, err := net.Listen("tcp", "127.0.0.1:0")
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { listener.Close() })
		server, err := newMilterServer(ctx, config)
		if err != nil {
			t.Fatal(err)
		}
		t.Cleanup(func() { server.Close() })
		listeners[name] = &mailguardListener{Listener: listener, config: config, server: server}
	}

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
			authenticate := len(listener.config.Pipeline) != 0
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

			if authenticate {
				if !session.ActionOption(milter.OptAddHeader) || session.ProtocolOption(milter.OptNoHeaders) {
					t.Fatal("authentication must receive headers and be able to insert its result")
				}
			} else if session.ActionOption(milter.AllClientSupportedActionMasks) ||
				!session.ProtocolOption(milter.OptNoHeaders) {
				t.Error("passthrough negotiated actions that can modify the message")
			}
			if !session.ProtocolOption(milter.OptNoBody) {
				t.Error("received body callbacks")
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
			checkContinue(session.Helo("127.0.0.1"))
			checkContinue(session.Mail("", ""))
			checkContinue(session.Rcpt("recipient@receiver.test", ""))
			checkContinue(session.DataStart())
			checkContinue(session.HeaderField("Subject", "Passthrough", nil))
			checkContinue(session.HeaderField("Authentication-Results",
				"opendkim.mx.installation.example; dkim=fail header.d=sender.test", nil))
			checkContinue(session.HeaderEnd())
			changes, action, err := session.BodyReadFrom(strings.NewReader("Unchanged message\r\n"))
			if err != nil {
				t.Fatal(err)
			}
			expectedChanges := 0
			if authenticate {
				expectedChanges = 1
			}
			if action.Type != milter.ActionAccept || len(changes) != expectedChanges {
				t.Fatalf("expected accept with %d changes, got %v with %v", expectedChanges, action.Type, changes)
			}
			if authenticate {
				change := changes[0]
				if change.Type != milter.ActionInsertHeader || change.HeaderIndex != 0 ||
					change.HeaderName != "Authentication-Results" ||
					!strings.HasPrefix(change.HeaderValue, "mailguard.mx.installation.example;") ||
					!strings.Contains(change.HeaderValue, "dkim=fail header.d=sender.test") {
					t.Fatalf("expected local authentication header, got %+v", change)
				}
			}
		})
	}
}

func TestServeRejectsUnsupportedPipelineBeforeBinding(t *testing.T) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()

	settings := map[string]listenerConfig{
		"after_amavis": {Listen: "tcp:" + listener.Addr().String(), Pipeline: []milterStage{"unknown"}},
	}
	err = serve(t.Context(), settings)
	if err == nil || !strings.Contains(err.Error(), `listener "after_amavis": unknown milter stage "unknown"`) {
		t.Fatalf("expected a configuration error, got %v", err)
	}
}
