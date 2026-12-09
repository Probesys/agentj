FROM debian:trixie-slim

RUN groupadd -g 997 amavis && \
    useradd -u 997 -g amavis -d /var/lib/amavis -s /bin/sh -c "AMaViS system user" amavis

RUN --mount=type=cache,id=apt-cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,id=apt-lib,target=/var/lib/apt,sharing=locked \
    --mount=type=cache,id=debconf,target=/var/cache/debconf,sharing=locked \
    apt-get update -q --fix-missing && \
    apt-get -y install --no-install-recommends \
    amavisd-new \
    lhasa \
    libdbi-perl \
    libjson-perl \
    liblwp-protocol-https-perl \
    libwww-perl \
    lzop \
    nomarch \
    p7zip \
    rpm \
    spamassassin \
    gnupg \
    libmail-spf-perl \
    libencode-detect-perl \
    libio-socket-ssl-perl \
    libnet-patricia-perl \
    libdbd-mysql-perl \
    pyzor \
    razor \
    supervisor \
    tzdata \
    iproute2 \
    cron \
    patch


COPY amavisd.patch /root/amavisd.patch
RUN cd /usr/share/perl5/Amavis && patch -p1 < /root/amavisd.patch

COPY conf/spamassassin/local.cf /etc/mail/spamassassin/local.cf
COPY conf/spamassassin/authres/ /opt/agentj-authres/
RUN /usr/bin/sa-update

COPY conf/supervisor/supervisord.conf /etc/supervisord.conf
COPY conf/amavis/*.conf /etc/
COPY conf/cron/agentj-amavis /etc/cron.d/agentj-amavis
COPY sa-learn.sh /sa-learn.sh
COPY entrypoint.sh /entrypoint.sh
COPY healthcheck.sh /healthcheck.sh

EXPOSE 10024/tcp

CMD [ "supervisord", "-c", "/etc/supervisord.conf" ]
ENTRYPOINT [ "/entrypoint.sh" ]
HEALTHCHECK --start-period=60s CMD [ "/healthcheck.sh" ]
