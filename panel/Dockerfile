FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS web
WORKDIR /source
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY vite.config.ts tsconfig.json ./
COPY frontend ./frontend
COPY resources/views/portal ./resources/views/portal
COPY resources/views/components/portal ./resources/views/components/portal
RUN npm run build

FROM phpswoole/swoole:6.3-php8.4-alpine@sha256:ff29a6f4252d43589dad7dcd69fd9200bf23badd4708ed5cc34f6f666420b84a AS legacy

COPY --from=mlocati/php-extension-installer:latest@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de /usr/bin/install-php-extensions /usr/local/bin/

# Install PHP extensions one by one with lower optimization level for ARM64 compatibility
RUN CFLAGS="-O0" install-php-extensions pcntl && \
    CFLAGS="-O0 -g0" install-php-extensions bcmath && \
    install-php-extensions iconv && \
    install-php-extensions gd pdo_mysql && \
    php -r 'exit(function_exists("imagepng") && extension_loaded("openssl") && in_array("mysql", PDO::getAvailableDrivers(), true) ? 0 : 1);' && \
    install-php-extensions zip && \
    install-php-extensions redis && \
    php --ri session >/dev/null && php --ri swoole >/dev/null && \
    apk --no-cache add shadow sqlite mysql-client mysql-dev mariadb-connector-c git patch supervisor redis && \
    addgroup -S -g 1000 www && adduser -S -G www -u 1000 www && \
    (getent group redis || addgroup -S redis) && \
    (getent passwd redis || adduser -S -G redis -H -h /data redis) && \
    addgroup www redis

WORKDIR /www

COPY .docker /

# Package the same source and configuration revision that the release job checked out.
COPY . /www/
COPY --from=web /source/public/build /www/public/build

COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

RUN mkdir -p /data storage/app/public storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs/supervisor storage/theme bootstrap/cache public/theme public/plugins \
    && composer install --no-cache --no-dev \
    && composer check-platform-reqs --no-dev \
    && php artisan storage:link \
    && cp -r plugins/ /opt/default-plugins/ \
    && chown -R www:www storage bootstrap/cache public/theme public/plugins \
    && chown redis:redis /data \
    && chmod 750 /data

ENV ENABLE_WEB=true \
    ENABLE_HORIZON=true \
    ENABLE_SCHEDULER=true \
    ENABLE_REDIS=false \
    ENABLE_WS_SERVER=false

EXPOSE 7001
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]

# Default deployment runs web, queue and scheduler workers as www and uses external Redis.
FROM legacy AS panel
ARG VASMAX_PRODUCT_VERSION
ARG VASMAX_PANEL_REVISION
ENV VASMAX_PRODUCT_VERSION=${VASMAX_PRODUCT_VERSION} \
    VASMAX_PANEL_REVISION=${VASMAX_PANEL_REVISION}
COPY .docker/supervisor/supervisord-nonroot.conf /etc/supervisor/conf.d/supervisord.conf
USER www
