#!/usr/bin/env python3
"""Isolated v2 SMTP qualification; removes only its unique project's volumes."""
from pathlib import Path
import argparse
import json
import subprocess
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
project = "milter-v2-" + uuid.uuid4().hex[:12]
compose = ["docker", "compose", "-p", project, "-f", "tests/smtp-v2/compose.yml"]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("--messages", type=int, default=12)
parser.add_argument("--chain", action="store_true", help="Include authentication, local DNS and real Amavis")
parser.add_argument("--postfix-chain", action="store_true", help="Two-instance trust handoff with a Postfix relay, without Amavis")
parser.add_argument("--single-process", action="store_true", help="One YAML-configured Milter, two listeners, real Amavis and a PHP body marker")
parser.add_argument("--arc", action="store_true", help="Verify and extend ARC across the reference rewrite")
parser.add_argument("--no-8bitmime", action="store_true", help="Deliver to an SMTP sink that does not advertise 8BITMIME")
parser.add_argument("--hardened", action="store_true", help="Single-instance UID 10001, readonly root, zero capabilities")
args = parser.parse_args()
if args.chain and args.postfix_chain:
    parser.error("choose --chain (Amavis) or --postfix-chain")
if args.postfix_chain:
    args.chain = True
if args.single_process:
    if args.postfix_chain or args.arc or args.no_8bitmime:
        parser.error("--single-process uses the real Amavis chain with the marker sink")
    args.chain = True
if args.hardened and (args.chain or args.arc):
    parser.error("--hardened currently qualifies the single-instance deployment, not the root-only DNS fixture")
if args.hardened:
    compose += ["-f", "tests/deployment/nonroot.yml"]
if not 1 <= args.messages <= 10000:
    parser.error("--messages must be 1..10000")
if args.chain:
    compose += ["-f", "tests/smtp-chain/compose.yml"]
if args.postfix_chain:
    compose += ["-f", "tests/smtp-chain/postfix-relay.yml"]
if args.single_process:
    compose += ["-f", "tests/smtp-chain/single-process.yml"]
if args.arc and not args.chain:
    compose += ["-f", "tests/arc/compose.yml"]


def run(*args, check=True):
    return subprocess.run(compose + list(args), cwd=ROOT, check=check)


def inspect_service(service):
    container = subprocess.check_output(compose + ["ps", "-a", "-q", service], cwd=ROOT, text=True).strip()
    return json.loads(subprocess.check_output(["docker", "inspect", container], text=True))[0]


def private_address(service, network):
    return next(value["IPAddress"] for name, value in inspect_service(service)["NetworkSettings"]["Networks"].items()
                 if name.endswith("_" + network) and value["IPAddress"])


def verify_deliveries(messages):
    options = [] if args.single_process else ["--messages", str(messages)]
    if args.chain and not args.single_process:
        options.append("--chain")
    if args.arc:
        options.append("--arc")
    if args.no_8bitmime:
        options.append("--no-8bitmime")
    run("run", "--rm", "--no-deps", "--use-aliases", "smtp-test", *options)


def wait_for_deferred_queue_id(queue_id):
    deadline = time.monotonic() + 25
    while time.monotonic() < deadline:
        output = subprocess.check_output(compose + ["exec", "-T", "postfix", "postqueue", "-j"], cwd=ROOT, text=True)
        for line in output.splitlines():
            entry = json.loads(line)
            if entry["queue_id"] != queue_id or entry["queue_name"] != "deferred":
                continue
            assert {recipient["address"] for recipient in entry["recipients"]} == {
                "recipient@example.net", "second@example.net"
            }, entry
            for recipient in entry["recipients"]:
                reason = recipient.get("delay_reason", "")
                assert "451" in reason and "reinjection]:10025" in reason, entry
            return
        time.sleep(0.2)
    raise AssertionError(f"Ingress Postfix did not defer message {queue_id} during the PHP outage")


def verify_deferred_delivery(queue_id, message_id):
    command = compose + ["run", "--rm", "--no-deps", "--use-aliases", "smtp-test", "--await-deferred", message_id]
    with subprocess.Popen(command, cwd=ROOT, text=True, stdout=subprocess.PIPE) as client:
        # Flush only once the independent sink is bound; do not submit a replacement.
        ready = client.stdout.readline().strip()
        assert ready == "READY", ready
        run("exec", "-T", "postfix", "postqueue", "-i", queue_id)
        output, _ = client.communicate(timeout=30)
        print(output, end="", flush=True)
        if client.returncode != 0:
            raise subprocess.CalledProcessError(client.returncode, command)


try:
    run("build")
    run("up", "-d", "postfix")
    if args.single_process:
        running = subprocess.check_output(compose + ["ps", "--services", "--status", "running"], cwd=ROOT, text=True).splitlines()
        assert "milter" in running and "auth" not in running, running
    if args.hardened:
        run("exec", "-T", "policy", "php", "-r", "if(posix_geteuid()!==10001 || @file_put_contents('/source/forbidden', 'x')!==false || @file_put_contents('/sdk/forbidden', 'x')!==false) exit(1);")
        for service in ('milter','policy'):
            info = inspect_service(service)
            assert info['Config']['User'] == '10001:10001'
            assert info['HostConfig']['ReadonlyRootfs'] and 'ALL' in info['HostConfig']['CapDrop']
            assert any(value.startswith('no-new-privileges') for value in info['HostConfig']['SecurityOpt'])
    if args.chain:
        # Test real private IPs, not merely absence of service-name DNS records.
        run("run", "--rm", "--no-deps", "-e", "TEST_PRIVATE_MILTER_IP=" + private_address("milter", "signing"),
            "-e", "TEST_PRIVATE_RELAY_IP=" + private_address("amavis", "filtering"),
            "--entrypoint", "python", "smtp-test", "/trust_probe.py", "--unauthorized")
        run("run", "--rm", "--no-deps", "trusted-probe")
    verify_deliveries(args.messages)
    run("stop", "policy")
    if args.chain:
        run("run", "--rm", "--no-deps", "trusted-probe", "--worker-down")
    else:
        run("run", "--rm", "--no-deps", "smtp-test", "--expect-tempfail")
    if args.single_process:
        message_id = "worker-outage-" + uuid.uuid4().hex
        queue_id = subprocess.check_output(compose + ["run", "--rm", "--no-deps", "smtp-test",
                                                       "--submit-deferred", message_id], cwd=ROOT, text=True).strip()
        wait_for_deferred_queue_id(queue_id)
    # The source volume must be empty of message files after both outcomes.
    run("exec", "-T", "milter", "sh", "-ec", 'test -z "$(find /source -name \'message-*.eml\' -print -quit)"')
    run("up", "-d", "--no-deps", "--wait", "policy")
    run("exec", "-T", "postfix", "postfix", "reload")
    if args.chain:
        run("exec", "-T", "postfix-after", "postfix", "reload")
    if args.single_process:
        verify_deferred_delivery(queue_id, message_id)
    verify_deliveries(2)
    if args.single_process:
        # Stop the mail transports before testing SIGTERM on an idle Milter.
        # Restart Amavis too so it cannot reuse a closed SMTP connection.
        run("stop", "postfix", "amavis", "postfix-after")
        # Compose stops PID 1 via SIGTERM; a forced kill or timeout is not a clean exit.
        run("stop", "--timeout", "15", "milter")
        state = inspect_service("milter")["State"]
        assert state["Status"] == "exited" and state["ExitCode"] == 0, state
        run("up", "-d", "--no-deps", "--wait", "milter", "postfix-after", "amavis", "postfix")
        verify_deliveries(2)
        print("PASS: clean SIGTERM and both listeners working after restart", flush=True)
    run("exec", "-T", "milter", "sh", "-ec", 'test -z "$(find /source -name \'message-*.eml\' -print -quit)"')
finally:
    run("logs", "--no-color", check=False)
    run("down", "--volumes", "--remove-orphans", check=False)
