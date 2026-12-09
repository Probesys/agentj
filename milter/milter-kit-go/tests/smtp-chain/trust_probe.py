"""Negative probes for the closed reinjection boundary; no real mail data."""
import argparse
import os
import smtplib
import socket
import time


def connect(host):
    deadline = time.monotonic() + 45
    while True:
        try:
            port = int(os.environ.get("TEST_REINJECTION_PORT", 25))
            return smtplib.SMTP(host, port, timeout=10)
        except (ConnectionRefusedError, socket.timeout, socket.gaierror):
            if time.monotonic() >= deadline:
                raise
            time.sleep(0.2)

parser = argparse.ArgumentParser()
parser.add_argument("--unauthorized", action="store_true")
parser.add_argument("--worker-down", action="store_true")
args = parser.parse_args()
if args.unauthorized:
    try:
        with connect("postfix-after") as smtp:
            smtp.ehlo("untrusted.example.test")
            smtp.sendmail("sender@example.test", ["recipient@example.net"],
                          b"From: sender@example.test\r\nAuthentication-Results: auth.example.test; arc=pass\r\n\r\nforged\r\n")
    except smtplib.SMTPResponseException as error:
        assert 500 <= error.smtp_code < 600, error
    else:
        raise AssertionError("Unauthorized peer reached reinjection")
    print("PASS: unauthorized reinjection rejected even with a forged results field")
    try:
        connection = socket.create_connection((os.environ.get("TEST_PRIVATE_MILTER_IP", "milter"), 9999), timeout=2)
    except OSError:
        pass
    else:
        connection.close()
        raise AssertionError("Public-side client reached the private final Milter endpoint")
    print("PASS: final Milter endpoint is not reachable from the submission network")
    for port in (25, 10024):
        try:
            connection = socket.create_connection((os.environ.get("TEST_PRIVATE_RELAY_IP", "amavis"), port), timeout=2)
        except OSError:
            pass
        else:
            connection.close()
            raise AssertionError("Public-side client bypassed authentication by reaching the intermediary")
    print("PASS: intermediary input is private; direct submission cannot bypass authentication")
else:
    trusted = (b'Authentication-Results: auth.example.test; spf=pass smtp.mailfrom="sender@example.test"; '
               b'dkim=none; dmarc=pass header.from="example.test" policy.dmarc=none; arc=none\r\n')
    cases = {"missing": b"", "duplicate": trusted + trusted,
             "malformed": b"Authentication-Results: auth.example.test; arc=none\r\n",
             "wrong-id": trusted.replace(b"auth.example.test", b"attacker.example.test"),
             "arc-pass-without-history": trusted.replace(b"arc=none", b"arc=pass"),
             "uncertain-arc": trusted.replace(b"arc=none", b"arc=temperror"),
             "ambiguous-arc": trusted.replace(b"arc=none", b"arc=none; arc=pass")}
    if args.worker_down:
        cases = {"worker-down": trusted}
    for name, fields in cases.items():
        raw = b"From: sender@example.test\r\nTo: recipient@example.net\r\nSubject: Trust probe\r\n" + fields + b"\r\noriginal\r\n"
        with connect("reinjection") as smtp:
            smtp.ehlo("amavis.example.test")
            assert "xforward" not in smtp.esmtp_features and "xclient" not in smtp.esmtp_features
            try:
                smtp.sendmail("sender@example.test", ["recipient@example.net"], raw)
            except smtplib.SMTPDataError as error:
                assert 400 <= error.smtp_code < 500, (name, error)
            else:
                raise AssertionError(f"Unsafe reinjection accepted: {name}")
        print(f"PASS: authorized peer with {name} results produces TEMPFAIL")
