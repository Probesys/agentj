"""Extra independent assertions for authentication-before-mutation routing."""
import email.parser
import email.policy
import hashlib
import os
from pathlib import Path

import dkim


def sign_original(raw):
    # Simulate sender injection, including duplicate/case-varied owned IDs.
    # The ingress instance must remove both before exporting its own result.
    raw = (b"Authentication-Results: auth.example.test; spf=fail; dkim=fail; dmarc=fail; arc=pass\r\n"
           b"Authentication-Results: AUTH.EXAMPLE.TEST;\r\n\tspf=pass header.d=attacker.test\r\n"
           b'Authentication-Results: (forged) "auth.example.test" 1; arc=pass\r\n' + raw)
    parsed = email.parser.BytesParser(policy=email.policy.default).parsebytes(raw, headersonly=True)
    if "Date" not in parsed:
        raw = b"Date: Thu, 15 Oct 2026 00:00:00 +0000\r\n" + raw
    if "Message-ID" not in parsed:
        raw = b"Message-ID: <" + hashlib.sha256(raw).hexdigest().encode() + b"@example.test>\r\n" + raw
    signature = dkim.sign(raw, b"mail", b"example.test", Path("/keys/dkim.pem").read_bytes(),
                          include_headers=[b"from", b"to", b"subject", b"mime-version", b"content-type"],
                          canonicalize=(b"relaxed", b"relaxed"))
    return signature + raw


def verify_chain(raw, *, rewritten, arc=True, final_signed=True):
    mail = email.parser.BytesParser(policy=email.policy.default).parsebytes(raw)
    results = [str(value) for value in mail.get_all("Authentication-Results", [])
               if str(value).strip().startswith("auth.example.test;")]
    assert len(results) == 1, results
    for result in ("spf=pass", "dkim=pass", "dmarc=pass"):
        assert result in results[0], results
    if os.environ.get("TEST_INTERMEDIARY") == "postfix":
        assert any("relay.example.test" in str(value) for value in mail.get_all("Received", [])), "Missing Postfix relay hop"
    else:
        assert any("amavis.example.test" in str(value) and "amavis, port 10024" in str(value)
                   for value in mail.get_all("Received", [])), "Missing real Amavis hop"
    signatures = mail.get_all("DKIM-Signature", [])
    expected_count = 2 if final_signed else 1
    assert len(signatures) == expected_count, f"Expected {expected_count} DKIM signatures, got {len(signatures)}"
    record = Path("/keys/public.txt").read_bytes()
    verifier = dkim.DKIM(raw)
    lookup = lambda name, **kwargs: record if name.rstrip(b".").lower() == b"mail._domainkey.example.test" else None
    if final_signed:
        assert verifier.verify(idx=0, dnsfunc=lookup), "Final DKIM failed"
    try:
        original_valid = verifier.verify(idx=expected_count - 1, dnsfunc=lookup)
    except dkim.ValidationError:
        original_valid = False
    assert original_valid == (not rewritten), "Original DKIM does not reflect body mutation"
    if not arc:
        return
    status, _, reason = dkim.arc_verify(raw, dnsfunc=lambda name, **kwargs: record if name.rstrip(b".").lower() == b"arc._domainkey.example.test" else None)
    assert status == b"pass", reason
    latest = str(mail.get_all("ARC-Authentication-Results")[0])
    assert "auth.example.test" in latest and "dkim=pass" in latest
