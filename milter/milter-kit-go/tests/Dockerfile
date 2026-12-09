FROM golang:1.25

RUN apt-get update && apt-get install -y --no-install-recommends php-cli php-mailparse python3-dkim python3-authres \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /workspace
