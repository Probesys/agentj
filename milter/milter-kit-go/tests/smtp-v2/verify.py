"""Application-independent v2 delivery and TEMPFAIL verification."""
import argparse
import base64
import email.parser
import email.policy
from pathlib import Path
import smtplib
import quopri
import json
import statistics
import subprocess
import socketserver
import threading
import time

import dkim
import smtp_sink as transport


def connect(host="postfix"):
    deadline = time.monotonic() + 45
    while True:
        try:
            smtp = smtplib.SMTP(host, 25, timeout=10)
            smtp.ehlo("sender.example.test")
            return smtp
        except (OSError, smtplib.SMTPException):
            if time.monotonic() >= deadline:
                raise
            time.sleep(0.2)


def source(index):
    url = b"https://original.example.test/path"
    parts = []
    for encoding in ("7bit", "8bit", "base64", "quoted-printable"):
        html = b'<a href="' + url + b'">Link</a>'
        if encoding == "8bit":
            html = b"caf\xc3\xa9 " + html
        encoded = base64.encodebytes(html).replace(b"\n", b"\r\n").rstrip(b"\r\n") if encoding == "base64" else html
        if encoding == "quoted-printable":
            encoded = quopri.encodestring(html)
        parts.append(b"Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: " + encoding.encode() + b"\r\n\r\n" + encoded)
    attachment = bytes(range(256)) * (1 + index * 200)
    encoded_attachment = base64.encodebytes(attachment).replace(b"\n", b"\r\n").rstrip(b"\r\n")
    parts.append(b"Content-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=data.bin\r\n"
                 b"Content-Transfer-Encoding: base64\r\n\r\n" + encoded_attachment)
    body = b"--q-boundary\r\n" + b"\r\n--q-boundary\r\n".join(parts) + b"\r\n--q-boundary--\r\n"
    return (b"From: Sender <sender@example.test>\r\n"
            b"To: Recipient <recipient@example.net>\r\n"
            + f"Subject: Independent v2 {index}\r\n".encode()
            + b"MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=q-boundary\r\n"
            + b"Content-Transfer-Encoding: 8bit\r\n\r\n" + body), encoded_attachment


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--expect-tempfail", action="store_true")
    parser.add_argument("--messages", type=int, default=2)
    parser.add_argument("--chain", action="store_true")
    parser.add_argument("--arc", action="store_true")
    parser.add_argument("--no-8bitmime", action="store_true")
    parser.add_argument("--host", default="postfix")
    args = parser.parse_args()
    transport.Sink.supports_8bitmime = not args.no_8bitmime
    transport.PUBLIC_KEY = Path("/keys/public.txt").read_bytes()
    if args.expect_tempfail:
        with connect(args.host) as smtp:
            try:
                smtp.sendmail("sender@example.test", ["recipient@example.net"], source(0)[0])
            except smtplib.SMTPDataError as error:
                assert 400 <= error.smtp_code < 500, error
            else:
                raise AssertionError("Missing worker did not produce temporary SMTP failure")
        print("PASS: unavailable v2 worker produces SMTP TEMPFAIL")
        return
    with socketserver.ThreadingTCPServer(("0.0.0.0", 1025), transport.Sink) as sink:
        sink.daemon_threads = True
        thread = threading.Thread(target=sink.serve_forever, daemon=True)
        thread.start()
        with connect(args.host) as smtp:
            durations = []
            started = time.monotonic()
            for index in range(args.messages):
                raw, attachment = source(index % 2)
                if args.chain:
                    from chain import sign_original
                    raw = sign_original(raw)
                if args.arc:
                    raw = sign_arc(raw)
                accepted = time.monotonic()
                smtp.sendmail("sender@example.test", ["recipient@example.net"], raw, mail_options=["BODY=8BITMIME"])
                durations.append((time.monotonic() - accepted) * 1000)
                actual = transport.delivered.get(timeout=20)
                mail = email.parser.BytesParser(policy=email.policy.default).parsebytes(actual)
                assert str(mail["Subject"]) == f"Independent v2 {index % 2}"
                assert str(mail["X-Reference"]).strip() == "yes"
                assert mail["Content-Transfer-Encoding"] == "7bit"
                original = email.parser.BytesParser(policy=email.policy.default).parsebytes(raw)
                before_parts, after_parts = list(original.iter_parts()), list(mail.iter_parts())
                assert len(before_parts) == len(after_parts) == 5
                for before, after in zip(before_parts[:4], after_parts[:4]):
                    assert not after.defects
                    encoding = before["Content-Transfer-Encoding"]
                    assert after["Content-Transfer-Encoding"] == ("base64" if encoding == "8bit" else encoding)
                    assert after.get_payload(decode=True) == before.get_payload(decode=True).replace(
                        b"https://original.example.test/path", b"https://redirect.example.test/link")
                assert after_parts[-1].get_payload() == before_parts[-1].get_payload(), "Encoded attachment changed"
                assert dkim.verify(actual, dnsfunc=transport.dns_record), "Independent DKIM verification failed"
                tampered = actual.replace(b"https://redirect.example.test/link", b"https://tampered.example.test/link", 1)
                assert tampered != actual
                assert not dkim.verify(tampered, dnsfunc=transport.dns_record), "Tampering was not detected"
                if args.chain:
                    from chain import verify_chain
                    verify_chain(actual, rewritten=True)
                if args.arc:
                    verify_arc(actual)
            # Self-signed certificate: verify signature integrity, not public PKI trust.
            signed = Path("/keys/signed.eml").read_bytes().replace(b"\r\n", b"\n").replace(b"\n", b"\r\n")
            signed = b"From: sender@example.test\r\nTo: recipient@example.net\r\nSubject: S/MIME fixture\r\n" + signed
            verify_smime(signed)
            if args.chain:
                signed = sign_original(signed)
            if args.arc:
                signed = sign_arc(signed)
            smtp.sendmail("sender@example.test", ["recipient@example.net"], signed)
            actual = transport.delivered.get(timeout=20)
            assert actual.split(b"\r\n\r\n", 1)[1] == signed.split(b"\r\n\r\n", 1)[1], "Protected BODY changed"
            verify_smime(actual)
            assert dkim.verify(actual, dnsfunc=transport.dns_record)
            if args.chain:
                verify_chain(actual, rewritten=False)
            if args.arc:
                verify_arc(actual)
            altered = actual.replace(b"original.example.test", b"tampered.example.test", 1)
            assert altered != actual
            assert subprocess.run(["openssl", "smime", "-verify", "-noverify"], input=altered,
                                  stdout=subprocess.PIPE, stderr=subprocess.PIPE).returncode != 0
            print(json.dumps(dict(messages=args.messages, elapsed_seconds=time.monotonic() - started,
                                  smtp_accept_p50_ms=statistics.median(durations), smtp_accept_max_ms=max(durations),
                                  note="Sequential verification workload, not a production capacity measurement")))
        sink.shutdown()
    print("PASS: v2 MIME deliveries, encoded attachment preservation, DKIM and S/MIME integrity verification")


def verify_smime(raw):
    verified = subprocess.run(["openssl", "smime", "-verify", "-noverify"], input=raw,
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True)
    assert b"https://original.example.test/path" in verified.stdout
    assert b"https://redirect.example.test/link" not in verified.stdout


def sign_arc(raw):
    raw = b"Authentication-Results: upstream.example.test; spf=pass smtp.mailfrom=example.test; dkim=none; dmarc=pass\r\n" + raw
    return b"".join(dkim.arc_sign(raw, b"arc", b"example.test", Path("/keys/dkim.pem").read_bytes(), b"upstream.example.test")) + raw


def verify_arc(raw):
    record = Path("/keys/public.txt").read_bytes()
    status, _, reason = dkim.arc_verify(raw, dnsfunc=lambda name, **kwargs: record if name.rstrip(b".").lower() == b"arc._domainkey.example.test" else None)
    assert status == b"pass", reason
    mail = email.parser.BytesParser(policy=email.policy.default).parsebytes(raw)
    assert len(mail.get_all("ARC-Seal", [])) == 2
    assert "cv=pass" in str(mail.get_all("ARC-Seal")[0])
    local = str(mail.get_all("ARC-Authentication-Results")[0])
    assert "auth.example.test" in local and "arc=pass" in local


if __name__ == "__main__":
    main()
