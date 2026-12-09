"""Closed local DNS fixture: no forwarding or Internet dependencies."""
from pathlib import Path
import socketserver
import threading

import dns.flags
import dns.message
import dns.rcode
import dns.rdatatype
import dns.rrset


def respond(raw):
    query = dns.message.from_wire(raw)
    reply = dns.message.make_response(query)
    reply.flags |= dns.flags.AA
    records = {
        "example.test.": "v=spf1 +all",
        "_dmarc.example.test.": "v=DMARC1; p=reject; adkim=s; aspf=s",
        "mail._domainkey.example.test.": Path("/keys/public.txt").read_text(),
        "arc._domainkey.example.test.": Path("/keys/public.txt").read_text(),
    }
    if len(query.question) != 1:
        reply.set_rcode(dns.rcode.FORMERR)
    else:
        question = query.question[0]
        value = records.get(str(question.name).lower())
        if value is None:
            reply.set_rcode(dns.rcode.NXDOMAIN)
        elif question.rdtype == dns.rdatatype.TXT:
            chunks = " ".join('"' + value[i:i + 200] + '"' for i in range(0, len(value), 200))
            reply.answer.append(dns.rrset.from_text(question.name, 30, "IN", "TXT", chunks))
    return reply.to_wire()


class UDP(socketserver.BaseRequestHandler):
    def handle(self):
        raw, sock = self.request
        sock.sendto(respond(raw), self.client_address)


class TCP(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(5)
        size = int.from_bytes(self.rfile.read(2), "big")
        raw = self.rfile.read(size)
        if len(raw) == size:
            reply = respond(raw)
            self.wfile.write(len(reply).to_bytes(2, "big") + reply)


with socketserver.ThreadingUDPServer(("0.0.0.0", 53), UDP) as udp, socketserver.ThreadingTCPServer(("0.0.0.0", 53), TCP) as tcp:
    udp.daemon_threads = tcp.daemon_threads = True
    threading.Thread(target=tcp.serve_forever, daemon=True).start()
    print("READY", flush=True)
    udp.serve_forever()
