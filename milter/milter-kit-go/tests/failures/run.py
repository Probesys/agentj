#!/usr/bin/env python3
"""Durable Postfix queues, real ENOSPC, worker kill and Go capture/replay kill."""
import argparse
from datetime import datetime, timezone
import json
from pathlib import Path
import subprocess
import sys
import time
import uuid

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT/'tests'))
from qualify import fingerprint
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
if args.report.exists():
    parser.error('report exists')
compose = ['docker', 'compose', '-p', 'milter-recovery-'+uuid.uuid4().hex[:12],
           '-f', 'tests/smtp-v2/compose.yml', '-f', 'tests/smtp-chain/compose.yml',
           '-f', 'tests/smtp-chain/postfix-relay.yml', '-f', 'tests/failures/compose.yml']
report = dict(started=datetime.now(timezone.utc).isoformat(), source_sha256=fingerprint(), checks=[], passed=False)


def run(*parts, check=True):
    return subprocess.run(compose+list(parts), cwd=ROOT, check=check, text=True, capture_output=True, timeout=120)


def client(action):
    return json.loads(run('exec', '-T', 'smtp-test', 'python', '/recovery.py', action).stdout)


def proxy(action):
    return json.loads(run('exec', '-T', 'proxy', 'python', '/proxy.py', action).stdout)


def wait(test, seconds=60):
    deadline = time.monotonic()+seconds
    last = None
    while time.monotonic() < deadline:
        try:
            last = test()
            if last:
                return last
        except (subprocess.CalledProcessError, ValueError, OSError):
            pass
        time.sleep(.3)
    raise AssertionError('timed out: '+repr(last))


def queues():
    return {service: [json.loads(line) for line in run('exec', '-T', service, 'postqueue', '-j').stdout.splitlines()]
            for service in ('postfix', 'amavis', 'postfix-after')}


def flush():
    for service in ('postfix', 'amavis', 'postfix-after'):
        run('exec', '-T', service, 'postqueue', '-f')


def delivered(count):
    flush()
    value = client('state')
    assert not value['failures'], value
    return value if len(value['received']) == count else None


def empty_spool():
    value = run('exec', '-T', 'milter', 'find', '/source', '-name', 'message-*.eml').stdout
    return not value.strip()


def record(name):
    assert empty_spool(), 'retained source files'
    report['checks'].append(dict(name=name, state=client('state'), queues=queues()))
    print('PASS:', name, flush=True)


try:
    run('build')
    run('up', '-d', 'smtp-test')
    wait(lambda: client('state'))
    # Compose "started" is not SMTP readiness. Wait for every queue manager
    # before submitting; otherwise an initial refusal defers mail upstream.
    for service in ('postfix', 'amavis', 'postfix-after'):
        wait(lambda: run('exec', '-T', service, 'postfix', 'status', check=False).returncode == 0)
    def downstream_queued():
        flush()
        return len(queues()['postfix-after']) >= 2
    client('downstream-0'); client('downstream-1')
    wait(downstream_queued)
    assert not client('state')['received']
    run('up', '-d', '--force-recreate', '--no-deps', 'postfix-after')
    wait(lambda: len(queues()['postfix-after']) >= 2)
    client('accept')
    wait(lambda: delivered(2))
    record('downstream-451-and-container-recreation-preserve-queued-mail')
    run('kill', '-s', 'SIGKILL', 'policy')
    client('worker-kill')
    wait(lambda: sum(map(len, queues().values())) >= 1)
    assert len(client('state')['received']) == 2
    run('up', '-d', '--no-deps', '--wait', 'policy')
    run('exec', '-T', 'postfix-after', 'postfix', 'reload')
    wait(lambda: delivered(3))
    record('worker-group-sigkill-and-managed-socket-recovery')
    # The filesystem is a private, bounded 8 MiB tmpfs volume, never the host disk.
    fill = run('exec', '-T', 'milter', 'dd', 'if=/dev/zero', 'of=/source/fault-fill.bin', 'bs=65536', check=False)
    assert fill.returncode != 0 and 'No space left' in fill.stderr, fill.stderr
    client('enospc')
    wait(lambda: sum(map(len, queues().values())) >= 1)
    time.sleep(2)
    assert len(client('state')['received']) == 3
    run('exec', '-T', 'milter', 'rm', '/source/fault-fill.bin')
    wait(lambda: delivered(4))
    record('real-enospc-tempfail-queue-retention-and-recovery')
    for index, phase in enumerate(('capture', 'replay'), 5):
        proxy(phase)
        client('go-kill-'+phase)
        wait(lambda: proxy('state')['held'])
        if phase == 'capture':
            wait(lambda: not empty_spool())
            mode = run('exec', '-T', 'milter', 'find', '/source', '-name', 'message-*.eml', '-printf', '%m\n').stdout
            assert '600' in mode, mode
        assert len(client('state')['received']) == index-1
        run('kill', '-s', 'SIGKILL', 'milter')
        proxy('abort')
        run('up', '-d', '--no-deps', 'milter')
        wait(empty_spool)
        proxy('normal')
        run('exec', '-T', 'postfix-after', 'postfix', 'reload')
        wait(lambda: delivered(index))
        record('go-sigkill-during-'+phase+'-rollback-and-queue-recovery')
    wait(lambda: not any(queues().values()))
    report['passed'] = True
finally:
    report['source_unchanged'] = fingerprint() == report['source_sha256']
    report['passed'] = report['passed'] and report['source_unchanged']
    with args.report.open('x') as output:
        json.dump(report, output, indent=2)
    logs = run('logs', '--no-color', check=False)
    with args.report.with_suffix('.log').open('x') as output:
        output.write(logs.stdout+logs.stderr)
    run('down', '--volumes', '--remove-orphans', check=False)
if not report['passed']:
    raise SystemExit(1)
