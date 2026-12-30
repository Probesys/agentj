package main

import (
	"context"
	"net"
	"strings"

	milter "github.com/d--j/go-milter"
)

type authenticationMilter struct {
	milter.NoOpMilter
	ctx                context.Context
	authentication     authentication
	openDKIMAuthservID string
	ip                 net.IP
	helo               string
	message            authenticationMessage
}

type authenticationMessage struct {
	sender        string
	from          string
	fromCount     int
	hasSignature  bool
	openDKIM      string
	openDKIMCount int
}

func (m *authenticationMilter) NewConnection(milter.Modifier) error {
	m.ip = nil
	m.helo = ""
	m.message = authenticationMessage{}
	return nil
}

func (m *authenticationMilter) Connect(_ string, _ string, _ uint16, address string, _ milter.Modifier) (*milter.Response, error) {
	m.ip = net.ParseIP(address)
	return milter.RespContinue, nil
}

func (m *authenticationMilter) Helo(name string, _ milter.Modifier) (*milter.Response, error) {
	m.helo = name
	return milter.RespContinue, nil
}

func (m *authenticationMilter) MailFrom(sender, _ string, _ milter.Modifier) (*milter.Response, error) {
	m.message = authenticationMessage{sender: sender}
	return milter.RespContinue, nil
}

func (m *authenticationMilter) Abort(milter.Modifier) error {
	m.message = authenticationMessage{}
	return nil
}

func (m *authenticationMilter) Header(name, value string, _ milter.Modifier) (*milter.Response, error) {
	switch strings.ToLower(name) {
	case "from":
		m.message.fromCount++
		if m.message.fromCount == 1 {
			m.message.from = fromDomain(value)
		} else {
			m.message.from = ""
		}
	case "dkim-signature":
		m.message.hasSignature = true
	case "authentication-results":
		id, _, ok := strings.Cut(value, ";")
		id = strings.Trim(id, " \t\r\n")
		if ok && len(id) == len(m.openDKIMAuthservID) && strings.EqualFold(id, m.openDKIMAuthservID) {
			m.message.openDKIMCount++
			if m.message.openDKIMCount == 1 {
				m.message.openDKIM = value
			} else {
				m.message.openDKIM = ""
			}
		}
	}
	return milter.RespContinue, nil
}

func (m *authenticationMilter) EndOfMessage(modifier milter.Modifier) (*milter.Response, error) {
	ctx, cancel := context.WithTimeout(m.ctx, authenticationTimeout)
	defer cancel()
	msg := m.message
	m.message = authenticationMessage{}
	signatures := openDKIMResults(msg.openDKIM, msg.hasSignature)
	value := m.authentication.results(ctx, m.ip, m.helo, msg.sender, msg.from, signatures)
	if err := modifier.InsertHeader(0, "Authentication-Results", value); err != nil {
		return nil, err
	}
	return milter.RespAccept, nil
}
