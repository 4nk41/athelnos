# syntax=docker/dockerfile:1
#
# The AthelnOS panel, for running on your own server (self-hosted). One
# image runs every part: the web server (FrankenPHP, which is Caddy with
# PHP built in, so HTTPS certificates come on their own), the queue
# worker, the scheduler and the gateway the daemons connect to. Which one
# a container is comes from its command (see entrypoint.sh); compose.yaml
# runs one of each, with PostgreSQL 16 and Redis.
#
# Built with Buildx from the monorepo root: the panel context is panel/
# and the daemon is a clean export of the tracked daemon/ subtree as the
# required named build context "daemon":
#
#   daemon_tree="$(mktemp -d)"
#   git archive HEAD:daemon | tar -x -C "$daemon_tree"
#   docker buildx build --load \
#     --build-context daemon="$daemon_tree" \
#     --build-arg APP_URL=https://panel.example.com \
#     --build-arg APP_DOMAIN=panel.example.com \
#     -f panel/docker/self-hosted/Dockerfile \
#     -t athelnos/panel:dev panel
#   rm -rf "$daemon_tree"
#
# The gateway stage has no Git clone and no image fallback: without the
# daemon context the build fails. docs/self-hosting.md has the long
# version, including the old invocations that no longer work.
#
# Build the checked-in panel from its lockfile without commercial
# dependencies or upstream Composer credentials.
#
# Every image below is pinned to the digest its tag pointed to, so a tag
# that's moved upstream can't change what gets built. Dependabot raises a
# pull request when a tag moves (.github/dependabot.yml).

FROM composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS node

# Buildx can replace this stage with the named local build context. Without
# it, COPY fails against an empty stage instead of looking up a registry image.
FROM scratch AS daemon

# The gateway (athelnos-gateway), compiled from the daemon source supplied
# as the required "daemon" build context. The context must be a clean
# export (see docs/self-hosting.md); only the workspace manifests and
# source crates are copied, so .git, target/, docs, CI and local files
# never enter the build.
FROM rust:1-bookworm@sha256:ade39a710ef85f3506cffcfec3e8a24ba090badef1dff2fb798f71d878833fea AS gateway
ARG DAEMON_VERSION=local
ARG DAEMON_CHANNEL=dev
WORKDIR /src
COPY --from=daemon Cargo.toml Cargo.lock ./
COPY --from=daemon crates ./crates
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    ATHELNOS_VERSION="${DAEMON_VERSION}" ATHELNOS_CHANNEL="${DAEMON_CHANNEL}" \
    cargo build --release --locked -p athelnos-gateway \
    && cp target/release/athelnos-gateway /usr/local/bin/athelnos-gateway

# PHP with the extensions the panel uses.
FROM dunglas/frankenphp:1-php8.4-bookworm@sha256:c5f78847952eddfc79cb9bad26068f0a8c10fa2064e87e3fd301c07689b8c22e AS php
RUN install-php-extensions bcmath exif gd intl opcache pcntl pdo_pgsql redis sockets zip \
    && apt-get update \
    && apt-get install -y --no-install-recommends git openssh-client ca-certificates curl libcap2-bin \
    && rm -rf /var/lib/apt/lists/*

# Composer and Node build the app: vendor/ and public/build.
FROM php AS build
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1
WORKDIR /app

# The address the generated route helpers are built for. Both default to
# a reserved, non-resolving name; pass the panel's public address for a
# release you will run on a real domain.
ARG APP_URL=https://athelnos.invalid
ARG APP_DOMAIN=athelnos.invalid

# The packages first, so code changes don't install them again.
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY package.json package-lock.json .npmrc ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit --no-fund

COPY . .
# The daemon's docs beside the panel's, for the in-app docs pages.
COPY --from=daemon docs /app/docs/daemon
# Never a developer's .env, build or caches from the context, nor what a
# local build copied into public/ from a package (each folder's .gitignore
# from vite.config.ts lists them), like a package's install.sh and
# robots.txt: without them, /install.sh is the panel's own, pointing at
# this install (DaemonInstallScriptController), and /robots.txt the
# panel's. The route helpers are written for APP_URL/APP_DOMAIN (the
# reserved defaults above; pass your public address when you build);
# workspace links are paths, whatever the domain.
RUN rm -rf .env public/build public/hot bootstrap/cache/*.php \
    && for ignore in $(grep -rlx --include=.gitignore '# From a private package: vite.config.ts copies these in.' public); do \
        [ -f "$ignore" ] || continue; \
        dir=$(dirname "$ignore"); \
        if grep -qx '\*' "$ignore"; then rm -rf "$dir"; \
        else sed -n 's#^/##p' "$ignore" | while read -r file; do rm -rf "${dir:?}/$file"; done; fi; \
    done \
    && mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-scripts \
    && php artisan package:discover --ansi \
    && APP_URL="${APP_URL}" APP_DOMAIN="${APP_DOMAIN}" npm run build \
    && rm -rf node_modules tests storage/logs/* storage/framework/views/*

# What runs.
FROM php AS panel
ARG ATHELNOS_VERSION=dev
ARG DAEMON_VERSION=local
LABEL com.athelnos.gateway.version="${DAEMON_VERSION}" \
      com.athelnos.gateway.revision="${DAEMON_VERSION}"
COPY --from=gateway /usr/local/bin/athelnos-gateway /usr/local/bin/athelnos-gateway
COPY --from=build /app /app
COPY docker/self-hosted/Caddyfile /etc/caddy/Caddyfile
COPY docker/self-hosted/php.ini /usr/local/etc/php/conf.d/zz-athelnos.ini
COPY docker/self-hosted/entrypoint.sh /usr/local/bin/athelnos-entrypoint

# Everything runs as one unprivileged user; the web server may still bind
# ports 80 and 443. The app's .env points into storage (a volume), where
# the web installer saves what it's given (email, for one); compose.yaml's
# own settings still come first.
# public/storage (uploaded icons) is made here too: the app can't write to
# public/, and a link made inside a container is gone after an update.
RUN useradd --uid 1000 --user-group --home-dir /app --no-create-home athelnos \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && mkdir -p /app/storage/app/private /app/storage/app/public /app/storage/framework/cache \
        /app/storage/framework/sessions /app/storage/framework/views /app/storage/logs \
        /app/bootstrap/cache /data/caddy /config/caddy /gateway \
    && chown -R athelnos:athelnos /app/storage /app/bootstrap/cache /data /config /gateway \
    && chmod +x /usr/local/bin/athelnos-entrypoint \
    && echo "${ATHELNOS_VERSION}" > /app/VERSION \
    && ln -s storage/app/private/settings.env /app/.env \
    && ln -s /app/storage/app/public /app/public/storage

USER athelnos
WORKDIR /app
ENV ATHELNOS_EDITION=self-hosted \
    ATHELNOS_DOCKER=true \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

EXPOSE 80 443 443/udp 8443
# FrankenPHP's own check asks Caddy, which only the web container runs:
# compose.yaml checks that one itself.
HEALTHCHECK NONE
ENTRYPOINT ["athelnos-entrypoint"]
CMD ["web"]
