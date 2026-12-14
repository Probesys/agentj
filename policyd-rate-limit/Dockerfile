FROM debian:bookworm-slim

ARG VERSION=1.2.1

RUN apt update
RUN apt install -y python3-pip python3-mysqldb python3-yaml python3-venv

EXPOSE 8552/tcp

RUN adduser --system --group --home /var/run/policyd-rate-limit policyd-rate-limit
RUN mkdir /opt/policyd-rate-limit && chown policyd-rate-limit:policyd-rate-limit /opt/policyd-rate-limit
WORKDIR /opt/policyd-rate-limit
USER policyd-rate-limit
COPY . .

RUN python3 setup.py sdist
RUN pip3 install policyd-rate-limit --break-system-packages --user \
	--no-cache-dir -U --force-reinstall --no-deps -f ./dist/policyd-rate-limit-${VERSION}.tar.gz
USER root
RUN ln -s ~policyd-rate-limit/.local/bin/policyd-rate-limit /usr/local/bin/

CMD policyd-rate-limit & while true ; do sleep 86400 ; policyd-rate-limit --clean ; done

USER policyd-rate-limit
WORKDIR /var/run/policyd-rate-limit
COPY policyd-rate-limit.yaml .config/policyd-rate-limit.yaml
COPY entrypoint.sh /entrypoint.sh
ENTRYPOINT ["/entrypoint.sh"]
