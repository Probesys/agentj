# On-demand policy IPC v2 — baseline revision 1

External policies use IPC v2. `external_policy.version` can be omitted or set
to `2`. An incompatible schema change requires a new wire version and explicit
selection. Failed exchanges do not retry automatically.

## Responsibility boundary

- The Milter owns message capture, immutable source lifetime, resource quotas,
  validation of proposals, final assembly/signing and MTA actions.
- The policy worker owns MIME interpretation and business rules. Go validates
  transport bounds and proposed actions, not the worker's MIME interpretation.
- The transport returns **proposals**, never Milter actions. Metadata mutations
  still require the pipeline's semantic validation and total message-size check
  before replay. A valid transport response is not proof a policy is correct.
- Qualification uses test policies and expected message bytes.

## Framing and types

Each control frame is a four-byte unsigned network-order JSON length followed
by exactly that many UTF-8 JSON bytes. The frame limit excludes the prefix.
Schema fields have lower-case snake_case names (opaque context dictionary keys
are data, not schema fields); unknown fields, duplicate keys
at any depth, null required fields and noncanonical upper-case field names are
refused. JSON nesting is limited to 32. Arrays are always arrays, never null.
Integers are integral JSON numbers, not strings. RFC header values are standard
padded base64; the raw replacement payload is **not** base64 or JSON.

Limits are trusted deployment configuration, not negotiated by a peer. Current
defaults: control frame 256 KiB, total replacement payload 1 MiB, source/final
patched-source size 25 MiB, 1000 patches, 11500 metadata mutations. A peer must
stay within the deployment's configured limits; advertise/configure compatible
limits out of band. The reference fixture uses these defaults.

## Exchange state machine

```text
Go                                      PHP
evaluate ------------------------------>
         <------------------------------ result + optional payload [terminal]
    OR
         <------------------------------ need_body [at most once]
body (file reference) ----------------->
         <------------------------------ result + optional payload [terminal]
```

The client generates a cryptographically random 128-bit ID as 32 lower-case
hex characters. Every frame in that exchange carries `version: 2` and the
same `id`. No request pipelining, interleaving, body request after a result,
second body request, automatic version downgrade or automatic retry is allowed.

One total deadline covers connect, frames, the source-offer callback and payload
receipt; cancellation closes the socket. The callback must honor its context.
An error discards the exchange's proposals and makes the connection unusable.
The Milter integration translates policy/transport failure to TEMPFAIL, never accepting modified mail
on an incomplete exchange. Application side effects are not rolled back by
this transport: do not assume exactly-once execution across SMTP retries.

The Go client uses fresh connections by default. An explicit bounded pool can
lease a persistent connection for the exchange only, releasing it before
assembly/DKIM. Idle expiry and a non-consuming Unix descriptor probe discard
closed connections or connections with unsolicited bytes before sending a new
evaluation. A race after that probe can still fail the call: no evaluation is
retried. Cancellation completes before a lease is returned. Failed connections
are discarded. Coordinate capacity with prefork workers: idle sockets can
occupy entire PHP processes. Each idle lease has a timer that closes it on
expiry even without another request; a stopped timer cannot close a subsequent
active lease of the same connection.

## Evaluate: metadata only

```json
{
  "version": 2,
  "id": "0123456789abcdef0123456789abcdef",
  "type": "evaluate",
  "context": {"hostname":"smtp.example.test","ip":null,"port":0,"helo":"","macros":{}},
  "message": {
    "sender": "sender@example.test",
    "recipients": ["recipient@example.test"],
    "headers": [{"name":"Content-Type","value":"IHRleHQvcGxhaW4="}],
    "leading_space": true
  },
  "source": {"size":101,"body_offset":80}
}
```

`context` is the existing `message.Context` shape. `message` contains envelope
and ordered headers, but **no body field**. `source` describes the exact
immutable RFC 5322 bytes the host can offer: `size` is the full file length,
`body_offset` is the first BODY byte after the root headers and separating
CRLF. It satisfies `2 <= body_offset <= size <= message limit`. Empty bodies
are allowed. The host is responsible for agreement between metadata and file.

No source file is created by the transport itself. Capturing BODY bytes for
later signing or possible policy use remains the host/spool's responsibility;
“no file offered” does not mean “no source storage anywhere”.

## Optional source request and offer

```json
{"version":2,"id":"0123456789abcdef0123456789abcdef","type":"need_body"}
```

Only this state invokes the host's source-offer callback, once at most:

```json
{"version":2,"id":"0123456789abcdef0123456789abcdef","type":"body","file":{"name":"message-89abcdef0123456789abcdef01234567.eml"}}
```

`name` matches `message-[0-9a-f]{32}.eml` and is a basename under the worker's
configured shared source root. No slash, traversal, URI or arbitrary path is
allowed. Its size/content are the `source` announced in `evaluate`, not a
second version of the message. The worker opens it read-only and may not
retain a reference after the exchange. The source remains available until
the complete response, including payload, has arrived.

The host retains cleanup ownership on **all** paths. It must retain its own
immutable source until assembly/signing/replay no longer need it. Production
must isolate writers and mount/access source files read-only for workers;
basename validation alone does not establish immutability, quotas or crash
cleanup. The reference fixture additionally checks regular-file type,
descriptor identity and exact size when opening a file.

## Final result

```json
{
  "version":2,"id":"0123456789abcdef0123456789abcdef","type":"result",
  "decision":"continue",
  "mutations":[],
  "patches":[{"start":90,"end":98,"length":9}],
  "payload_bytes":9
}
```

Exactly nine replacement bytes immediately follow this example's JSON frame.
The receiver validates the complete patch table before allocating/reading the
bounded payload. No proposal is exposed until the entire payload arrives.

- Decisions: `continue`, `accept`, `reject`, `tempfail`, `discard`. As in the
  current pipeline, `accept` continues later configured stages, not bypasses
  signing. Reject/tempfail/discard results must contain no edits or payload.
- `mutations` supports add/insert/change header, change sender, add/delete
  recipient and quarantine. Header values use base64. Body changes use patches.
  Pipeline semantic and negotiated-action validation are mandatory before any
  MTA replay.
- Patches are half-open `[start,end)` ranges in the **original full source**,
  not offsets into an incrementally edited message. They may include nested
  entity headers but may never touch the root header block: `start >=
  body_offset`. Root headers use metadata mutations.
- Starts are strictly increasing; intervals cannot overlap and must stay
  within `size`. Insertion (`start == end`, positive length) and deletion
  (positive source range, zero length) are supported. Empty no-op patches and
  multiple patches with the same start are refused. Adjacent ranges are legal.
- Replacement bytes are concatenated in patch order. Their summed lengths
  must exactly equal `payload_bytes`. Final patched-source size must stay in
  bounds. The pipeline additionally accounts for header mutations and enforces
  its ceiling after each mutation, conservatively even if later edits shrink.
- Body edits or payload before the source was offered are forbidden. A policy
  may request the source and still return no edits.

All result fields are required, including empty `mutations`, `patches`, and
`payload_bytes: 0`. No source inspection is required for metadata-only results.

## Verification

The Go transport and PHP SDK use the same [decision vectors](../contracts/vectors.json),
with fault injection for invalid frames and incomplete exchanges. SMTP
qualification exercises the supervised SDK, MIME patches, independent DKIM/S/MIME
verification and worker recovery. See the [README](../README.md#verification)
for the commands. These checks do not certify a deployment's capacity.
