# Mailguard

Mailguard is a Go milter for AgentJ. Postfix calls it after OpenDKIM on the incoming SMTP service, before forwarding the message to Amavis. In passthrough mode, Mailguard accepts the message without requesting its headers or body or modifying it. Postfix continues delivery if Mailguard is unavailable.

## Configuration

The container reads `/etc/mailguard.yaml` by default. Use `-config <path>` to select another configuration file. The [default file](mailguard.yaml) contains one listener:

```yaml
listeners:
  before_amavis:
    listen: "tcp::8892"
```

`listeners` maps names to listener settings and must contain at least one entry. Each listener requires a `listen` address in `tcp:<host>:<port>` form. Omitting the host binds to all interfaces. The listener name identifies it in logs; Postfix uses the host and port configured in `smtpd_milters` to connect.

## Tests

From the repository root, run `make test-mailguard`. Use `make test-mailguard NO_DOCKER=1` to run the tests with your local Go toolchain.
