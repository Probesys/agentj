// Package message owns the policy snapshot and validates edits before Milter replay.
package message

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/mail"
	"slices"
	"strings"
)

type Context struct {
	Hostname string                       `json:"hostname"`
	IP       *string                      `json:"ip"`
	Port     uint16                       `json:"port"`
	Helo     string                       `json:"helo"`
	Macros   map[string]map[string]string `json:"macros"`
}

type Header struct {
	Name  string `json:"name"`
	Value []byte `json:"value"` // encoding/json writes []byte as padded base64.
}

func (h *Header) UnmarshalJSON(data []byte) error {
	var parsed struct {
		Name  *string `json:"name"`
		Value *string `json:"value"`
	}
	if err := strict(data, &parsed); err != nil {
		return err
	}
	if parsed.Name == nil || parsed.Value == nil {
		return errors.New("missing header name or base64 value")
	}
	value, err := base64.StdEncoding.DecodeString(*parsed.Value)
	if err != nil {
		return err
	}
	*h = Header{Name: *parsed.Name, Value: value}
	return nil
}

type Snapshot struct {
	Sender            string
	Recipients        []string
	Headers           []Header
	Body              []byte
	LeadingSpace      bool
	BodyBytes         int // effective length, including when Body is not retained
	Content           BodyContent
	RelaxedBodySHA256 string // optional digest of the current body
	Resources         *Resources
	Actions           []Action
	Verifier          DKIMVerifier
	Authentication    *AuthenticationEvidence
	PolicyChanged     bool // only RFC message edits from the external policy
}

// AuthenticationEvidence originates in local authentication or explicit peer-
// authorized upstream import, never an arbitrary header or PHP proposal.
type AuthenticationEvidence struct {
	Results string
	ARC     ARCResult
}

type ARCResult struct {
	Status   string
	Instance int
	Headers  []Header // original ARC fields: policy must not alter validated history
}

type ARCVerifier interface {
	VerifyARC(context.Context) (ARCResult, error)
}

// DKIMVerifier holds a completed streaming body hash and verifies signatures
// after EOM. DNS work runs under the authentication stage's deadline.
type DKIMVerifier interface {
	Verify(context.Context) []DKIMResult
}

type DKIMResult struct {
	Domain   string
	Selector string
	Status   string
}

// HeaderLine reconstructs the exact RFC header line from a HDR_LEADSPC
// callback, restoring CRLF only where the MTA folded with bare LF.
func HeaderLine(h Header) []byte {
	line := make([]byte, 0, len(h.Name)+len(h.Value)+3)
	line = append(line, h.Name...)
	line = append(line, ':')
	for i, c := range h.Value {
		if c == '\n' && (i == 0 || h.Value[i-1] != '\r') {
			line = append(line, '\r')
		}
		line = append(line, c)
	}
	return append(line, '\r', '\n')
}

func HeaderSize(h Header) int {
	size := len(h.Name) + len(h.Value) + 3
	for i, c := range h.Value {
		if c == '\n' && (i == 0 || h.Value[i-1] != '\r') {
			size++
		}
	}
	return size
}

// FromDomain requires one From field containing exactly one RFC 5322 mailbox.
func FromDomain(headers []Header) (string, error) {
	var raw []byte
	for _, h := range headers {
		if strings.EqualFold(h.Name, "From") {
			if raw != nil {
				return "", errors.New("multiple From headers")
			}
			raw = h.Value
		}
	}
	if raw == nil {
		return "", errors.New("missing From header")
	}
	addresses, err := mail.ParseAddressList(string(raw))
	if err != nil || len(addresses) != 1 {
		return "", errors.New("From must contain exactly one mailbox")
	}
	at := strings.LastIndexByte(addresses[0].Address, '@')
	if at < 0 || at+1 == len(addresses[0].Address) {
		return "", errors.New("invalid From domain")
	}
	return strings.ToLower(addresses[0].Address[at+1:]), nil
}

type Limits struct {
	MessageBytes int
	HeaderBytes  int // zero leaves the message limit as the header-byte ceiling
	Headers      int
	Recipients   int
}

// Mutation represents a policy proposal or an internal edit. Index is one-based
// for change-header and zero-based over the complete list for insert-header.
type Mutation struct {
	Type              string
	Header            Header
	Name              string
	Index             int
	Value             *[]byte // nil means explicit deletion for change-header
	Body              []byte
	Content           BodyContent // internal-only replacement; never accepted from JSON
	RelaxedBodySHA256 string      `json:"-"` // optional digest of this replacement, supplied only by Go
	Sender            string
	Recipient         string
	Reason            string
}

// Action is a mutation already accepted by Snapshot.Apply. Its wire encoding
// remains the adapter's responsibility; duplicating the mutation model here
// would let the two representations drift apart.
type Action = Mutation

func strict(data []byte, target any) error {
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(target); err != nil {
		return err
	}
	var extra any
	if err := dec.Decode(&extra); err != io.EOF {
		return errors.New("trailing JSON content")
	}
	return nil
}

func (m *Mutation) UnmarshalJSON(data []byte) error {
	var tag struct {
		Type string `json:"type"`
	}
	if err := json.Unmarshal(data, &tag); err != nil {
		return err
	}
	var next Mutation
	next.Type = tag.Type
	switch tag.Type {
	case "add-header", "insert-header":
		var value struct {
			Type   string  `json:"type"`
			Header *Header `json:"header"`
			Index  *int    `json:"index,omitempty"`
		}
		if err := strict(data, &value); err != nil {
			return err
		}
		if value.Header == nil || (tag.Type == "insert-header" && value.Index == nil) {
			return errors.New("missing header or index")
		}
		next.Header = *value.Header
		if value.Index != nil {
			next.Index = *value.Index
		}
	case "change-header":
		var value struct {
			Type  string          `json:"type"`
			Name  string          `json:"name"`
			Index *int            `json:"index"`
			Value json.RawMessage `json:"value"`
		}
		if err := strict(data, &value); err != nil {
			return err
		}
		if value.Index == nil || len(value.Value) == 0 {
			return errors.New("missing index or value")
		}
		next.Name, next.Index = value.Name, *value.Index
		if !bytes.Equal(value.Value, []byte("null")) {
			var encoded string
			if err := json.Unmarshal(value.Value, &encoded); err != nil {
				return err
			}
			decoded, err := base64.StdEncoding.DecodeString(encoded)
			if err != nil {
				return err
			}
			next.Value = &decoded
		}
	case "change-sender":
		var value struct {
			Type   string  `json:"type"`
			Sender *string `json:"sender"`
		}
		if err := strict(data, &value); err != nil {
			return err
		}
		if value.Sender == nil {
			return errors.New("missing sender")
		}
		next.Sender = *value.Sender
	case "add-recipient", "delete-recipient":
		var value struct {
			Type      string `json:"type"`
			Recipient string `json:"recipient"`
		}
		if err := strict(data, &value); err != nil {
			return err
		}
		next.Recipient = value.Recipient
	case "quarantine":
		var value struct {
			Type   string `json:"type"`
			Reason string `json:"reason"`
		}
		if err := strict(data, &value); err != nil {
			return err
		}
		next.Reason = value.Reason
	default:
		return fmt.Errorf("unknown policy mutation %q", tag.Type)
	}
	*m = next
	return nil
}

// Copy prevents stages from altering a snapshot except via validated mutations.
func (s Snapshot) Copy() Snapshot {
	s.Recipients = append([]string{}, s.Recipients...)
	s.Headers = append([]Header{}, s.Headers...)
	for i := range s.Headers {
		s.Headers[i].Value = bytes.Clone(s.Headers[i].Value)
	}
	s.Body = bytes.Clone(s.Body)
	if s.Authentication != nil {
		evidence := *s.Authentication
		evidence.ARC.Headers = append([]Header(nil), evidence.ARC.Headers...)
		for i := range evidence.ARC.Headers {
			evidence.ARC.Headers[i].Value = bytes.Clone(evidence.ARC.Headers[i].Value)
		}
		s.Authentication = &evidence
	}
	s.Actions = nil
	return s
}

func (s *Snapshot) Size() int {
	size := s.bodySize() + 2
	for _, h := range s.Headers {
		size += HeaderSize(h)
	}
	return size
}

func (s *Snapshot) bodySize() int {
	if s.Content != nil {
		return s.Content.Size()
	}
	return max(len(s.Body), s.BodyBytes)
}

// Apply is atomic per operation; Engine withholds all actions until every stage succeeds.
func (s *Snapshot) Apply(m Mutation, limits Limits) error {
	if err := s.apply(m, limits); err != nil {
		return err
	}
	if m.Type == "replace-body" {
		// Milter concatenates all replacement chunks. Replay only the final body.
		s.Actions = slices.DeleteFunc(s.Actions, func(action Action) bool { return action.Type == "replace-body" })
	}
	s.Actions = append(s.Actions, m)
	return nil
}

func (s *Snapshot) apply(m Mutation, limits Limits) error {
	switch m.Type {
	case "add-header", "insert-header":
		if err := ValidHeader(m.Header); err != nil {
			return err
		}
		if m.Type == "insert-header" && (m.Index < 0 || m.Index > len(s.Headers)) {
			return errors.New("header insertion index out of range")
		}
		if len(s.Headers) >= limits.Headers || s.Size()+HeaderSize(m.Header) > limits.MessageBytes ||
			limits.HeaderBytes > 0 && s.Size()-s.bodySize()-2+HeaderSize(m.Header) > limits.HeaderBytes {
			return errors.New("header limit exceeded")
		}
		if m.Type == "add-header" {
			s.Headers = append(s.Headers, m.Header)
		} else {
			s.Headers = append(s.Headers, Header{})
			copy(s.Headers[m.Index+1:], s.Headers[m.Index:])
			s.Headers[m.Index] = m.Header
		}
	case "change-header":
		if err := validName(m.Name); err != nil {
			return err
		}
		if m.Index < 1 {
			return errors.New("header occurrence must be positive")
		}
		position, count := -1, 0
		for i, h := range s.Headers {
			if strings.EqualFold(h.Name, m.Name) {
				count++
				if count == m.Index {
					position = i
					break
				}
			}
		}
		if position < 0 {
			return errors.New("header occurrence does not exist")
		}
		if m.Value == nil {
			s.Headers = append(s.Headers[:position], s.Headers[position+1:]...)
		} else {
			if len(*m.Value) == 0 {
				return errors.New("empty header replacement means deletion in Milter; use null")
			}
			if err := validValue(*m.Value); err != nil {
				return err
			}
			if s.Size()-HeaderSize(s.Headers[position])+HeaderSize(Header{Name: m.Name, Value: *m.Value}) > limits.MessageBytes {
				return errors.New("message limit exceeded")
			}
			if limits.HeaderBytes > 0 && s.Size()-s.bodySize()-2-HeaderSize(s.Headers[position])+HeaderSize(Header{Name: m.Name, Value: *m.Value}) > limits.HeaderBytes {
				return errors.New("header byte limit exceeded")
			}
			s.Headers[position].Value = *m.Value
		}
	case "replace-body":
		size := len(m.Body)
		if m.Content != nil {
			size = m.Content.Size()
		}
		if size < 0 || size > limits.MessageBytes || s.Size()-s.bodySize()+size > limits.MessageBytes {
			return errors.New("message limit exceeded")
		}
		s.Body = m.Body
		s.Content = m.Content
		s.BodyBytes = size
		s.RelaxedBodySHA256 = m.RelaxedBodySHA256
	case "change-sender":
		if err := validAddress(m.Sender, true); err != nil {
			return err
		}
		s.Sender = m.Sender
	case "add-recipient":
		if err := validAddress(m.Recipient, false); err != nil {
			return err
		}
		if len(s.Recipients) >= limits.Recipients {
			return errors.New("recipient limit exceeded")
		}
		s.Recipients = append(s.Recipients, m.Recipient)
	case "delete-recipient":
		if err := validAddress(m.Recipient, false); err != nil {
			return err
		}
		kept := s.Recipients[:0]
		for _, recipient := range s.Recipients {
			if recipient != m.Recipient {
				kept = append(kept, recipient)
			}
		}
		s.Recipients = kept
	case "quarantine":
		if m.Reason == "" || len(m.Reason) > 4096 || strings.IndexFunc(m.Reason, func(r rune) bool { return r < 32 || r == 127 }) >= 0 {
			return errors.New("invalid quarantine reason")
		}
	default:
		return fmt.Errorf("unsupported mutation %q", m.Type)
	}
	return nil
}

func ValidHeader(h Header) error {
	if err := validName(h.Name); err != nil {
		return err
	}
	return validValue(h.Value)
}

func validName(name string) error {
	if name == "" {
		return errors.New("empty header name")
	}
	for i := 0; i < len(name); i++ {
		if name[i] < 33 || name[i] > 126 || name[i] == ':' {
			return errors.New("invalid header name")
		}
	}
	return nil
}

func validValue(value []byte) error {
	for i, b := range value {
		if b == 0 || b == 127 || (b < 32 && b != '\t' && b != '\r' && b != '\n') {
			return errors.New("control character in header")
		}
		if b == '\r' && (i+1 == len(value) || value[i+1] != '\n') {
			return errors.New("bare CR in header")
		}
		if b == '\n' && (i+1 == len(value) || value[i+1] != ' ' && value[i+1] != '\t') {
			return errors.New("header injection or bare LF")
		}
	}
	return nil
}

func validAddress(address string, nullSender bool) error {
	if (address == "" && !nullSender) || len(address) > 320 || strings.ContainsAny(address, "<>\r\n\x00\t") {
		return errors.New("invalid envelope address")
	}
	quoted, escaped := false, false
	for _, b := range address {
		if escaped {
			escaped = false
			continue
		}
		if b == '\\' && quoted {
			escaped = true
		} else if b == '"' {
			quoted = !quoted
		} else if b == ' ' && !quoted {
			return errors.New("unquoted space in envelope address")
		} else if b < 32 || b == 127 {
			return errors.New("control character in envelope address")
		}
	}
	if quoted || escaped {
		return errors.New("unterminated quoted envelope address")
	}
	return nil
}
