# Mailguard

Mailguard is a Go milter for AgentJ. Postfix calls it after OpenDKIM on the incoming SMTP service, before forwarding the message to Amavis. The `authentication` pipeline takes the local DKIM verdict from OpenDKIM, checks SPF and DMARC, and adds an `Authentication-Results` header. Postfix continues delivery if Mailguard is unavailable.

On a DMARC failure, Mailguard includes `policy.dmarc` when it can determine the policy for the From domain.

Inbound SpamAssassin uses the local header for SPF, the general DKIM verdict and DMARC. Additional DKIM checks, such as author signatures, still use the original signatures. When the Mailguard result is unavailable, SPF and DKIM use their native checks. A native DMARC check requires `Mail::DMARC::PurePerl`, which is not installed in the default Amavis image.

## Configuration

The container reads `/etc/mailguard.yaml` by default. Use `-config <path>` to select another configuration file. The [default file](mailguard.yaml) contains one listener:

```yaml
listeners:
  before_amavis:
    listen: "tcp::8892"
    pipeline: [authentication]
```

`listeners` maps names to listener settings and must contain at least one entry. Each listener requires a `listen` address in `tcp:<host>:<port>` form. Omitting the host binds to all interfaces. The listener name identifies it in logs; Postfix uses the host and port configured in `smtpd_milters` to connect.

Use `pipeline: [authentication]` to enable authentication on a listener. With an empty or omitted `pipeline`, Mailguard accepts the message without requesting its headers or body or modifying it.

`AUTHSERV_DOMAIN` sets the hostname suffix shared by the OpenDKIM and Mailguard authentication service identifiers. It defaults to `DOMAIN`. Set a distinct value for each installation if several installations share the same `DOMAIN`.

## Tests

From the repository root, run `make test-mailguard`. Use `make test-mailguard NO_DOCKER=1` to run the tests with your local Go toolchain.
