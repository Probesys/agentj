FROM debian:bookworm-slim
ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update && apt-get install -y --no-install-recommends amavisd-new \
    && rm -rf /var/lib/apt/lists/*
COPY tests/smtp-chain/amavis.conf /etc/amavis-chain.conf
RUN mkdir -p /var/lib/amavis/tmp /var/lib/amavis/db /run/amavis \
    && chown -R amavis:amavis /var/lib/amavis /run/amavis
ENTRYPOINT ["/usr/sbin/amavisd", "-c", "/etc/amavis-chain.conf", "foreground"]
