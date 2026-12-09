package policyipc

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"regexp"
	"time"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/Probesys/agentj/milter/milter-kit-go/internal/pipeline"
)

var sourceName = regexp.MustCompile(`^message-[0-9a-f]{32}\.eml$`)

type Client struct {
	socket  string
	timeout time.Duration
	limits  Limits
	pool    *connectionPool
}

func New(socket string, timeout time.Duration, limits Limits, options ...Option) (*Client, error) {
	if socket == "" || socket[0] != '/' || timeout <= 0 || timeout > 2*time.Minute {
		return nil, errors.New("IPC v2 requires an absolute Unix socket and bounded timeout")
	}
	if err := limits.validate(); err != nil {
		return nil, err
	}
	client := &Client{socket: socket, timeout: timeout, limits: limits}
	for _, option := range options {
		if err := option(client); err != nil {
			return nil, err
		}
	}
	return client, nil
}

type envelope struct {
	Version int    `json:"version"`
	ID      string `json:"id"`
	Type    string `json:"type"`
}

type evaluation struct {
	envelope
	Request
}

type bodyOffer struct {
	envelope
	File File `json:"file"`
}

type bodyRequest struct {
	Version *int    `json:"version"`
	ID      *string `json:"id"`
	Type    *string `json:"type"`
}

type finalResponse struct {
	bodyRequest
	Decision     *pipeline.Decision  `json:"decision"`
	Mutations    *[]message.Mutation `json:"mutations"`
	Patches      *[]patch            `json:"patches"`
	PayloadBytes *int64              `json:"payload_bytes"`
}

// Exchange owns one connection and never retries. offer is invoked at most
// once, only after need_body; it must honor ctx and keep its source valid until
// the exchange finishes. The caller retains cleanup ownership on every path.
// An optional pool leases only for this exchange, never for assembly/DKIM.
func (c *Client) Exchange(ctx context.Context, request Request, offer func(context.Context) (File, error)) (Result, error) {
	ctx, cancel := context.WithTimeout(ctx, c.timeout)
	defer cancel()
	if err := validateSource(request.Source, c.limits); err != nil {
		return Result{}, err
	}
	if request.Message.Headers == nil || request.Message.Recipients == nil {
		return Result{}, errors.New("IPC v2 metadata arrays must not be null")
	}
	var nonce [16]byte
	if _, err := rand.Read(nonce[:]); err != nil {
		return Result{}, err
	}
	id := hex.EncodeToString(nonce[:])
	var conn net.Conn
	var err error
	if c.pool != nil {
		conn, err = c.pool.acquire(ctx, c.socket)
	} else {
		conn, err = (&net.Dialer{}).DialContext(ctx, "unix", c.socket)
	}
	if err != nil {
		return Result{}, err
	}
	reusable := false
	defer func() {
		if c.pool != nil {
			c.pool.release(conn, reusable && ctx.Err() == nil)
		} else {
			_ = conn.Close()
		}
	}()
	cancelled := make(chan struct{})
	stop := context.AfterFunc(ctx, func() { defer close(cancelled); _ = conn.Close() })
	defer func() {
		if !stop() {
			<-cancelled
		}
	}() // finish cancellation before returning a lease
	deadline, _ := ctx.Deadline()
	if err := conn.SetDeadline(deadline); err != nil {
		return Result{}, err
	}
	if err := writeFrame(conn, evaluation{envelope{Version, id, "evaluate"}, request}, c.limits.FrameBytes); err != nil {
		return Result{}, err
	}
	offered := false
	for {
		data, err := readFrame(conn, c.limits.FrameBytes)
		if err != nil {
			return Result{}, err
		}
		var tag struct {
			Type string `json:"type"`
		}
		if err := json.Unmarshal(data, &tag); err != nil {
			return Result{}, err
		}
		if tag.Type == "need_body" {
			var next bodyRequest
			if err := decodeStrict(data, &next); err != nil {
				return Result{}, err
			}
			if err := next.check(id, "need_body"); err != nil {
				return Result{}, err
			}
			if offered || offer == nil {
				return Result{}, errors.New("unexpected IPC v2 body request")
			}
			file, err := offer(ctx)
			if err != nil {
				return Result{}, fmt.Errorf("offer policy source: %w", err)
			}
			if !sourceName.MatchString(file.Name) {
				return Result{}, errors.New("invalid IPC v2 source basename")
			}
			if err := ctx.Err(); err != nil {
				return Result{}, err
			}
			if err := writeFrame(conn, bodyOffer{envelope{Version, id, "body"}, file}, c.limits.FrameBytes); err != nil {
				return Result{}, err
			}
			offered = true
			continue
		}
		var final finalResponse
		if err := decodeStrict(data, &final); err != nil {
			return Result{}, err
		}
		if err := final.check(id, "result"); err != nil {
			return Result{}, err
		}
		if final.Decision == nil || final.Mutations == nil || final.Patches == nil || final.PayloadBytes == nil {
			return Result{}, errors.New("missing IPC v2 result fields")
		}
		if err := validateProposals(*final.Decision, *final.Mutations, *final.Patches, *final.PayloadBytes, request.Source, c.limits, offered); err != nil {
			return Result{}, err
		}
		payload := make([]byte, int(*final.PayloadBytes))
		if _, err := io.ReadFull(conn, payload); err != nil {
			return Result{}, err
		}
		if err := ctx.Err(); err != nil {
			return Result{}, err
		}
		result := Result{Decision: *final.Decision, Mutations: *final.Mutations}
		if len(*final.Patches) != 0 {
			result.Body = &BodyEdits{source: request.Source, patches: *final.Patches, payload: payload}
		}
		reusable = true
		return result, nil
	}
}

func (r bodyRequest) check(id, kind string) error {
	if r.Version == nil || *r.Version != Version || r.ID == nil || *r.ID != id || r.Type == nil || *r.Type != kind {
		return errors.New("IPC v2 version, id or state mismatch")
	}
	return nil
}
