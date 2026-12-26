# Cacti runtime image for the e2e harness. The repo is baked into the image.

# Keep the PHP_VERSION matrix while pinning each selectable runtime.
# Add a pinned stage before introducing another runtime.
ARG PHP_VERSION=8.4
FROM ghcr.io/kadupulhq/kadupul-mirrors/php:8.1-apache@sha256:72f0c0134922985022d55a39b0390d35dc7a10e961aa6c44fa35b4c3102f4268 AS php-8.1
LABEL org.kadupul.behavior.php-base="ghcr.io/kadupulhq/kadupul-mirrors/php:8.1-apache@sha256:72f0c0134922985022d55a39b0390d35dc7a10e961aa6c44fa35b4c3102f4268"

FROM ghcr.io/kadupulhq/kadupul-mirrors/php:8.2-apache@sha256:2029ac2c39fab54d7d8abe6c9108068b8593de1e8cede79ce00d15f7aa895e37 AS php-8.2
LABEL org.kadupul.behavior.php-base="ghcr.io/kadupulhq/kadupul-mirrors/php:8.2-apache@sha256:2029ac2c39fab54d7d8abe6c9108068b8593de1e8cede79ce00d15f7aa895e37"

FROM ghcr.io/kadupulhq/kadupul-mirrors/php:8.3-apache@sha256:7a33fa6c555763fa384c727ab7377c4807f628daec0660eda705957a905f707f AS php-8.3
LABEL org.kadupul.behavior.php-base="ghcr.io/kadupulhq/kadupul-mirrors/php:8.3-apache@sha256:7a33fa6c555763fa384c727ab7377c4807f628daec0660eda705957a905f707f"

FROM ghcr.io/kadupulhq/kadupul-mirrors/php:8.4-apache@sha256:901b0dbcd2419cc9cd307ea05e57403449ce722ccd5b32335da6e8d39f2b1ee0 AS php-8.4
LABEL org.kadupul.behavior.php-base="ghcr.io/kadupulhq/kadupul-mirrors/php:8.4-apache@sha256:901b0dbcd2419cc9cd307ea05e57403449ce722ccd5b32335da6e8d39f2b1ee0"

FROM ghcr.io/kadupulhq/kadupul-mirrors/node:26.10.0-bookworm-slim@sha256:3ffc19ea878019d9e9ae8971732ad4a03cda44f167107173174b60ed7c65bed3 AS assets
WORKDIR /app
COPY package.json package-lock.json tsconfig.json ./
COPY tools/dependencies ./tools/dependencies
COPY frontend ./frontend
COPY include/js/jquery.tablesorter.pager.source.js ./include/js/jquery.tablesorter.pager.source.js
COPY include/themes/midwinter ./include/themes/midwinter
RUN npm ci --ignore-scripts --no-audit --no-fund && node tools/dependencies/build.mjs

FROM php-${PHP_VERSION} AS runtime

ENV DEBIAN_FRONTEND=noninteractive

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS \
        rrdtool \
        snmp \
        snmpd \
        libsnmp-dev \
        default-mysql-client \
        openssl \
        ca-certificates \
        curl \
        git \
        unzip \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        libldap2-dev \
        libgmp-dev \
        libicu-dev \
        libonig-dev \
        libxml2-dev \
        libzip-dev \
        zlib1g-dev \
 && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" \
        gd \
        mysqli \
        pcntl \
        pdo_mysql \
        snmp \
        sockets \
        gmp \
        ldap \
        intl \
        mbstring

ARG POLLER_COVERAGE=0
RUN if [ "$POLLER_COVERAGE" = 1 ]; then \
        pecl install pcov-1.0.12 && docker-php-ext-enable pcov; \
    fi

RUN a2enmod rewrite ssl headers

RUN { \
        echo 'date.timezone = UTC'; \
        echo 'memory_limit = 512M'; \
        echo 'max_execution_time = 60'; \
        echo 'post_max_size = 32M'; \
        echo 'upload_max_filesize = 32M'; \
        # poller.php forks worker processes, and a -d flag on the parent does
        # not reach them, so diagnostics raised in a child went unrecorded while
        # the capture claimed to characterize PHP diagnostics. Setting it here
        # covers every interpreter in the container, children included.
        echo 'auto_prepend_file = /harness/errors.php'; \
    } > /usr/local/etc/php/conf.d/cacti.ini

# cli/install_cacti.php calls parse_ini_file(php_ini_loaded_file()); the official
# php image ships php.ini-{production,development} but does not symlink either
# into place, so the CLI loads no main ini and the call gets an empty path.
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini

RUN mkdir -p /var/cacti-state \
 && chown -R www-data:www-data /var/cacti-state

# Bake the application into the image so the harness owns the file system.
# The bind-mount approach used previously meant the host's
# include/config.php (whatever the developer had) clobbered our
# container-friendly config, killing every protected request.
COPY --chown=www-data:www-data . /var/www/html
COPY --from=ghcr.io/kadupulhq/kadupul-mirrors/composer@sha256:d8f6343d3fae98107426bc49163ccad46ef85aabd4a27d80a74401fab4aba332 /usr/bin/composer /usr/local/bin/composer
RUN php -d auto_prepend_file= /usr/local/bin/composer install --working-dir=/var/www/html --no-dev --no-interaction --no-progress --prefer-dist --no-scripts \
 && php -d auto_prepend_file= /var/www/html/tools/dependencies/install-legacy.php
COPY --from=assets /app/include/js /var/www/html/include/js
COPY --from=assets /app/include/fa /var/www/html/include/fa
COPY --from=assets /app/include/themes/midwinter /var/www/html/include/themes/midwinter
COPY --from=assets /app/include/vendor/flag-icons /var/www/html/include/vendor/flag-icons
# entry_point_authorization.py writes its vendor canaries here as www-data.
RUN rm -f /var/www/html/include/config.php \
 && install -d -o www-data -g www-data /var/www/html/include/vendor/entry-canary

# Inline entrypoint. When ROLE=poller, generate a self-signed cert and switch Apache
# to HTTPS on 443. Otherwise serve plain HTTP on 80.
RUN cat > /usr/local/bin/cacti-entrypoint.sh <<'EOS' && chmod +x /usr/local/bin/cacti-entrypoint.sh
#!/usr/bin/env bash
set -euo pipefail

ROLE="${ROLE:-master}"

if [ "$ROLE" = "poller" ]; then
    if [ ! -f /etc/ssl/private/poller.crt ]; then
        mkdir -p /etc/ssl/private
        openssl req -x509 -nodes -newkey rsa:2048 -days 30 \
            -subj "/CN=cacti-poller" \
            -addext "subjectAltName=DNS:cacti-poller,DNS:localhost,IP:127.0.0.1" \
            -keyout /etc/ssl/private/poller.key \
            -out /etc/ssl/private/poller.crt
        chmod 600 /etc/ssl/private/poller.key
    fi
    cat > /etc/apache2/sites-available/cacti-ssl.conf <<'CONF'
<VirtualHost *:443>
    DocumentRoot /var/www/html
    SSLEngine on
    SSLCertificateFile /etc/ssl/private/poller.crt
    SSLCertificateKeyFile /etc/ssl/private/poller.key
    <Directory /var/www/html>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
CONF
    a2dissite 000-default >/dev/null 2>&1 || true
    a2ensite cacti-ssl >/dev/null
    sed -i 's/^Listen 80$/# Listen 80 (disabled in poller role)/' /etc/apache2/ports.conf
fi

# Make sure include/config.php exists with the right DB pointer. We don't overwrite
# an existing one (setup.sh may have customised it).
if [ ! -f /var/www/html/include/config.php ] && [ -f /var/www/html/include/config.php.dist ]; then
    cp /var/www/html/include/config.php.dist /var/www/html/include/config.php
    sed -i \
        -e "s/\\\$database_hostname *=.*/\$database_hostname = '${DB_HOST:-cacti-db}';/" \
        -e "s/\\\$database_default *=.*/\$database_default  = '${DB_NAME:-cacti}';/" \
        -e "s/\\\$database_username *=.*/\$database_username = '${DB_USER:-cactiuser}';/" \
        -e "s/\\\$database_password *=.*/\$database_password = '${DB_PASS:-cactiuser}';/" \
        -e "s|\\\$url_path *=.*|\$url_path = '/';|" \
        /var/www/html/include/config.php
    chown www-data:www-data /var/www/html/include/config.php
fi

exec "$@"
EOS

EXPOSE 80 443

ENTRYPOINT ["/usr/local/bin/cacti-entrypoint.sh"]
CMD ["apache2-foreground"]

# .dockerignore keeps cache/, log/ and rra/ out of the build context, so the
# cache subdirectories the installer checks for writability arrive empty. Recreate
# them here rather than relaxing the installer's check.
# Record every rrdtool invocation. Graph and update behaviour is a contract
# about the arguments Cacti builds, not about the bytes rrdtool returns, so the
# harness asserts argv. RRD_FAIL lets a scenario make the tool fail on demand.
RUN mv /usr/bin/rrdtool /usr/bin/rrdtool.real \
 && cat > /usr/bin/rrdtool <<'SHIM' && chmod +x /usr/bin/rrdtool
#!/bin/sh
# Cacti drives rrdtool in pipe mode ("rrdtool -"), so the real update and graph
# commands arrive on stdin, not in argv. Record both or the log says only "-".
if [ -n "${RRD_FAIL:-}" ] || [ -f /artifacts/rrd-fail ]; then
    # Only the first failing process crashes, closing stdin before Cacti's
    # first write so the broken pipe is always seen on that write. Later
    # processes read their input before failing; exiting early would race
    # each write against process exit and vary the crash-retry count.
    if (set -C; : > /artifacts/rrd-fail-crashed) 2>/dev/null; then
        exec 0<&-
        crashed=1
    fi
    printf 'ARGV %s\n' "$*" >> /artifacts/rrd-argv.log 2>/dev/null || true
    echo "ERROR: injected rrdtool failure" >&2
    [ -n "${crashed:-}" ] || cat > /dev/null
    exit 1
fi
printf 'ARGV %s\n' "$*" >> /artifacts/rrd-argv.log 2>/dev/null || true
if [ "$1" = "-" ]; then
    tee -a /artifacts/rrd-stdin.log | /usr/bin/rrdtool.real "$@"
    exit $?
fi
exec /usr/bin/rrdtool.real "$@"
SHIM

# Symfony creates its first cache before the installer refresh. The lock parent
# must already be private when the console boots as the web user.
RUN install -d -o www-data -g www-data -m 0750 /var/www/html/var/cache

RUN mkdir -p /var/www/html/log /var/www/html/rra /var/www/html/var /artifacts \
        /var/www/html/cache/boost \
        /var/www/html/cache/mibcache \
        /var/www/html/cache/realtime \
        /var/www/html/cache/spikekill \
 && chown -R www-data:www-data /var/www/html/log /var/www/html/rra /var/www/html/cache /var/www/html/var /artifacts
