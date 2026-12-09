# Operating the Milter

## Listener and SMTP routing

Configure named `listeners` in YAML, even for one endpoint. An authentication-only
listener streams BODY into the DKIM verifier and needs neither retained BODY nor
PHP. An IPC v2 policy listener requires a dedicated spool. A signing-only
listener can also use a spool to avoid whole-body buffering.

Run `milter-kit-go check -config …` before `serve`. Check validates the
configuration and keys without binding, opening spools or connecting to PHP.
Serve binds all listeners before handling traffic. Use private Unix or TCP
endpoints reachable only by the intended MTA.

### Trusted authentication after Amavis

The first listener removes forged `Authentication-Results` for its `authserv_id`
before adding its own. The final listener accepts the configured `authserv_id`
only from an explicit peer prefix. Use the actual Milter peer address after
routing; it may be a local Postfix instance rather than Amavis itself.

The SMTP reinjection listener must be private and restrict SMTP clients to the
intended Amavis peer. Disable XFORWARD and XCLIENT on this hop; a client must
not be able to bypass authentication by submitting to reinjection or the
private policy transport. Missing, duplicate or invalid trusted results cause
TEMPFAIL. [`config/urlmilter.yaml`](../config/urlmilter.yaml) shows the Go
settings; the consumer owns the matching SMTP and network configuration.

### Signing

DKIM uses the configured domain, selector and RSA key (at least 2048 bits).
`dkim_sign.mode` defaults to `always`; `on-policy-change` signs only after a
policy edit to a header or the body. Envelope-only edits and authentication
headers do not trigger DKIM. Go normalizes the final body to 7-bit MIME when
needed for delivery without `8BITMIME`, then signs. A conversion that cannot
preserve the content, such as a protected signed part, fails temporarily.

Optional `arc-seal` goes last and requires local authentication or a closed
trusted handoff. ARC verification does not itself grant sender trust or
override DMARC. Keep signing keys outside the spool and socket directories;
publish the new selector before rotating and retain the old public key while
mail can still be queued.

## Spool and PHP worker

Use a dedicated local directory per spooling listener. Startup marks an empty
directory, takes an exclusive lock and reclaims only regular managed `.eml`
files in a marked directory. It refuses an unmarked nonempty directory. Keep
the marker and lock in place.

`spool.bytes` bounds logical bytes, `spool.files` bounds file count, and
`limits.message_bytes` bounds individual messages. Leave room for filesystem
overhead and an additional file when a stage needs to rebuild the source after
header edits or normalize MIME. `limits.header_bytes` (128 KiB by default)
also applies to proposed header edits.

Go seals the source at EOM and passes its basename only after `need_body`.
Mount the source **read-only** for PHP, using a matching numeric UID for the
0400 files and 0700 directory. Keep the spool accessible until signing and
replay finish. Go owns cleanup on completion, failure, abort or disconnect.

`external_policy.concurrency` limits simultaneous exchanges; waiting for a
slot counts toward the policy timeout. Connections are fresh by default.
If enabling `pool_connections`, reserve PHP prefork capacity for idle leases
and set `idle_timeout_milliseconds` below the PHP worker's idle timeout.
A failed exchange is discarded and Go returns TEMPFAIL. Postfix owns delivery
retries; a callback may therefore run again during a later SMTP attempt.

## Diagnose failures

Use the Go queue ID, decision, duration and spool counters to correlate the
Postfix queue with PHP events. Track filesystem blocks and inodes separately
from `spool.bytes`. If the worker is down, restore its socket/service and let
Postfix retry. Stop the owning instance before investigating a quota or
cleanup failure; avoid removing live files or locks.

SIGTERM gives Go up to ten seconds to drain. Startup will not overwrite an
existing Milter listener socket. Verify it has no live owner before removing
it. For rollback, restore compatible binaries, configuration and worker together.

Run the [verification suite](../README.md#verification) against the intended
components. Capacity, routing and failover still depend on the deployment.
