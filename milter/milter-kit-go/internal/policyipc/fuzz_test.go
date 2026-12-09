package policyipc

import (
	"bytes"
	"io"
	"testing"
)

func FuzzStrictFrames(f *testing.F) {
	for _, seed := range []string{
		`{"version":2,"id":"x","type":"need_body"}`,
		`{"version":2,"version":1}`,
		`{"patches":[{"start":10,"end":12,"length":0}]}`,
		`{"mutations":[{"type":"add-header","header":{"name":"X","value":"AP8="}}]}`,
		`null`, `[]`, `{"type":"result"} {}`, "\xff",
	} {
		f.Add([]byte(seed))
	}
	f.Fuzz(func(t *testing.T, data []byte) {
		if len(data) > 4096 {
			t.Skip()
		}
		var response finalResponse
		_ = decodeStrict(data, &response)
		_, _ = readFrame(bytes.NewReader(data), 4096)
	})
}

func FuzzPatchAssembly(f *testing.F) {
	f.Add(int64(10), int64(12), int64(2), int64(2))
	f.Add(int64(32), int64(32), int64(1), int64(1))
	f.Add(int64(-1), int64(12), int64(0), int64(0))
	f.Fuzz(func(t *testing.T, start, end, length, payloadBytes int64) {
		limits := DefaultLimits()
		limits.PayloadBytes = 4096
		source := Source{Size: 32, BodyOffset: 10}
		patches := []patch{{Start: start, End: end, Length: length}}
		if validateProposals("continue", nil, patches, payloadBytes, source, limits, true) != nil {
			return
		}
		payload := bytes.Repeat([]byte{'y'}, int(payloadBytes))
		edits := BodyEdits{source: source, patches: patches, payload: payload}
		body, err := io.ReadAll(edits.Reader(bytes.NewReader(bytes.Repeat([]byte{'x'}, 32))))
		if err != nil || int64(len(body)) != source.Size-source.BodyOffset-(end-start)+length {
			t.Fatalf("validated ranges do not assemble: len=%d, err=%v", len(body), err)
		}
	})
}
