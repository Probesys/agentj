"""SMTP sink and DKIM lookup shared by the delivery tests."""

import queue
import socketserver


PUBLIC_KEY = None
delivered = queue.Queue()


def dns_record(name, **_kwargs):
    return PUBLIC_KEY if name.rstrip(b".").lower() == b"mail._domainkey.example.test" else None


class Sink(socketserver.StreamRequestHandler):
    supports_8bitmime = True

    def deliver(self, message, recipients):
        delivered.put(message)

    def handle(self):
        self.request.settimeout(30)
        self.wfile.write(b"220 sink ESMTP\r\n")
        recipients = []
        while line := self.rfile.readline():
            command = line.split(maxsplit=1)[0].upper()
            if command == b"EHLO":
                self.wfile.write(b"250-sink\r\n250 8BITMIME\r\n" if self.supports_8bitmime else b"250 sink\r\n")
            elif command in (b"MAIL", b"RSET"):
                recipients.clear()
                self.wfile.write(b"250 OK\r\n")
            elif command == b"RCPT":
                recipients.append(line.split(b"<", 1)[1].split(b">", 1)[0])
                self.wfile.write(b"250 OK\r\n")
            elif command == b"DATA":
                self.wfile.write(b"354 Send message\r\n")
                data = bytearray()
                while (line := self.rfile.readline()) != b".\r\n":
                    if not line:
                        raise RuntimeError("truncated DATA")
                    data.extend(line[1:] if line.startswith(b"..") else line)
                self.deliver(bytes(data), tuple(recipients))
                self.wfile.write(b"250 Delivered\r\n")
            elif command == b"QUIT":
                self.wfile.write(b"221 Bye\r\n")
                return
            else:
                self.wfile.write(b"250 OK\r\n")
