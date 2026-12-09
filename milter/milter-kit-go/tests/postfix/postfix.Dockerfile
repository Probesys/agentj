FROM debian:bookworm-slim
ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update && apt-get install -y --no-install-recommends postfix ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY tests/postfix/postfix.sh /postfix.sh
COPY tests/smtp-chain/peer-ip.sh /peer-ip.sh
ENTRYPOINT ["sh", "/postfix.sh"]
