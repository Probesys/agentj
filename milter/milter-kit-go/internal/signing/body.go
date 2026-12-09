package signing

import (
	"context"
	"crypto"
	"errors"
	"io"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
	"github.com/masa23/mmauth"
)

var relaxedSHA256 = mmauth.BodyCanonicalizationAndAlgorithm{Body: mmauth.CanonicalizationRelaxed, Algorithm: crypto.SHA256}

// BodyHasher streams an unlimited relaxed/SHA-256 DKIM or ARC body hash.
type BodyHasher struct{ stream *mmauth.MMAuth }

func NewBodyHasher() (*BodyHasher, error) {
	stream := mmauth.NewMMAuth()
	stream.AddBodyHash(relaxedSHA256)
	// The synthetic header starts the hash-only parser. Only BODY bytes are hashed.
	if _, err := stream.Write([]byte("From: body-hash@example.invalid\r\n\r\n")); err != nil {
		return nil, errors.Join(err, stream.Close())
	}
	return &BodyHasher{stream: stream}, nil
}

func (h *BodyHasher) Write(data []byte) (int, error) { return h.stream.Write(data) }

// Close releases the stream even if the caller abandons the hash.
func (h *BodyHasher) Close() error { return h.stream.Close() }

// Finish includes the final canonicalized line and returns the base64 digest.
func (h *BodyHasher) Finish() (string, error) {
	if err := h.Close(); err != nil {
		return "", err
	}
	digest := h.stream.GetBodyHash(relaxedSHA256)
	if digest == "" {
		return "", errors.New("missing relaxed body hash")
	}
	return digest, nil
}

// HashBody reuses the digest of a rewritten body when available. DKIM and ARC
// both use the same canonicalization and digest.
func HashBody(ctx context.Context, snapshot message.Snapshot) (string, error) {
	if err := ctx.Err(); err != nil {
		return "", err
	}
	if snapshot.RelaxedBodySHA256 != "" {
		return snapshot.RelaxedBodySHA256, nil
	}
	body, err := snapshot.OpenBody()
	if err != nil {
		return "", err
	}
	defer body.Close()
	hasher, err := NewBodyHasher()
	if err != nil {
		return "", err
	}
	defer hasher.Close()

	buffer := make([]byte, 32<<10)
	for {
		if err := ctx.Err(); err != nil {
			return "", err
		}
		n, err := body.Read(buffer)
		if err != nil && err != io.EOF {
			return "", err
		}
		if n > 0 {
			if _, writeErr := hasher.Write(buffer[:n]); writeErr != nil {
				return "", writeErr
			}
		}
		if err == io.EOF {
			return hasher.Finish()
		}
	}
}
