#!/usr/bin/env python3
"""Repeatable, application-independent component + SMTP qualification gates."""
import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parents[1]
SDK = ROOT.parent / "milter-kit-php"
REPO = ROOT.parent.parent


def fingerprint():
    files = [REPO / "LICENSE"]
    files.extend(ROOT / name for name in ("go.mod", "go.sum", "Dockerfile", ".dockerignore", "docs/ipc-v2.md"))
    for directory in ("cmd", "kit", "internal", "config", "contracts", "tests"):
        for path in (ROOT / directory).rglob("*"):
            if path.is_file() and "__pycache__" not in path.parts:
                files.append(path)
    for path in SDK.rglob('*'):
        if path.is_file() and not any(part in ('vendor', '.git', '__pycache__') for part in path.relative_to(SDK).parts):
            files.append(path)
    digest = hashlib.sha256()
    for path in sorted(set(files)):
        name = str(path.relative_to(REPO))
        digest.update(name.encode() + b"\x00")
        digest.update(path.read_bytes())
    return digest.hexdigest()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--fuzz-seconds", type=int, default=10)
    parser.add_argument("--messages", type=int, default=12)
    parser.add_argument("--amavis", action="store_true", help="Also qualify real Amavis (optional integration)")
    parser.add_argument("--production", action="store_true", help="Also run durable-queue/crash/ENOSPC and nonroot deployment gates")
    parser.add_argument("--report", type=Path, help="New JSON file; existing files are never overwritten")
    args = parser.parse_args()
    if not 1 <= args.fuzz_seconds <= 3600 or not 1 <= args.messages <= 10000:
        parser.error("invalid fuzz duration or message count")
    if args.report and args.report.exists():
        parser.error("report already exists")
    revision = subprocess.run(["git", "rev-parse", "HEAD"], cwd=ROOT, text=True, capture_output=True)
    report = dict(started=datetime.now(timezone.utc).isoformat(), source_sha256=fingerprint(),
                  git_revision=revision.stdout.strip() if revision.returncode == 0 else None,
                  dirty=bool(subprocess.check_output(["git", "status", "--porcelain"], cwd=ROOT)) if revision.returncode == 0 else None, checks=[])
    base = ["docker", "run", "--rm", "-v", f"{ROOT.parent}:/workspace", "-w", "/workspace/milter-kit-go"]
    gates = [
        ("build-go-php-fixture", ["docker", "build", "-f", "tests/Dockerfile", "-t", "milter-kit-go-conformance", "."]),
        ("go-race-and-php", base + ["-e", "MILTER_REQUIRE_PHP=1", "-e", "MILTER_REQUIRE_ARC=1", "milter-kit-go-conformance", "go", "test", "-race", "-count=1", "./..."]),
        ("go-vet", base + ["milter-kit-go-conformance", "go", "vet", "./..."]),
        ("php-sdk", base + ["milter-kit-go-conformance", "php", "../milter-kit-php/tests/run.php"]),
        ("php-prefork-supervisor", base + ["milter-kit-go-conformance", "python3", "../milter-kit-php/tests/supervisor.py"]),
    ]
    for target in ("FuzzStrictFrames", "FuzzPatchAssembly"):
        gates.append((target, base + ["milter-kit-go-conformance", "go", "test", "./internal/policyipc", "-run", "^$",
                                      "-fuzz", f"^{target}$", f"-fuzztime={args.fuzz_seconds}s", "-parallel=2"]))
    gates.append(("FuzzTrustedResults", base + ["milter-kit-go-conformance", "go", "test", "./internal/authentication", "-run", "^$",
                                               "-fuzz", "^FuzzTrustedResults$", f"-fuzztime={args.fuzz_seconds}s", "-parallel=2"]))
    gates += [
        ("mime-corpus", base + ["milter-kit-go-conformance", "php", "tests/mime/corpus.php"]),
        ("mime-transfer-codecs", base + ["milter-kit-go-conformance", "php", "tests/mime/transfer.php"]),
        ("smtp-v2-delivery-and-recovery", [sys.executable, "tests/smtp-v2/run.py", "--messages", str(args.messages)]),
        ("smtp-postfix-trusted-handoff", [sys.executable, "tests/smtp-v2/run.py", "--postfix-chain", "--arc", "--messages", str(args.messages)]),
        ("smtp-arc-extension-across-mime-rewrite", [sys.executable, "tests/smtp-v2/run.py", "--arc", "--messages", str(args.messages)]),
    ]
    if args.amavis:
        gates.append(("smtp-amavis-trusted-handoff", [sys.executable, "tests/smtp-v2/run.py", "--chain", "--arc", "--messages", str(args.messages)]))
        gates.append(("smtp-amavis-single-process", [sys.executable, "tests/smtp-v2/run.py", "--single-process"]))
    if args.production:
        gates.append(("smtp-nonroot-isolation", [sys.executable, "tests/smtp-v2/run.py", "--hardened", "--messages", str(args.messages)]))
        gates.append(("smtp-durable-queue-crash-enospc", [sys.executable, "tests/failures/run.py", "--report", str(args.report.with_name(args.report.stem+'-recovery.json'))] if args.report else
                      [sys.executable, "tests/failures/run.py", "--report", f"/tmp/opencode/recovery-{time.time_ns()}.json"]))
    try:
        for name, command in gates:
            start = time.monotonic()
            completed = subprocess.run(command, cwd=ROOT)
            report["checks"].append(dict(name=name, command=command, returncode=completed.returncode,
                                         seconds=time.monotonic() - start))
            if completed.returncode:
                break
    finally:
        report["source_unchanged"] = fingerprint() == report["source_sha256"]
        report["passed"] = len(report["checks"]) == len(gates) and all(check["returncode"] == 0 for check in report["checks"]) and report["source_unchanged"]
        report["scope"] = "Interface baselines, supervised SDK and SMTP; optional crash/queue/nonroot evidence; not deployment-specific production certification"
        encoded = json.dumps(report, indent=2) + "\n"
        if args.report:
            with args.report.open("x") as output:
                output.write(encoded)
        print(encoded)
    return 0 if report["passed"] else 1


if __name__ == "__main__":
    sys.exit(main())
