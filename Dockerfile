#  _  ___                 _
# | |/ (_)_ __ ___   __ _(_)
# | ' /| | '_ ` _ \ / _` | |
# | . \| | | | | | | (_| | |
# |_|\_\_|_| |_| |_|\__,_|_|
#
# Kimai images for:
# - Apache with PHP (kimai/kimai2:stable)
# - Development     (kimai/kimai2:dev)
# ---------------------------------------------------------------------
# For local testing by maintainer:
#
# docker build --no-cache -t kimai-local .
# docker run -d --name kimai-local-app kimai-local
# docker exec -ti kimai-local-app /bin/bash
# ---------------------------------------------------------------------
# Official PHP images: https://hub.docker.com/_/php/
# https://github.com/docker-library/docs/blob/master/php/README.md#supported-tags-and-respective-dockerfile-links
# Best practices: https://docs.docker.com/build/building/best-practices/
# ---------------------------------------------------------------------

ARG KIMAI="dev"
ARG TIMEZONE="Europe/Berlin"

###########################
# Shared tools
###########################

FROM composer:latest AS composer

###########################
# Runtime base
###########################

FROM php:8.5-apache AS runtime
ARG KIMAI
ARG TIMEZONE

RUN apt-get update && \
    apt-get install -y --no-install-recommends \
        supervisor \
        unzip \
        git \
        libicu76 \
        libldap-common \
        libzip5 \
        libxslt1.1 \
        libldap2-dev \
        libicu-dev \
        libzip-dev \
        libxslt1-dev \
        libpng16-16t64 \
        libpng-dev \
        libfreetype6 \
        libfreetype6-dev \
        libjpeg62-turbo \
        libjpeg62-turbo-dev \
        tzdata \
        tzdata-legacy \
        unzip && \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd \
    && docker-php-ext-install -j$(nproc) intl \
    && docker-php-ext-configure ldap \
    && docker-php-ext-install -j$(nproc) ldap \
    && docker-php-ext-install -j$(nproc) pdo_mysql \
    && docker-php-ext-install -j$(nproc) zip \
    && docker-php-ext-install -j$(nproc) xsl \
    && apt-get remove -y \
        libldap2-dev \
        libicu-dev \
        libzip-dev \
        libxslt1-dev \
        libpng-dev \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
    && apt-get autoremove -y \
    && rm -rf /var/lib/apt/lists/* \
    && ln -snf /usr/share/zoneinfo/${TIMEZONE} /etc/localtime && echo ${TIMEZONE} > /etc/timezone \
    && echo "Listen 8001" > /etc/apache2/ports.conf \
    && a2enmod rewrite

# ICU timezone data
# ICU (used by IntlDateFormatter) ships its own copy of the timezone database, which usually differs from the one
# bundled with PHP. Different rules lead to wrong formatted dates (e.g. Africa/Cairo DST), so we load the ICU timezone
# data of the same release as PHP's at runtime (PHP "2026.5" = tzdata "2026e"):
# https://unicode-org.github.io/icu/userguide/datetime/timezone/#icu4c-tz-update-with-drop-in-res-files-icu-54-and-newer
# Files are taken from https://github.com/unicode-org/icu-data/tree/main/tzdata/icunew
# The "44/le" files work for all little-endian platforms (linux/amd64 and linux/arm64).
# The build fails if the release is not available or if ICU does not use the downloaded files.
ENV ICU_TIMEZONE_FILES_DIR=/usr/local/share/icu/tzdata
RUN ICU_TZDATA=$(php -r 'if (preg_match("/^(\d{4})\.(\d{1,2})$/", timezone_version_get(), $m) !== 1 || (int) $m[2] < 1 || (int) $m[2] > 26) { fwrite(STDERR, "Unsupported PHP timezone version " . timezone_version_get() . PHP_EOL); exit(1); } echo $m[1] . chr(96 + (int) $m[2]);') && \
    echo "Using ICU timezone data ${ICU_TZDATA}" && \
    mkdir -p ${ICU_TIMEZONE_FILES_DIR} && \
    for file in metaZones timezoneTypes windowsZones zoneinfo64; do \
        curl -fsSL -o "${ICU_TIMEZONE_FILES_DIR}/${file}.res" "https://raw.githubusercontent.com/unicode-org/icu-data/main/tzdata/icunew/${ICU_TZDATA}/44/le/${file}.res" || exit 1; \
    done && \
    php -r 'if (IntlTimeZone::getTZDataVersion() !== $argv[1]) { fwrite(STDERR, "ICU timezone data " . IntlTimeZone::getTZDataVersion() . " does not match " . $argv[1] . PHP_EOL); exit(1); }' "${ICU_TZDATA}"

COPY .docker/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY .docker/dbtest.php /dbtest.php
COPY .docker/entrypoint.sh /entrypoint.sh
COPY .docker/supervisord.conf /etc/supervisor/supervisord.conf
COPY --from=composer /usr/bin/composer /usr/bin/composer

EXPOSE 8001

HEALTHCHECK --interval=20s --timeout=10s --retries=3 \
    CMD curl -f http://127.0.0.1:8001 || exit 1

LABEL org.opencontainers.image.title="Kimai" \
      org.opencontainers.image.description="Kimai is a time-tracking application." \
      org.opencontainers.image.authors="Kimai Community" \
      org.opencontainers.image.url="https://www.kimai.org/" \
      org.opencontainers.image.documentation="https://www.kimai.org/documentation/" \
      org.opencontainers.image.source="https://github.com/kimai/kimai" \
      org.opencontainers.image.version="${KIMAI}" \
      org.opencontainers.image.vendor="Kevin Papst" \
      org.opencontainers.image.licenses="AGPL-3.0"

# APP_SECRET is intentionally not set here. The entrypoint resolves it (user-provided
# via -e APP_SECRET=... wins; otherwise a unique value is generated and persisted to
# the var/data volume and mirrored into .env.local). Setting it as a Dockerfile ENV
# would create a real env var that always wins over .env*, breaking `docker exec`
# console invocations.
# The default container name for nginx is nginx
ENV KIMAI=${KIMAI} \
    TIMEZONE=${TIMEZONE} \
    DATABASE_URL="mysql://kimai:kimai@127.0.0.1:3306/kimai?charset=utf8mb4&serverVersion=10.6.27-MariaDB" \
    TRUSTED_PROXIES=127.0.0.1 \
    MAILER_FROM=kimai@example.com \
    MAILER_URL=null://localhost \
    ADMINPASS= \
    ADMINMAIL= \
    USER_ID= \
    GROUP_ID= \
    COMPOSER_HOME=/tmp/composer \
    COMPOSER_MEMORY_LIMIT=-1 \
    COMPOSER_ALLOW_SUPERUSER=1

ENTRYPOINT [ "/entrypoint.sh" ]
CMD [ "/usr/sbin/apache2", "-D", "FOREGROUND" ]

###########################
# Development build
###########################

FROM runtime AS dev

COPY --chown=www-data:www-data . /opt/kimai
COPY .docker/monolog.yaml /assets/monolog.yaml
COPY .docker/php.ini-development /usr/local/etc/php/conf.d/kimai.ini

RUN cp /usr/local/etc/php/php.ini-development /usr/local/etc/php/php.ini && \
    composer --no-ansi install --working-dir=/opt/kimai --optimize-autoloader && \
    composer --no-ansi require --working-dir=/opt/kimai laminas/laminas-ldap && \
    rm -rf /tmp/composer && \
    mkdir -p /opt/kimai/var/log && chmod 777 /opt/kimai/var/log && \
    /opt/kimai/bin/console kimai:version | awk '{print $2}' > /opt/kimai/version.txt && \
    rm -rf /opt/kimai/var/cache/*

ENV APP_ENV=dev \
    DATABASE_URL=

###########################
# Production build (default)
###########################

FROM runtime AS prod

COPY --chown=www-data:www-data . /opt/kimai
COPY .docker/monolog.yaml /assets/monolog.yaml
COPY .docker/php.ini-production /usr/local/etc/php/conf.d/kimai.ini

RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini && \
    composer --no-ansi install --working-dir=/opt/kimai --no-dev --optimize-autoloader && \
    composer --no-ansi require --update-no-dev --working-dir=/opt/kimai laminas/laminas-ldap && \
    composer --no-ansi clearcache && \
    rm -rf /tmp/composer && \
    mkdir -p /opt/kimai/var/log && chmod 777 /opt/kimai/var/log && \
    /opt/kimai/bin/console kimai:version | awk '{print $2}' > /opt/kimai/version.txt && \
    rm -rf /opt/kimai/var/cache/*

ENV APP_ENV=prod \
    DATABASE_URL=
