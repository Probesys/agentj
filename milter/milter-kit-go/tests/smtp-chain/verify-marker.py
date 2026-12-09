"""Verify both listeners of one Milter through the real Amavis SMTP hop."""
import argparse
import email.parser
import email.policy
import re
from pathlib import Path
import socketserver
import threading
import uuid

import dkim

from chain import sign_original, verify_chain
from verify_v2 import connect, transport


RECIPIENTS = ("recipient@example.net", "second@example.net")
BODY = b"Original message.\r\n"


class EnvelopeSink(transport.Sink):
    def deliver(self, message, recipients):
        transport.delivered.put((message, recipients))


def submit(smtp, message_id, marker=True, content_type="text/plain; charset=us-ascii",
           encoding="7bit", attachment=False):
    raw = (
        b"From: sender@example.test\r\n"
        b"To: recipient@example.net, second@example.net\r\n"
        b"Subject: Single-process Milter\r\n"
        b"MIME-Version: 1.0\r\n"
        + f"Message-ID: <{message_id}@example.test>\r\n".encode()
        + f"Content-Type: {content_type}\r\n".encode()
        + f"Content-Transfer-Encoding: {encoding}\r\n".encode()
    )
    if marker:
        raw += b"X-AgentJ-Demo: append-marker\r\n"
    if attachment:
        raw += b"Content-Disposition: attachment; filename=fixture.txt\r\n"
    assert smtp.mail("sender@example.test")[0] == 250
    for recipient in RECIPIENTS:
        assert smtp.rcpt(recipient)[0] == 250
    code, response = smtp.data(sign_original(raw + b"\r\n" + BODY))
    assert code == 250, (code, response)
    queue_id = re.search(rb"\bqueued as ([A-Za-z0-9]+)$", response)
    assert queue_id, response
    return queue_id[1].decode()


def verify_delivery(message_id, rewritten):
    actual, recipients = transport.delivered.get(timeout=20)
    assert sorted(recipients) == sorted(address.encode() for address in RECIPIENTS), recipients
    headers = email.parser.BytesParser(policy=email.policy.default).parsebytes(actual, headersonly=True)
    assert str(headers["Message-ID"]) == f"<{message_id}@example.test>", headers["Message-ID"]
    expected = BODY + (b"\r\nagentj-ok\r\n" if rewritten else b"")
    assert actual.split(b"\r\n\r\n", 1)[1] == expected, actual
    verify_chain(actual, rewritten=rewritten, arc=False, final_signed=rewritten)
    if rewritten:
        tampered = actual.replace(b"\r\nagentj-ok\r\n", b"\r\nagentj-no\r\n")
        assert not dkim.verify(tampered, dnsfunc=transport.dns_record)


def main():
    parser = argparse.ArgumentParser()
    action = parser.add_mutually_exclusive_group()
    action.add_argument("--submit-deferred")
    action.add_argument("--await-deferred")
    args = parser.parse_args()
    if args.submit_deferred:
        with connect() as smtp:
            print(submit(smtp, args.submit_deferred))
        return

    transport.PUBLIC_KEY = Path("/keys/public.txt").read_bytes()
    with socketserver.ThreadingTCPServer(("0.0.0.0", 1025), EnvelopeSink) as sink:
        sink.daemon_threads = True
        thread = threading.Thread(target=sink.serve_forever, daemon=True)
        thread.start()
        try:
            if args.await_deferred:
                print("READY", flush=True)
                verify_delivery(args.await_deferred, rewritten=True)
            else:
                variants = {
                    "marked": {},
                    "unmarked": {"marker": False},
                    "html": {"content_type": "text/html; charset=us-ascii"},
                    "8bit": {"encoding": "8bit"},
                    "attachment": {"attachment": True},
                }
                with connect() as smtp:
                    for variant, options in variants.items():
                        message_id = f"{variant}-{uuid.uuid4().hex}"
                        submit(smtp, message_id, **options)
                        verify_delivery(message_id, rewritten=variant == "marked")
        finally:
            sink.shutdown()
    print("PASS: one Milter, two listeners, real Amavis, PHP marker and DKIM only on policy change"
          if not args.await_deferred else "PASS: the message queued during the PHP outage was delivered after restart")


if __name__ == "__main__":
    main()
