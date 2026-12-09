#!/usr/bin/env python3
"""Process-level prefork, timeout, recycling, drain and crash-recovery checks."""
from concurrent.futures import ThreadPoolExecutor
import json
import os
from pathlib import Path
import signal
import socket
import struct
import subprocess
import tempfile
import time

SDK = Path(__file__).resolve().parents[1]


def wait(predicate, seconds=8):
    deadline = time.monotonic() + seconds
    while time.monotonic() < deadline:
        try:
            value = predicate()
            if value:
                return value
        except (OSError, ValueError, KeyError):
            pass
        time.sleep(.03)
    raise AssertionError('condition did not become true')


def frame(value):
    data = json.dumps(value).encode()
    return struct.pack('!I', len(data)) + data


def read(sock, size):
    value = b''
    while len(value) < size:
        chunk = sock.recv(size-len(value))
        if not chunk:
            raise EOFError('policy closed without a complete result')
        value += chunk
    return value


with tempfile.TemporaryDirectory(prefix='milter-supervisor-') as directory:
    root = Path(directory)
    path = root / 'policy.sock'
    config = root / 'worker.json'
    options = dict(socket=str(path), source=str(root), workers=2, requestSeconds=1,
                   idleSeconds=2, maxExchanges=2, maxRequests=5, graceSeconds=3)
    config.write_text(json.dumps(options))
    policy = root / 'policy.php'
    policy.write_text('''<?php
return static function (\\MilterKit\\Session $s): void {
    $sender = $s->metadata()['message']['sender'];
    if ($sender === 'hang@test') { touch(__DIR__.'/hung'); while (true) { usleep(10000); } }
    if ($sender === 'error@test') { throw new RuntimeException('test'); }
    if ($sender === 'after@test') { $s->finish(); throw new RuntimeException('after decision'); }
    if ($sender === 'missing@test') { return; }
    if ($sender === 'hold@test') {
        touch(__DIR__ . '/entered');
        $until=hrtime(true)+500000000;
        while (hrtime(true)<$until) { usleep(10000); }
    }
    $s->finish();
};
''')
    output = open(root/'service.log', 'w+')
    processes = []

    def start():
        process = subprocess.Popen(['php', str(SDK/'bin/worker.php'), str(config), str(policy)],
                                   stdout=output, stderr=output, start_new_session=True)
        processes.append(process)
        return process

    def state():
        return json.loads(Path(str(path)+'.status.json').read_text())

    def ready():
        value = state()
        return value if len(value['workers']) == 2 and value['master'] == master.pid and master.poll() is None else None

    def request(sender='normal@test'):
        with socket.socket(socket.AF_UNIX) as connection:
            connection.settimeout(6)
            connection.connect(str(path))
            connection.sendall(frame(dict(version=2, id='a'*32, type='evaluate', context={},
                message=dict(sender=sender, recipients=[], headers=[], leading_space=True),
                source=dict(size=2, body_offset=2))))
            value = json.loads(read(connection, struct.unpack('!I', read(connection, 4))[0]))
            assert value['decision'] == 'continue' and value['payload_bytes'] == 0
            return value

    try:
        master = start()
        initial = wait(ready)
        assert subprocess.run(['php', str(SDK/'bin/health.php'), str(path)]).returncode == 0
        competitor = start()
        assert competitor.wait(5) != 0
        request()
        victim = state()['workers'][0]
        os.kill(victim, signal.SIGKILL)
        wait(lambda: ready() if victim not in state()['workers'] else None)
        with ThreadPoolExecutor(max_workers=4) as clients:
            assert len(list(clients.map(lambda _: request(), range(24)))) == 24
        wait(ready)
        wait(lambda: state()['counters']['results_written'] >= 25)
        assert set(initial['workers']) != set(state()['workers']), 'workers were not recycled'
        for bad in ('error@test', 'after@test', 'missing@test', 'hang@test'):
            try:
                request(bad)
            except EOFError:
                pass
            else:
                raise AssertionError('failed policy accepted: '+bad)
        wait(ready)
        with socket.socket(socket.AF_UNIX) as trickle:
            trickle.settimeout(4)
            trickle.connect(str(path))
            started = time.monotonic()
            trickle.sendall(b'\x00')
            ended = trickle.recv(1)
            assert ended == b'' and time.monotonic()-started < 3, (ended, time.monotonic()-started)
        wait(ready)
        # SIGTERM must preserve a result already executing, then reap all workers.
        with ThreadPoolExecutor(max_workers=1) as client:
            active = client.submit(request, 'hold@test')
            wait(lambda: (root/'entered').exists())
            master.send_signal(signal.SIGTERM)
            active.result(timeout=5)
        assert master.wait(5) == 0 and not path.exists()
        assert not Path(str(path)+'.status.json').exists()
        print('PASS: bounded workers, replacement/recycling, errors, hard deadlines and graceful drain')
        # A killed master alone must not permit a second generation over live orphans.
        master = start()
        wait(ready)
        master.kill()
        master.wait(5)
        competitor = start()
        assert competitor.wait(5) != 0
        os.killpg(master.pid, signal.SIGKILL)
        master = start()
        wait(ready)
        request()
        master.send_signal(signal.SIGTERM)
        assert master.wait(5) == 0
        path.write_bytes(b'unrelated-file')
        assert start().wait(5) != 0 and path.read_bytes() == b'unrelated-file'
        path.unlink()
        status_path=Path(str(path)+'.status.json')
        status_path.write_text('unrelated-state')
        assert start().wait(5) != 0 and status_path.read_text() == 'unrelated-state' and not path.exists()
        status_path.unlink()
        print('PASS: crash-group recovery, live-generation lock and unrelated-path preservation')
        # External stop has a bound even when the callback ignores TERM in user code.
        options['requestSeconds'] = 10
        options['graceSeconds'] = 1
        config.write_text(json.dumps(options))
        (root/'hung').unlink(missing_ok=True)
        master = start()
        wait(ready)
        with ThreadPoolExecutor(max_workers=1) as client:
            active = client.submit(request, 'hang@test')
            wait(lambda: (root/'hung').exists())
            began=time.monotonic()
            master.send_signal(signal.SIGTERM)
            assert master.wait(4) == 0 and time.monotonic()-began < 3
            try:
                active.result(timeout=2)
            except EOFError:
                pass
            else:
                raise AssertionError('hung callback survived forced drain')
        print('PASS: graceful deadline forcibly reaps an unresponsive callback')
        options['restartLimit'] = 1
        config.write_text(json.dumps(options))
        master = start()
        victim = wait(ready)['workers'][0]
        os.kill(victim, signal.SIGKILL)
        assert master.wait(6) != 0 and not path.exists()
        print('PASS: crash budget stops a failing service instead of a restart storm')
    except BaseException:
        output.flush()
        print((root/'service.log').read_text())
        raise
    finally:
        for process in processes:
            try:
                os.killpg(process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            process.wait(timeout=5)
        output.close()
