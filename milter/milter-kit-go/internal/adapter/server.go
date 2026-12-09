// Package adapter translates Milter callbacks into bounded pipeline snapshots.
package adapter

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"sync/atomic"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/spool"
	milter "github.com/d--j/go-milter"
)

const actions = milter.OptAddHeader | milter.OptChangeHeader | milter.OptChangeBody |
	milter.OptAddRcpt | milter.OptRemoveRcpt | milter.OptChangeFrom | milter.OptQuarantine

type Server struct {
	engine      *pipeline.Engine
	limits      message.Limits
	connections int32
	retainBody  bool
	active      atomic.Int32
	log         *slog.Logger
	spool       *spool.Store
	frameBytes  int
}

type Option func(*Server)

func WithSpool(store *spool.Store) Option { return func(s *Server) { s.spool = store } }
func WithFrameLimit(bytes int) Option     { return func(s *Server) { s.frameBytes = bytes } }

// New requires a v6 MTA and preserves the leading whitespace of original headers.
// A callback that exceeds message limits returns a temporary SMTP failure.
func New(engine *pipeline.Engine, limits message.Limits, connections int, log *slog.Logger, options ...Option) *MilterServer {
	s := &Server{engine: engine, limits: limits, connections: int32(connections), retainBody: engine.RequiresBody(), log: log, frameBytes: 1 << 20}
	for _, option := range options {
		option(s)
	}
	server := milter.NewServer(
		milter.WithMilter(func() milter.Milter { return &backend{server: s} }),
		milter.WithActions(milter.OptAction(engine.RequiredActions())),
		milter.WithProtocols(milter.OptHeaderLeadingSpace|milter.OptNoConnReply|
			milter.OptNoHeloReply|milter.OptNoMailReply|milter.OptNoRcptReply|
			milter.OptNoDataReply|milter.OptNoEOHReply),
		milter.WithReadTimeout(5*time.Minute),
	)
	return &MilterServer{Server: server, frameBytes: s.frameBytes, connections: connections}
}

type backend struct {
	milter.NoOpMilter
	server        *Server
	acquired      bool
	context       message.Context
	msg           message.Snapshot
	feed          pipeline.VerificationFeed
	receivedBytes int // RFC headers + original body + the separating CRLF
	headerBytes   int
	captureFile   *spool.File
	bodyOffset    int64
	failed        bool
}

func (b *backend) NewConnection(_ milter.Modifier) error {
	if b.acquired { // QUIT_NC reuses this backend for a different SMTP connection.
		b.context = message.Context{Macros: make(map[string]map[string]string)}
		b.reset()
		return nil
	}
	for {
		n := b.server.active.Load()
		if n >= b.server.connections {
			return errors.New("connection limit reached")
		}
		if b.server.active.CompareAndSwap(n, n+1) {
			b.acquired = true
			b.context = message.Context{Macros: make(map[string]map[string]string)}
			b.reset()
			return nil
		}
	}
}

func (b *backend) Cleanup(_ milter.Modifier) {
	b.reset()
	if b.acquired {
		b.server.active.Add(-1)
		b.acquired = false
	}
}

func (b *backend) reset() {
	if b.msg.Resources != nil {
		if err := b.msg.Resources.Close(); err != nil && b.server.log != nil {
			b.server.log.Error("message resource cleanup failed", "error", err)
		}
	}
	b.captureFile, b.bodyOffset = nil, 0
	if b.feed != nil {
		b.feed.Abort()
		b.feed = nil
	}
	b.msg = message.Snapshot{Recipients: []string{}, Headers: []message.Header{}, Body: []byte{}, LeadingSpace: true, Resources: new(message.Resources)}
	b.receivedBytes = 2
	b.headerBytes = 0
	b.failed = false
	for _, stage := range []string{"M", "R", "T", "L", "N", "B", "E"} {
		delete(b.context.Macros, stage)
	}
}

func (b *backend) fail() (*milter.Response, error) {
	b.reset()
	b.failed = true
	return milter.RespTempFail, nil
}

func (b *backend) Connect(host, family string, port uint16, addr string, m milter.Modifier) (*milter.Response, error) {
	b.context.Hostname, b.context.Port = host, port
	b.context.IP = nil
	if family == "tcp4" || family == "tcp6" {
		ip := addr
		b.context.IP = &ip
	}
	b.capture("C", m, milter.MacroClientAddr, milter.MacroClientPort, milter.MacroDaemonName)
	return milter.RespContinue, nil
}

func (b *backend) Helo(name string, m milter.Modifier) (*milter.Response, error) {
	b.context.Helo = name
	delete(b.context.Macros, "H") // STARTTLS may cause a new HELO without old TLS macros.
	b.capture("H", m, milter.MacroTlsVersion)
	return milter.RespContinue, nil
}

func (b *backend) MailFrom(from, _ string, m milter.Modifier) (*milter.Response, error) {
	b.reset()
	b.feed = b.server.engine.NewVerificationFeed()
	b.msg.Sender = from
	b.capture("M", m, milter.MacroAuthAuthen, milter.MacroAuthType, milter.MacroMailAddr)
	return milter.RespContinue, nil
}

func (b *backend) RcptTo(to, _ string, m milter.Modifier) (*milter.Response, error) {
	if b.failed || len(b.msg.Recipients) >= b.server.limits.Recipients {
		return b.fail()
	}
	b.msg.Recipients = append(b.msg.Recipients, to)
	delete(b.context.Macros, "R")
	b.capture("R", m, milter.MacroRcptAddr)
	return milter.RespContinue, nil
}

func (b *backend) Data(m milter.Modifier) (*milter.Response, error) {
	b.capture("T", m, milter.MacroQueueId)
	return milter.RespContinue, nil
}

func (b *backend) Header(name, value string, m milter.Modifier) (*milter.Response, error) {
	headerBytes := message.HeaderSize(message.Header{Name: name, Value: []byte(value)})
	if b.failed || len(b.msg.Headers) >= b.server.limits.Headers || headerBytes > b.server.limits.MessageBytes-b.receivedBytes ||
		b.server.limits.HeaderBytes > 0 && headerBytes > b.server.limits.HeaderBytes-b.headerBytes {
		return b.fail()
	}
	b.msg.Headers = append(b.msg.Headers, message.Header{Name: name, Value: []byte(value)})
	if b.feed != nil {
		if err := b.feed.Header(name, []byte(value)); err != nil {
			return b.fail()
		}
	}
	b.receivedBytes += headerBytes
	b.headerBytes += headerBytes
	b.capture("L", m)
	return milter.RespContinue, nil
}

func (b *backend) Headers(m milter.Modifier) (*milter.Response, error) {
	if b.failed || b.captureFile != nil {
		return b.fail()
	}
	if b.feed != nil {
		if err := b.feed.EndHeaders(); err != nil {
			return b.fail()
		}
	}
	if b.server.retainBody && b.server.spool != nil {
		file, err := b.server.spool.Create()
		if err != nil {
			return b.fail()
		}
		if err := b.msg.Resources.Add(file); err != nil {
			return b.fail()
		}
		for _, header := range b.msg.Headers {
			if _, err := file.Write(message.HeaderLine(header)); err != nil {
				return b.fail()
			}
		}
		if _, err := file.Write([]byte("\r\n")); err != nil {
			return b.fail()
		}
		b.captureFile, b.bodyOffset = file, file.RawSize()
	}
	b.capture("N", m)
	return milter.RespContinue, nil
}

func (b *backend) BodyChunk(data []byte, m milter.Modifier) (*milter.Response, error) {
	if b.failed || len(data) > b.server.limits.MessageBytes-b.receivedBytes {
		return b.fail()
	}
	if b.feed != nil {
		if err := b.feed.Body(data); err != nil {
			return b.fail()
		}
	}
	if b.captureFile != nil {
		if _, err := b.captureFile.Write(data); err != nil {
			return b.fail()
		}
	} else if b.server.retainBody {
		if b.server.spool != nil {
			return b.fail()
		} // BODY before EOH
		b.msg.Body = append(b.msg.Body, data...)
	}
	b.msg.BodyBytes += len(data)
	b.receivedBytes += len(data)
	b.capture("B", m)
	return milter.RespContinue, nil
}

func (b *backend) Abort(_ milter.Modifier) error {
	b.reset()
	return nil
}

func (b *backend) EndOfMessage(m milter.Modifier) (*milter.Response, error) {
	started := time.Now()
	outcome := "tempfail"
	received := b.receivedBytes
	defer func() {
		queueID := ""
		for _, stage := range []string{"E", "T"} {
			if id := b.context.Macros[stage][milter.MacroQueueId]; id != "" {
				queueID = id
				break
			}
		}
		b.reset()
		if b.server.log != nil {
			fields := []any{"queue_id", queueID, "decision", outcome, "received_bytes", received, "duration_ms", time.Since(started).Milliseconds()}
			if b.server.spool != nil {
				usage := b.server.spool.Usage()
				fields = append(fields, "spool_bytes", usage.Bytes, "spool_files", usage.Files)
			}
			b.server.log.Info("message evaluated", fields...)
		}
	}()
	if b.failed {
		return milter.RespTempFail, nil
	}
	if b.captureFile != nil {
		if err := b.captureFile.Seal(b.bodyOffset); err != nil {
			return milter.RespTempFail, nil
		}
		b.msg.Content = b.captureFile
	}
	b.capture("E", m, milter.MacroQueueId)
	// A single total deadline covers the IPC exchange. Progress is sent separately
	// while waiting so an SMTP client does not time out on a slow policy worker.
	ctx, cancel := context.WithTimeout(context.Background(), 120*time.Second)
	defer cancel()
	if b.feed != nil {
		verifier, err := b.feed.Finish()
		if err != nil {
			b.server.log.Warn("streaming DKIM body hash failed", "error", err)
			return milter.RespTempFail, nil
		}
		b.msg.Verifier = verifier
	}
	done := make(chan struct{})
	exited := make(chan struct{})
	progress := make(chan error, 1)
	go func() {
		defer close(exited)
		ticker := time.NewTicker(5 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-done:
				return
			case <-ticker.C:
				if err := m.Progress(); err != nil {
					progress <- err
					cancel()
					return
				}
			}
		}
	}()
	decision, actions, err := b.server.engine.Run(ctx, b.context, b.msg)
	close(done)
	<-exited // Progress writes must finish before the action sequence starts.
	if err != nil {
		b.server.log.Warn("pipeline failed", "error", err)
		return milter.RespTempFail, nil
	}
	select {
	case err := <-progress:
		return nil, fmt.Errorf("milter progress failed: %w", err)
	default:
	}
	switch decision {
	case pipeline.Reject:
		outcome = "reject"
		return milter.RespReject, nil
	case pipeline.Tempfail:
		return milter.RespTempFail, nil
	case pipeline.Discard:
		outcome = "discard"
		return milter.RespDiscard, nil
	}
	if err := replay(m, actions); err != nil {
		b.server.log.Warn("unable to replay message actions", "error", err)
		return milter.RespTempFail, nil
	}
	outcome = "accept"
	return milter.RespAccept, nil
}

func (b *backend) capture(stage string, m milter.Modifier, names ...string) {
	for _, name := range names {
		if value, found := m.GetEx(name); found {
			if b.context.Macros[stage] == nil {
				b.context.Macros[stage] = make(map[string]string)
			}
			b.context.Macros[stage][name] = value
		}
	}
}

// Check every action before emitting the first packet. A broken socket while
// replaying terminates the Milter connection, leaving delivery to MTA policy.
func replay(m milter.Modifier, actions []message.Action) error {
	for _, action := range actions {
		var required milter.OptAction
		switch action.Type {
		case "add-header":
			required = milter.OptAddHeader
		case "change-header":
			required = milter.OptChangeHeader
		case "insert-header":
			required = milter.OptAddHeader
		case "replace-body":
			required = milter.OptChangeBody
		case "change-sender":
			required = milter.OptChangeFrom
		case "add-recipient":
			required = milter.OptAddRcpt
		case "delete-recipient":
			required = milter.OptRemoveRcpt
		case "quarantine":
			required = milter.OptQuarantine
		default:
			return fmt.Errorf("unknown action %q", action.Type)
		}
		if m.Actions()&required == 0 {
			return fmt.Errorf("action %q was not negotiated", action.Type)
		}
		if action.Type == "change-sender" && m.Version() < 6 {
			return errors.New("changing sender requires Milter v6")
		}
		if strings.Contains(action.Type, "header") {
			value := action.Header.Value
			if action.Type == "change-header" && action.Value != nil {
				value = *action.Value
			}
			if len(action.Name)+len(action.Header.Name)+len(value)+16 > 65535 {
				return errors.New("header action exceeds Milter packet limit")
			}
		}
	}
	for _, action := range actions {
		var err error
		switch action.Type {
		case "add-header":
			err = m.AddHeader(action.Header.Name, string(action.Header.Value))
		case "insert-header":
			err = m.InsertHeader(action.Index, action.Header.Name, string(action.Header.Value))
		case "change-header":
			var value string
			if action.Value != nil {
				value = string(*action.Value)
			}
			err = m.ChangeHeader(action.Index, action.Name, value)
		case "replace-body":
			snapshot := message.Snapshot{Body: action.Body, Content: action.Content}
			if snapshot.Content == nil && len(action.Body) == 0 || snapshot.Content != nil && snapshot.Content.Size() == 0 {
				err = m.ReplaceBodyRawChunk(nil)
			} else {
				reader, openErr := snapshot.OpenBody()
				if openErr != nil {
					return openErr
				}
				err = m.ReplaceBody(reader)
				err = errors.Join(err, reader.Close())
			}
		case "change-sender":
			err = m.ChangeFrom(action.Sender, "")
		case "add-recipient":
			err = m.AddRecipient(action.Recipient, "")
		case "delete-recipient":
			err = m.DeleteRecipient(action.Recipient)
		case "quarantine":
			err = m.Quarantine(action.Reason)
		}
		if err != nil {
			return fmt.Errorf("%s: %w", action.Type, err)
		}
	}
	return nil
}

var _ milter.Milter = (*backend)(nil)
