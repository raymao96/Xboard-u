FROM --platform=$BUILDPLATFORM node:22-alpine AS admin-builder

WORKDIR /admin-frontend

COPY admin-frontend/package.json admin-frontend/package-lock.json ./
RUN npm ci

COPY admin-frontend/ ./
RUN npm run build -- --outDir /admin-dist --emptyOutDir

FROM --platform=$BUILDPLATFORM node:22-alpine AS user-builder

WORKDIR /user-frontend

COPY user-frontend/package.json user-frontend/package-lock.json ./
RUN npm ci

COPY user-frontend/ ./
RUN npm run build -- --outDir /user-dist --emptyOutDir

FROM phpswoole/swoole:php8.2-alpine AS runtime

RUN php -r 'if (version_compare(PHP_VERSION, "8.2.35", "<")) { \
    fwrite(STDERR, "PHP >= 8.2.35 is required for security fixes; found " . PHP_VERSION . "\n"); exit(1); \
}'

COPY --from=mlocati/php-extension-installer:2.12.3 /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer

# Install these extensions separately to preserve the ARM64 compiler workarounds.
RUN CFLAGS="-O0" install-php-extensions pcntl && \
    CFLAGS="-O0 -g0" install-php-extensions bcmath

RUN IPE_PROCESSOR_COUNT=2 install-php-extensions zip

# Keep Redis independent of Alpine's package version to preserve RDB 14 compatibility.
COPY --from=redis:8-alpine /usr/local/bin/redis-* /usr/local/bin/

RUN apk --no-cache add \
        shadow \
        sqlite \
        mysql-client \
        mysql-dev \
        mariadb-connector-c \
        git \
        patch \
        supervisor \
        libssl3 \
        libcrypto3 \
        caddy && \
    redis-server --version && \
    redis-cli --version && \
    addgroup -S -g 1000 www && \
    adduser -S -G www -u 1000 www && \
    (getent group redis || addgroup -S redis) && \
    (getent passwd redis || adduser -S -G redis -H -h /data redis) && \
    php -r 'foreach (["swoole", "pcntl", "posix", "bcmath", "pdo_mysql", "pdo_sqlite", "sockets", "zip", "igbinary", "redis"] as $extension) { \
        if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: {$extension}\n"); exit(1); } \
    }'

FROM runtime AS app

WORKDIR /www

COPY .docker /

# Build the checked-out fork, replacing public/assets/admin and theme/Xboard/assets with the open-source builds.
COPY . /www
RUN rm -rf /www/public/assets/admin /www/theme/Xboard/assets /www/public/theme/Xboard
COPY --from=admin-builder /admin-dist /www/public/assets/admin
COPY --from=user-builder /user-dist /www/theme/Xboard/assets
RUN test -s public/assets/admin/index.html && test -s public/assets/admin/manifest.json \
    && test -s theme/Xboard/assets/index.html && test -s theme/Xboard/assets/manifest.json

COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY .docker/caddy/Caddyfile /etc/caddy/Caddyfile
COPY .docker/php/zz-xboard.ini /usr/local/etc/php/conf.d/zz-xboard.ini

RUN mkdir -p bootstrap/cache storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && composer install --no-cache --no-dev --no-security-blocking \
    && php artisan storage:link \
    && chown -R www:www /www \
    && chmod -R 775 /www \
    && mkdir -p /data \
    && chown redis:redis /data

ARG APP_VERSION=v2.5.2
ARG APP_COMMIT=
RUN APP_VERSION="$APP_VERSION" APP_COMMIT="$APP_COMMIT" php -r \
    '$meta = ["version" => trim((string) getenv("APP_VERSION")), "commit" => trim((string) getenv("APP_COMMIT"))]; file_put_contents("/www/.build-meta.json", json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");' \
    && chown www:www /www/.build-meta.json \
    && chmod 644 /www/.build-meta.json

ENV ENABLE_WEB=true \
    ENABLE_HORIZON=true \
    ENABLE_REDIS=true \
    ENABLE_WS_SERVER=true \
    ENABLE_CADDY=true

EXPOSE 7001
COPY .docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
ENTRYPOINT ["/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
