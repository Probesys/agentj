FROM php:8.4-cli AS base
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install mbstring pcntl \
    && pecl install mailparse-3.1.8 && docker-php-ext-enable mailparse \
    && rm -rf /var/lib/apt/lists/*
COPY milter/milter-kit-php/config/php.ini /usr/local/etc/php/conf.d/milter-kit.ini
COPY milter/milter-kit-php/autoload.php /sdk/
COPY milter/milter-kit-php/bin/ /sdk/bin/
COPY milter/milter-kit-php/src/ /sdk/src/
COPY LICENSE /usr/share/licenses/milter-kit-php/LICENSE
LABEL org.opencontainers.image.licenses="AGPL-3.0-only"
WORKDIR /sdk
FROM base AS runtime
ENTRYPOINT ["php", "/sdk/bin/worker.php"]
CMD []

FROM base AS test
RUN apt-get update && apt-get install -y --no-install-recommends python3 \
    && rm -rf /var/lib/apt/lists/*
COPY milter/milter-kit-php/tests/ /sdk/tests/
COPY milter/milter-kit-go/contracts/vectors.json /milter-kit-go/contracts/vectors.json
ENTRYPOINT ["python3", "/sdk/tests/supervisor.py"]

FROM runtime AS final
