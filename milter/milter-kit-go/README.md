# milter-kit-go

Go Milter (Go 1.25+) for SPF, DKIM, DMARC and ARC verification, external policy,
and final DKIM/ARC signing. Covered by the [AgentJ license](../../LICENSE).

## Configure and run

The [`urlmilter.yaml`](config/urlmilter.yaml) profile combines authentication before
Amavis and trusted authentication import, policy and DKIM after Amavis in one
process. Set the listener addresses, trusted SMTP peer and signing key before use.

```sh
go build -o milter-kit-go ./cmd/milter-kit-go
./milter-kit-go check -config config/urlmilter.yaml
./milter-kit-go serve -config config/urlmilter.yaml
```

Postfix selects the Milter endpoint; Postfix and Amavis control SMTP routing.
See the [operations guide](docs/operations.md) for private reinjection, spool
ownership, PHP capacity and signing behavior.

## Source layout

- `cmd/milter-kit-go` is the CLI. `kit` exposes `Load`, `CheckListeners` and
  `ServeListeners` for embedding. The caller supplies configuration and
  context; the engine owns its listeners, spool and IPC connections.
- `internal/pipeline` validates proposals before the Milter adapter emits actions.
  `internal/spool` captures the source; `internal/policyipc` implements the
  [IPC v2 contract](docs/ipc-v2.md) used by the PHP worker. If
  `external_policy.version` is specified, it must be `2`.

## Verification

Run Go tests with `go test -race ./...`. To exercise the PHP worker, MIME
regressions and SMTP chain together, run from this directory with Docker and
Python:

```sh
python3 tests/qualify.py --amavis
```

Add `--production` for non-root isolation and queue recovery under crash/ENOSPC.
These tests qualify the checked-out components and profiles, rather than a
deployment's capacity or site-specific SMTP routing.

For individual SMTP checks:

| Command | What it exercises |
|---|---|
| `python3 tests/smtp-v2/run.py` | MIME patching, DKIM and S/MIME verification, worker outage and recovery |
| `python3 tests/smtp-v2/run.py --postfix-chain --arc` | Trusted authentication import across a private SMTP handoff and ARC extension |
| `python3 tests/smtp-v2/run.py --single-process` | Two listeners with real Amavis, DKIM only when policy changes the message, queued delivery after PHP recovery, clean SIGTERM and delivery after restart |

The SMTP suite generates temporary keys and cleans up its own Compose project.
The Go test policies are fixtures; the AgentJ demo uses its own Symfony policy.
