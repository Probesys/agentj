"""Independent dkimpy ARC oracle, using only ephemeral test keys/local DNS."""
import argparse
import json
from pathlib import Path
import sys

import dkim

parser = argparse.ArgumentParser()
parser.add_argument("mode", choices=["verify", "sign"])
parser.add_argument("--key", required=True)
args = parser.parse_args()
raw = sys.stdin.buffer.read()
if args.mode == "sign":
    fields = dkim.arc_sign(raw, b"arc", b"example.test", Path(args.key).read_bytes(), b"mx.example.test")
    sys.stdout.buffer.write(b"".join(fields) + raw)
else:
    def lookup(name, **kwargs):
        return Path(args.key).read_bytes() if name.rstrip(b".").lower() == b"arc._domainkey.example.test" else None
    try:
        status, details, reason = dkim.arc_verify(raw, dnsfunc=lookup)
        print(json.dumps(dict(status=(status.decode() if isinstance(status, bytes) else "fail" if status is None else str(status)), reason=str(reason))))
    except dkim.DKIMException as error:
        print(json.dumps(dict(status="fail", reason=str(error))))
