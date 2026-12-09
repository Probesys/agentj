"""Controlled SMTP sink and independent verifier for queued recovery fixtures."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import email.parser
import email.policy
import json
from pathlib import Path
import smtplib
import socketserver
import sys
import threading
import urllib.request

import dkim
from chain import sign_original, verify_chain
from verify_v2 import connect, source

guard = threading.Lock()
state = dict(mode='defer', received=[], failures=[], attempts=0)
originals = {}


class Sink(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(30)
        self.wfile.write(b'220 recovery ESMTP\r\n')
        while line := self.rfile.readline():
            command = line.split(maxsplit=1)[0].upper()
            if command == b'EHLO':
                self.wfile.write(b'250-recovery\r\n250 8BITMIME\r\n')
            elif command == b'DATA':
                self.wfile.write(b'354 data\r\n')
                raw = bytearray()
                while (line := self.rfile.readline()) != b'.\r\n':
                    if not line:
                        return
                    raw.extend(line[1:] if line.startswith(b'..') else line)
                with guard:
                    state['attempts'] += 1
                    if state['mode'] == 'defer':
                        self.wfile.write(b'451 deliberate downstream outage\r\n')
                        continue
                try:
                    actual = bytes(raw)
                    mail = email.parser.BytesParser(policy=email.policy.default).parsebytes(actual)
                    identity = str(mail['X-Recovery-ID'])
                    before = email.parser.BytesParser(policy=email.policy.default).parsebytes(originals[identity])
                    old, new = list(before.iter_parts()), list(mail.iter_parts())
                    assert len(old) == len(new) == 5
                    for a, b in zip(old[:4], new[:4]):
                        assert b.get_payload(decode=True) == a.get_payload(decode=True).replace(
                            b'https://original.example.test/path', b'https://redirect.example.test/link')
                    assert new[-1].get_payload() == old[-1].get_payload()
                    assert len(mail.get_all('X-Reference', [])) == 1
                    verify_chain(actual, rewritten=True)
                    with guard:
                        assert identity not in state['received'], 'duplicate recovery delivery'
                        state['received'].append(identity)
                except Exception as error:
                    with guard:
                        state['failures'].append(repr(error))
                self.wfile.write(b'250 delivered\r\n')
            elif command == b'QUIT':
                self.wfile.write(b'221 bye\r\n')
                return
            else:
                self.wfile.write(b'250 ok\r\n')


class Control(BaseHTTPRequestHandler):
    def do_GET(self):
        with guard:
            value = dict(state)
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps(value).encode())

    def do_POST(self):
        value = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        if 'mode' in value:
            with guard:
                state['mode'] = value['mode']
        if 'id' in value:
            identity = value['id']
            raw = sign_original(b'X-Recovery-ID: '+identity.encode()+b'\r\n'+source(1)[0])
            with guard:
                assert identity not in originals
                originals[identity] = raw
            with connect() as smtp:
                assert not smtp.sendmail('sender@example.test', ['recipient@example.net'], raw)
        self.do_GET()

    def log_message(self, *_):
        pass


if len(sys.argv) > 1:
    if sys.argv[1] == 'state':
        print(urllib.request.urlopen('http://127.0.0.1:8080').read().decode())
    else:
        field = 'mode' if sys.argv[1] in ('accept', 'defer') else 'id'
        req = urllib.request.Request('http://127.0.0.1:8080', json.dumps({field: sys.argv[1]}).encode(), method='POST')
        print(urllib.request.urlopen(req, timeout=30).read().decode())
else:
    sink = socketserver.ThreadingTCPServer(('0.0.0.0', 1025), Sink)
    sink.daemon_threads = True
    threading.Thread(target=sink.serve_forever, daemon=True).start()
    ThreadingHTTPServer(('127.0.0.1', 8080), Control).serve_forever()
