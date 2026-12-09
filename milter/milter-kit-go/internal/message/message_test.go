package message

import (
	"encoding/json"
	"testing"
)

func TestSerializedHeaderSizeAndIndependentLimit(t *testing.T) {
	for _, value := range []string{" plain", " first\n second", " first\r\n second", " first\n second\n third"} {
		header := Header{Name: "X-Test", Value: []byte(value)}
		if got, want := HeaderSize(header), len(HeaderLine(header)); got != want {
			t.Fatalf("header size %d != wire size %d for %q", got, want, value)
		}
		snapshot := Snapshot{Headers: []Header{header}, Body: []byte("body")}
		limit := Limits{MessageBytes: 1024, HeaderBytes: HeaderSize(header), Headers: 10}
		if snapshot.Size() != HeaderSize(header)+6 {
			t.Fatal("snapshot lost header normalization")
		}
		if err := snapshot.Apply(Mutation{Type: "add-header", Header: Header{Name: "X", Value: []byte(" y")}}, limit); err == nil {
			t.Fatal("header-only limit bypassed")
		}
		replacement := []byte(value + "x")
		if err := snapshot.Apply(Mutation{Type: "change-header", Name: "X-Test", Index: 1, Value: &replacement}, limit); err == nil {
			t.Fatal("header growth bypassed limit")
		}
		if len(snapshot.Actions) != 0 || string(snapshot.Headers[0].Value) != value {
			t.Fatal("rejected proposal changed snapshot")
		}
		if err := snapshot.Apply(Mutation{Type: "change-header", Name: "X-Test", Index: 1}, limit); err != nil {
			t.Fatal(err)
		}
		if err := snapshot.Apply(Mutation{Type: "add-header", Header: header}, limit); err != nil {
			t.Fatal("exact header limit rejected:", err)
		}
	}
}

func TestMutationValidationAndOrder(t *testing.T) {
	var mutations []Mutation
	data := `[
		{"type":"insert-header","index":1,"header":{"name":"X-New","value":"IG5ldw=="}},
		{"type":"change-header","name":"Subject","index":2,"value":null},
		{"type":"change-header","name":"Subject","index":1,"value":"IG5ldw=="},
		{"type":"delete-recipient","recipient":"one@example.org"},
		{"type":"change-sender","sender":""}]
	`
	if err := json.Unmarshal([]byte(data), &mutations); err != nil {
		t.Fatal(err)
	}
	snapshot := Snapshot{
		Sender: "sender@example.org", Recipients: []string{"one@example.org"},
		Headers: []Header{{Name: "Subject", Value: []byte(" old")}, {Name: "Subject", Value: []byte(" second")}},
		Body:    []byte("old"),
	}
	limits := Limits{MessageBytes: 1024, Headers: 5, Recipients: 2}
	for _, mutation := range mutations {
		if err := snapshot.Apply(mutation, limits); err != nil {
			t.Fatal(err)
		}
	}
	if snapshot.Sender != "" || len(snapshot.Recipients) != 0 || len(snapshot.Headers) != 2 || snapshot.Headers[0].Name != "Subject" || snapshot.Headers[1].Name != "X-New" || string(snapshot.Headers[0].Value) != " new" || string(snapshot.Body) != "old" || len(snapshot.Actions) != len(mutations) {
		t.Fatalf("unexpected result: %+v", snapshot)
	}
}

func TestPolicyCannotInjectHeadersOrSilentlyDelete(t *testing.T) {
	s := Snapshot{Headers: []Header{{Name: "Subject", Value: []byte(" old")}}, Body: []byte{}, Recipients: []string{}}
	limits := Limits{MessageBytes: 1024, Headers: 5, Recipients: 5}
	for _, tc := range []string{
		`{"type":"add-header","header":{"name":"X-Foo","value":"IG9rDQpCY2M6IGJhZA=="}}`,
		`{"type":"change-header","name":"Subject","index":1,"value":""}`,
		`{"type":"change-header","name":"Subject","index":3,"value":"IG9r"}`,
		`{"type":"add-recipient","recipient":"alice@example.org\r\nBcc: victim@example.org"}`,
	} {
		var mutation Mutation
		if err := json.Unmarshal([]byte(tc), &mutation); err != nil {
			t.Fatal(err)
		}
		if err := s.Apply(mutation, limits); err == nil {
			t.Fatalf("accepted unsafe mutation: %s", tc)
		}
	}
	if len(s.Actions) != 0 || len(s.Headers) != 1 {
		t.Fatalf("invalid edits changed the snapshot: %+v", s)
	}
	for _, bad := range []string{
		`{"type":"replace-body","body":"AAECAw=="}`,
		`{"type":"add-header","header":{"name":"X-Foo","value":""},"unexpected":true}`,
		`{"type":"add-header","header":{"name":"X-Foo","value":"","unexpected":true}}`,
		`{"type":"add-header","header":{"name":"X-Foo"}}`,
		`{"type":"unknown"}`,
		`{"type":"change-header","name":"Subject","index":1}`,
	} {
		var mutation Mutation
		if err := json.Unmarshal([]byte(bad), &mutation); err == nil {
			t.Fatalf("accepted malformed mutation: %s", bad)
		}
	}
}

func TestOmittedBodyStillCountsTowardMessageLimit(t *testing.T) {
	snapshot := Snapshot{Body: []byte{}, BodyBytes: 95, Headers: []Header{}, Recipients: []string{}}
	if got := snapshot.Size(); got != 97 {
		t.Fatalf("body length lost from snapshot size: %d", got)
	}
	snapshotCopy := snapshot.Copy()
	if snapshotCopy.BodyBytes != snapshot.BodyBytes || len(snapshotCopy.Body) != 0 {
		t.Fatalf("copy lost streamed body length: %+v", snapshotCopy)
	}
	limits := Limits{MessageBytes: 100, Headers: 2, Recipients: 1}
	if err := snapshot.Apply(Mutation{Type: "add-header", Header: Header{Name: "X-Test", Value: []byte(" yes")}}, limits); err == nil {
		t.Fatal("header bypassed message limit when body is not buffered")
	}
	if len(snapshot.Actions) != 0 || snapshot.Size() != 97 {
		t.Fatalf("rejected action changed snapshot: %+v", snapshot)
	}
	if err := snapshot.Apply(Mutation{Type: "replace-body", Body: []byte("x")}, limits); err != nil {
		t.Fatal(err)
	}
	if snapshot.BodyBytes != 1 || snapshot.Size() != 3 {
		t.Fatalf("replacement retained obsolete original length: %+v", snapshot)
	}
}
