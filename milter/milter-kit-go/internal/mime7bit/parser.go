package mime7bit

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"mime"
	"strings"

	"github.com/Probesys/agentj/milter/milter-kit-go/internal/message"
)

const maxDepth = 32

type parser struct {
	input          *bodyLines
	output         *rewrite
	boundaries     []string
	rootChanges    []message.Mutation
	maxHeaderBytes int
}

// A multipart delimiter belongs to the container, including the newline
// immediately before it. Stop at any enclosing delimiter so a truncated
// child cannot absorb the rest of its parent's parts.
func (p *parser) content() (compatible bool, boundary int, closing bool, err error) {
	compatible = true
	for {
		line, err := p.input.peek()
		if err != nil {
			return false, 0, false, err
		}
		if len(line) == 0 {
			return compatible, 0, false, nil
		}
		boundary, closing, err := p.delimiter(line)
		if err != nil || boundary != 0 {
			return compatible, boundary, closing, err
		}
		compatible = compatible && p.input.safeLine()
		p.input.take()
	}
}

func (p *parser) delimiter(line []byte) (int, bool, error) {
	if !p.input.continued && bytes.HasPrefix(line, []byte("--")) {
		for i, prefix := range p.boundaries {
			if !bytes.HasPrefix(line, []byte(prefix)) {
				continue
			}
			rest := line[len(prefix):]
			closing := bytes.HasPrefix(rest, []byte("--"))
			if closing {
				rest = rest[2:]
			}
			if !p.input.safeLine() || len(bytes.TrimRight(rest, " \t\r\n")) != 0 {
				return 0, false, errors.New("ambiguous MIME boundary line")
			}
			return i + 1, closing, nil
		}
	}
	return 0, false, nil
}

func (p *parser) entity(headers mimeHeaders, defaultType string, depth int, protected bool) error {
	if depth > maxDepth {
		return errors.New("MIME nesting limit exceeded")
	}
	mediaType, params := defaultType, map[string]string(nil)
	if headers.contentType.present {
		value, err := withoutComments(headers.contentType.value)
		if err != nil {
			return err
		}
		mediaType, params, err = mime.ParseMediaType(value)
		if err != nil || !strings.Contains(mediaType, "/") {
			return errors.New("invalid MIME Content-Type")
		}
	}
	value, err := withoutComments(headers.encoding.value)
	if err != nil {
		return err
	}
	encoding := strings.ToLower(strings.TrimSpace(value))
	if strings.IndexFunc(encoding, func(c rune) bool {
		return c <= ' ' || c >= 127 || strings.ContainsRune("()<>@,;:\\\"/[]?=", c)
	}) != -1 {
		return errors.New("invalid MIME Content-Transfer-Encoding")
	}
	identity := encoding == "" || encoding == "7bit" || encoding == "8bit" || encoding == "binary"
	declared8bit := encoding == "8bit" || encoding == "binary"
	embedded := mediaType == "message/rfc822" || mediaType == "message/global" && identity && !declared8bit

	switch {
	case strings.HasPrefix(mediaType, "multipart/") || embedded:
		if !identity {
			return errors.New("invalid transfer encoding for a MIME container")
		}
		if declared8bit {
			if err := p.setEncoding(headers, "7bit", depth, protected); err != nil {
				return err
			}
		}
		if embedded {
			nested, err := p.readHeaders(true)
			if err != nil {
				return err
			}
			return p.entity(nested, "text/plain", depth+1, protected)
		}
		childDefault := "text/plain"
		if mediaType == "multipart/digest" {
			childDefault = "message/rfc822"
		}
		return p.multipart(params["boundary"], childDefault, depth, protected || mediaType == "multipart/signed")
	default:
		start := p.input.offset
		compatible, boundary, _, err := p.content()
		if err != nil {
			return err
		}
		if compatible && !(mediaType == "message/global" && declared8bit) {
			if declared8bit {
				return p.setEncoding(headers, "7bit", depth, protected)
			}
			return nil
		}
		if !identity || strings.HasPrefix(mediaType, "message/") && mediaType != "message/global" {
			return errors.New("MIME part cannot be converted losslessly to 7-bit")
		}
		if err := p.setEncoding(headers, "base64", depth, protected); err != nil {
			return err
		}
		end := p.input.offset
		if boundary != 0 {
			end -= min(end-start, p.input.lastEOL)
		}
		return p.output.encode(start, end, boundary == 0)
	}
}

// MIME fields use RFC 5322 comments outside of quoted parameter values.
func withoutComments(value string) (string, error) {
	if !strings.Contains(value, "(") {
		return value, nil
	}
	var out strings.Builder
	var quoted bool
	var depth int
	for i := 0; i < len(value); i++ {
		c := value[i]
		switch {
		case c == '\\' && (quoted || depth > 0) && i+1 < len(value):
			if quoted {
				out.WriteString(value[i : i+2])
			}
			i++
		case c == '(' && !quoted:
			if depth == 0 {
				out.WriteByte(' ')
			}
			depth++
		case c == ')' && depth > 0:
			depth--
		case depth == 0:
			if c == '"' {
				quoted = !quoted
			}
			out.WriteByte(c)
		}
	}
	if depth != 0 {
		return "", errors.New("unterminated MIME field comment")
	}
	return out.String(), nil
}

func (p *parser) multipart(boundary, defaultType string, depth int, protected bool) error {
	if !validBoundary(boundary) {
		return errors.New("invalid multipart MIME boundary")
	}
	prefix := "--" + boundary
	for _, enclosing := range p.boundaries {
		if strings.HasPrefix(prefix, enclosing) {
			return errors.New("overlapping multipart MIME boundaries")
		}
	}
	p.boundaries = append(p.boundaries, prefix)
	for {
		compatible, found, closing, err := p.content()
		if err != nil {
			return err
		}
		if !compatible || found != len(p.boundaries) {
			return errors.New("invalid or non-7-bit multipart framing")
		}
		p.input.take()
		if closing {
			break
		}
		headers, err := p.readHeaders(false)
		if err != nil {
			return err
		}
		if err := p.entity(headers, defaultType, depth+1, protected); err != nil {
			return err
		}
	}
	p.boundaries = p.boundaries[:len(p.boundaries)-1]
	compatible, _, _, err := p.content()
	if err == nil && !compatible {
		return errors.New("non-7-bit multipart epilogue")
	}
	return err
}

// RFC 2046 allows interior spaces, but limits the boundary to 70 characters.
func validBoundary(value string) bool {
	return len(value) > 0 && len(value) <= 70 && value[len(value)-1] != ' ' &&
		strings.IndexFunc(value, func(c rune) bool {
			return !(c >= '0' && c <= '9' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' ||
				strings.ContainsRune("'()+_,-./:=? ", c))
		}) == -1
}

type field struct {
	present    bool
	value      string
	start, end int64
}

type mimeHeaders struct {
	contentType, encoding field
	version               bool
	inMessage             bool
	end                   int64 // start of the blank line ending nested headers
}

func (h *mimeHeaders) selectField(name string, value field) bool {
	var dest *field
	switch name {
	case "content-type":
		dest = &h.contentType
	case "content-transfer-encoding":
		dest = &h.encoding
	case "mime-version":
		h.version = true
		return true
	default:
		return true
	}
	if dest.present {
		return false
	}
	value.present = true
	*dest = value
	return true
}

func (p *parser) readHeaders(inMessage bool) (mimeHeaders, error) {
	headers := mimeHeaders{inMessage: inMessage}
	start := p.input.offset
	var name string
	var raw strings.Builder
	var fieldStart int64
	for {
		line, err := p.input.peek()
		if err != nil {
			return mimeHeaders{}, err
		}
		if len(line) == 0 || !p.input.safeLine() || p.input.offset-start+int64(len(line)) > int64(p.maxHeaderBytes) {
			return mimeHeaders{}, errors.New("truncated, oversized or non-7-bit MIME part headers")
		}
		boundary, _, err := p.delimiter(line)
		if err != nil || boundary != 0 {
			return mimeHeaders{}, errors.New("unexpected MIME boundary in part headers")
		}
		value := lineText(line)
		if len(value) != 0 && (value[0] == ' ' || value[0] == '\t') {
			if name == "" {
				return mimeHeaders{}, errors.New("unexpected MIME header continuation")
			}
			if name == "content-type" || name == "content-transfer-encoding" {
				raw.Write(value)
			}
		} else {
			if !headers.selectField(name, field{value: raw.String(), start: fieldStart, end: p.input.offset}) {
				return mimeHeaders{}, errors.New("duplicate MIME part field")
			}
			if len(value) == 0 {
				headers.end = p.input.offset
				p.input.take()
				return headers, nil
			}
			fieldName, fieldValue, found := bytes.Cut(value, []byte(":"))
			if !found || !validFieldName(fieldName) {
				return mimeHeaders{}, errors.New("invalid MIME part header")
			}
			name = strings.ToLower(string(fieldName))
			fieldStart = p.input.offset
			raw.Reset()
			if name == "content-type" || name == "content-transfer-encoding" {
				raw.Write(fieldValue)
			}
		}
		p.input.take()
	}
}

func validFieldName(name []byte) bool {
	return len(name) > 0 && bytes.IndexFunc(name, func(c rune) bool { return c < 33 || c > 126 }) == -1
}

const transferEncoding = "Content-Transfer-Encoding"

func (p *parser) setEncoding(headers mimeHeaders, encoding string, depth int, protected bool) error {
	if protected {
		return errors.New("7-bit conversion would modify a multipart/signed body")
	}
	needVersion := encoding == "base64" && !headers.version
	if depth == 0 {
		value := []byte(" " + encoding)
		change := message.Mutation{Type: "add-header", Header: message.Header{Name: transferEncoding, Value: value}}
		if headers.encoding.present {
			change = message.Mutation{Type: "change-header", Name: transferEncoding, Index: 1, Value: &value}
		}
		p.rootChanges = append(p.rootChanges, change)
		if needVersion {
			p.rootChanges = append(p.rootChanges, message.Mutation{Type: "add-header", Header: message.Header{
				Name: "MIME-Version", Value: []byte(" 1.0"),
			}})
		}
		return nil
	}
	start, end := headers.end, headers.end
	if headers.encoding.present {
		start, end = headers.encoding.start, headers.encoding.end
	}
	value := fmt.Sprintf("%s: %s\r\n", transferEncoding, encoding)
	if err := p.output.header(start, end, value); err != nil {
		return err
	}
	if headers.inMessage && needVersion {
		return p.output.header(headers.end, headers.end, "MIME-Version: 1.0\r\n")
	}
	return nil
}

// bodyLines holds one line or fragment at a time, even for an overlong
// unencoded line. offset advances only when the caller consumes a fragment.
type bodyLines struct {
	reader     *bufio.Reader
	line       []byte
	offset     int64
	lastEOL    int64
	ready      bool
	eof        bool
	fragment   bool
	continued  bool
	previousCR bool
}

func newBodyLines(ctx context.Context, body io.Reader) *bodyLines {
	return &bodyLines{reader: bufio.NewReaderSize(contextReader{ctx, body}, bufferSize)}
}

func (r *bodyLines) peek() ([]byte, error) {
	if !r.ready && !r.eof {
		line, err := r.reader.ReadSlice('\n')
		if err != nil && err != io.EOF && err != bufio.ErrBufferFull {
			return nil, err
		}
		r.line, r.ready, r.eof, r.fragment = line, true, err == io.EOF, err == bufio.ErrBufferFull
	}
	return r.line, nil
}

func (r *bodyLines) take() {
	line := r.line
	r.offset += int64(len(line))
	r.lastEOL = 0
	if line[len(line)-1] == '\n' {
		r.lastEOL = 1
		if bytes.HasSuffix(line, []byte("\r\n")) || len(line) == 1 && r.previousCR {
			r.lastEOL = 2
		}
	}
	r.previousCR = line[len(line)-1] == '\r'
	r.continued = r.fragment
	r.line, r.ready = nil, false
}

func (r *bodyLines) safeLine() bool {
	line := lineText(r.line)
	if r.continued || r.fragment || len(line) > 998 {
		return false
	}
	for _, b := range line {
		if b >= 128 || b == 0 || b == '\r' {
			return false
		}
	}
	return true
}

func lineText(line []byte) []byte {
	if bytes.HasSuffix(line, []byte("\n")) {
		return bytes.TrimSuffix(line[:len(line)-1], []byte("\r"))
	}
	return line
}
