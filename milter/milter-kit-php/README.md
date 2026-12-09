# milter-kit-php

PHP worker (PHP 8.2+) for external policies over IPC v2. Covered by the
[AgentJ license](../../LICENSE).

## Source layout

The worker CLI, AgentJ demo and tests load `MilterKit\` classes through
`autoload.php`. See the shared [IPC v2 reference](../milter-kit-go/docs/ipc-v2.md).

## Write a policy

The worker loads a PHP file that returns a `callable(Session): void`. Start
with `Session::metadata()` for the envelope and headers. Call `finish()` once
with the decision, header/envelope mutations and any body patches. If the
metadata is enough, the policy can finish without opening the mail.

For MIME changes, call `source()` once to open the full RFC message in
read-only mode, pass the stream and source size to `MimeRewriter::plan()`,
and close the stream in `finally`. The callback receives decoded HTML bytes;
the SDK handles base64, quoted-printable, 7bit and 8bit transfer encodings.
Charset conversion is the policy's responsibility. The SDK skips attached,
named, signed and encrypted parts. The resulting patches use absolute byte
offsets in the original message and may edit only the body.

`mailparse` and `mbstring` are needed for MIME rewriting. Transport-only
policies do not load the MIME engine. The IPC defaults bound the control
frame to 256 KiB, the source to 25 MiB, the replacement payload to 1 MiB and
the patch count to 1000. Go validates the full result before Milter replay.

## Run the supervised worker

```sh
php bin/worker.php /etc/worker.json /etc/policy.php
php bin/health.php /run/milter-kit-go/policy.sock
```

The worker requires CLI `pcntl` and `posix`; its config specifies `socket`,
`source` and optional [`WorkerOptions`](src/WorkerOptions.php). Give the worker
an owned socket directory without group/world write permissions and mount
the source read-only. The PHP worker image expects the two paths as arguments.

The supervisor bounds the worker count, active request time and idle
connections. It recycles workers, limits crash restarts and drains on SIGTERM.
It sends a prepared `finish()` result only after the callback returns
successfully. A direct `Session` writes immediately; neither result confirms
SMTP delivery. Have the service manager stop the full process group so orphaned
workers cannot retain the socket lock. Preserve the lock and socket ownership
records; recovery only replaces an owned stale socket.

`health.php` checks the socket, worker count and fresh status. Use Go and
Postfix logs to diagnose delivery; the worker's counters describe IPC exchanges.

## Verification

```sh
php milter/milter-kit-php/tests/run.php
docker build -f milter/milter-kit-php/Dockerfile --target test -t milter-kit-php-tests .
docker run --rm milter-kit-php-tests
```

Run these commands from the AgentJ root. The [Go qualification
suite](../milter-kit-go/README.md#verification) also exercises the shared
decision vectors, native MIME corpus and SMTP delivery.
