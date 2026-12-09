FROM python:3.13-slim
RUN apt-get update && apt-get install -y --no-install-recommends openssl \
    && rm -rf /var/lib/apt/lists/*
RUN pip install --no-cache-dir dkimpy==1.1.8 authres==1.2.0
COPY tests/postfix/smtp_sink.py /smtp_sink.py
USER 10001:10001
