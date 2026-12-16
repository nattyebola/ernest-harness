# FrankenPHP (Caddy + PHP 8.6) in worker mode, with built-in Mercure. Two targets:
# - dev (compose.override.yaml): the code is mounted from the host, the workers restart when it changes;
# - prod (compose.yaml): the code, its dependencies and its compiled assets in the image, APP_ENV=prod.
# Exact versions: a rebuild never brings a new FrankenPHP, PHP or Composer by surprise.
# The cost: security fixes no longer arrive on their own; check for new releases from time to time.
# Upgrading = read the release notes, change the tag, `docker compose build --pull`, `composer qa` (docs/operations.md).
FROM dunglas/frankenphp:1.14.1-php8.6.0 AS base

WORKDIR /app

# opcache is already provided by the image (pdo_sqlite too, unused).
# pdo_pgsql: the application's database (PostgreSQL).
# No APCu, on purpose: in worker mode the kernel stays loaded and cache.system is already
# read from OPcache; the Messenger worker runs in CLI (APCu off there); shared pools must span containers (Valkey).
# pcntl: messenger:consume catches SIGTERM (docker stop, restart, up -d, a host reboot) and stops after the message in
# progress, instead of being killed in the middle of a turn (compose.yaml, worker's stop_grace_period).
# gd and exif: a photo joined to a message is turned upright, reduced and re-encoded without its metadata (GPS) before
# it is kept and shown to the model (App\Attachment\PhotoReducer).
RUN install-php-extensions \
        exif \
        gd \
        intl \
        mbstring \
        pcntl \
        pdo_pgsql \
        zip

# redis (phpredis): the client of Valkey, where the shared cache pools and the locks live. Installed by PIE, PECL's
# replacement (PHP images no longer ship pecl), mounted for this step only; the sources it leaves in /config/pie are
# removed. After zip, which PIE needs to unpack the extension.
# Pinned to a release candidate: 6.3.0, the latest stable, does not compile against PHP 8.6 (debt D2).
RUN --mount=type=bind,from=ghcr.io/php/pie:1.6.4-bin,source=/pie,target=/usr/local/bin/pie \
    pie install --no-interaction phpredis/phpredis:6.4.0RC3 \
    && rm -rf /config/pie

COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer

# Same UID/GID as the host user: files written in the mounted var/ and workspace/ are not owned by root.
ARG UID=1000
ARG GID=1000
RUN groupadd -g ${GID} app 2>/dev/null || true \
    && useradd -m -u ${UID} -g ${GID} app 2>/dev/null || true \
    && chown -R ${UID}:${GID} /data /config

COPY frankenphp/Caddyfile /etc/frankenphp/Caddyfile

FROM base AS dev

USER app

FROM base AS prod

# APP_BUILD_DIR: the compiled container and what derives from the code only, warmed below and read-only afterwards,
# outside var/ (mounted from the host, compose.yaml). APP_CACHE_DIR: what is written while running (Twig, pools),
# per container, in /tmp: a new image never meets the cache of the previous one.
ENV APP_ENV=prod \
    APP_BUILD_DIR=/app/build \
    APP_CACHE_DIR=/tmp/symfony-cache

# PHP's production settings (no error shown to the browser, among others). The code never changes inside an image:
# OPcache need not look at the files again. OPcache sized as Symfony's performance guide advises: the image holds about
# 10,700 PHP files (vendor/, src/, the compiled container), above the defaults (128 MB, 8 MB of strings, 10,000 files);
# a full cache stops caching new scripts, silently.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'expose_php = Off' \
        'opcache.validate_timestamps = 0' \
        'opcache.memory_consumption = 256' \
        'opcache.interned_strings_buffer = 16' \
        'opcache.max_accelerated_files = 20000' \
        > "$PHP_INI_DIR/conf.d/zz-harness-prod.ini"

# Dependencies first: this layer is rebuilt only when composer.lock changes. Run by root, read by app: the
# application cannot change its own code.
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress --no-interaction

# The sources .dockerignore lets through (an allowlist: never .env.local, var/, vendor/, workspace/).
COPY . ./

# importmap:install fetches the JavaScript packages of importmap.php (assets/vendor/, not committed);
# asset-map:compile writes public/assets/, served by Caddy as static files.
# No .env.local here: the console reads .env's defaults (empty passwords, nothing connects); the real values come from
# .env.local when the containers run.
RUN composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console importmap:install \
    && php bin/console asset-map:compile \
    && php bin/console cache:warmup \
    && mkdir -p var workspace \
    && chown -R app:app var workspace /tmp/symfony-cache

USER app
