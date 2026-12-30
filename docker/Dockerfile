# Track A live-site prototype: Slate composed on the draft skeleton-v3,
# running on PHP 8.3 + nginx + bundled MySQL 8 (single container so the
# prototype is `docker run` -> `curl` reviewable; DB_HOST env switches to an
# external MySQL for anything beyond the prototype).
#
# Build context is prepared by infra/live/build/project-and-build.sh, which
# runs the real hologit projection (Slate composed on skeleton-v3, pulling
# dwoo/php-core/etc from their sources) into .build/site. emergence-php-core
# is a Composer dependency of the projected tree — installed below, not
# copied. (The earlier rsync stand-in, compose-site.sh, is retired; see
# README.md and docs/analysis/skeleton-v3-spec.md.)
FROM php:8.3-fpm-bookworm

# --- system packages: nginx + MySQL 8 (Oracle apt repo; Debian only ships
# MariaDB, and the point of this prototype is proving real MySQL 8 with
# MyISAM disabled) ---
RUN apt-get update \
    && apt-get install -y --no-install-recommends gnupg curl ca-certificates lsb-release \
    && { curl -fsSL https://repo.mysql.com/RPM-GPG-KEY-mysql-2025; curl -fsSL https://repo.mysql.com/RPM-GPG-KEY-mysql-2023; } | gpg --dearmor -o /usr/share/keyrings/mysql.gpg \
    && echo "deb [signed-by=/usr/share/keyrings/mysql.gpg] http://repo.mysql.com/apt/debian/ bookworm mysql-8.0" > /etc/apt/sources.list.d/mysql.list \
    && apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        nginx \
        unzip \
        mysql-community-server-core \
        mysql-community-client-core \
    && rm -rf /var/lib/apt/lists/* \
    # the -core packages ship bare binaries without the mysql system user
    && groupadd -r mysql && useradd -r -g mysql -s /usr/sbin/nologin mysql

# --- PHP extensions the framework touches on the boot/render path ---
# mysqli (DB layer), gd (Media/thumbnails), exif (PhotoMedia), gettext (the
# skeleton's _() translation calls — auth prompts, connector errors — fatal
# "undefined function _()" without it; legacy PHP 5 hosts had it built in)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpng-dev libjpeg-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" mysqli gd exif gettext \
    && apt-get purge -y libpng-dev libjpeg-dev libfreetype6-dev \
    && apt-get install -y --no-install-recommends libpng16-16 libjpeg62-turbo libfreetype6 \
    # imagemagick + ghostscript: PDFMedia/PhotoMedia shell out to `convert`
    # and `gs` for PDF/PSD/TIFF/EPS thumbnails; Debian's ImageMagick policy
    # blocks the PDF coder by default, so grant it read|write.
    # ffmpeg: VideoMedia grabs a frame for video thumbnails (ffmpeg, run under
    # coreutils `timeout`) and reads stream info at upload (ffprobe)
    && apt-get install -y --no-install-recommends imagemagick ghostscript ffmpeg \
    && sed -i 's#<policy domain="coder" rights="none" pattern="PDF" />#<policy domain="coder" rights="read|write" pattern="PDF" />#' /etc/ImageMagick-6/policy.xml \
    && apt-get autoremove -y && rm -rf /var/lib/apt/lists/*

# --- wkhtmltopdf: RequestHandler::respondPrint() shells out to it for every
# `?format=pdf` response and answers 501 when it is missing. The upstream
# wkhtmltopdf/packaging bookworm build (static patched Qt) adds about half
# what Debian's own package does (that one pulls the Qt5 WebKit stack), and
# the patched Qt also honors headers/footers and page-break options that
# Debian's unpatched build ignores. Upstream is archived; this is its final
# release. Pinned, checksum-verified; apt resolves its few X/font deps. ---
ARG WKHTMLTOX_VERSION=0.12.6.1-3
ARG WKHTMLTOX_SHA256=98ba0d157b50d36f23bd0dedf4c0aa28c7b0c50fcdcdc54aa5b6bbba81a3941d
RUN curl -fsSL -o /tmp/wkhtmltox.deb \
        "https://github.com/wkhtmltopdf/packaging/releases/download/${WKHTMLTOX_VERSION}/wkhtmltox_${WKHTMLTOX_VERSION}.bookworm_amd64.deb" \
    && echo "${WKHTMLTOX_SHA256}  /tmp/wkhtmltox.deb" | sha256sum -c - \
    && apt-get update \
    && apt-get install -y --no-install-recommends /tmp/wkhtmltox.deb \
    && rm /tmp/wkhtmltox.deb \
    && rm -rf /var/lib/apt/lists/* \
    # system font cache, so renders as www-data (no writable home cache)
    # don't rescan fonts and warn "No writable cache directories" each time
    && fc-cache -f \
    && wkhtmltopdf --version

# --- APCu: the shared-memory user cache behind the framework's Cache class.
# Without it Cache falls back to a per-request array, so nothing cached
# (record rows, navigation inputs, minified bundles, storage auth tokens,
# single sign-on request ids) survives to the next request. APCu is
# per-container: see README.md "Caches" for what that means with more than
# one instance. Pinned PECL release. The php base image already carries
# the build toolchain ($PHPIZE_DEPS) and keeps it, so nothing is installed or
# purged here: purging it also removed `patch`, which composer-patches needs
# to apply composer-patches/*.patch during `composer update` below. ---
ARG APCU_VERSION=5.1.24
RUN pecl install "apcu-${APCU_VERSION}" \
    && docker-php-ext-enable apcu \
    && rm -rf /tmp/pear \
    && php -m | grep -qx apcu \
    && command -v patch

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

COPY php/zz-emergence.ini /usr/local/etc/php/conf.d/zz-emergence.ini
# clear_env=no so `docker run -e` secrets reach getenv() in php-config
COPY php/zz-emergence-pool.conf /usr/local/etc/php-fpm.d/zz-emergence-pool.conf

# --- composed site tree (hologit projection: slate on skeleton-v3) ---
# The extra site/ level is where Site::getFilesystem() roots the framework
# filesystem relative to SITE_ROOT (same layout as the archive image).
# Owned by www-data so the framework can write caches/generated files.
COPY --chown=www-data:www-data .build/site /opt/site/site

# emergence-php-core (+ its deps) is a Composer requirement of the projected
# tree's composer.json (pinned to the PHP-8 branch via a VCS repository).
# `update` not `install`: skeleton-v3 ships no lock, so resolve fresh.
# The optional composer_auth BuildKit secret (a composer auth.json with a
# github-oauth token) avoids GitHub's unauthenticated API rate limit when
# composer resolves the VCS repositories — the build script passes it from
# `gh auth token` when available; never baked into a layer.
# COMPOSER_EXIT_ON_PATCH_FAILURE: a patch in composer-patches/ that does not
# apply fails the build instead of being skipped with a warning.
RUN --mount=type=secret,id=composer_auth,target=/root/.composer/auth.json \
    cd /opt/site/site \
    && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_EXIT_ON_PATCH_FAILURE=1 composer update --no-dev --no-interaction --optimize-autoloader \
    && chown -R www-data:www-data vendor

# --- front controller + nginx ---
COPY web/index.php /opt/emergence/web/index.php
COPY nginx/default.conf /etc/nginx/sites-available/default

# nginx logs go to the container's output, not to files: nothing rotates files
# in here, and where the container filesystem is memory-backed they count
# against its memory. Symlinks (as in the official nginx image) rather than
# access_log/error_log directives in default.conf, because Debian's nginx.conf
# and nginx's compiled-in startup default name these paths too, outside any
# server block.
RUN ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log

# post-seed maintenance: recreate the FULLTEXT indexes the search feature
# needs (seeded DBs carry the source schema's fulltext indexes, which don't
# match what the modernized search MATCHes). Run against the target DB after
# each seed/cutover — see infra/live/README.md. Idempotent.
COPY tools/sync-search-indexes.php /opt/emergence/tools/sync-search-indexes.php
COPY tools/console-run.php /opt/emergence/tools/console-run.php

# in-container scheduler firing the named cron events (minutely/hourly/
# daily/weekly, context Emergence\Site) through console-run's events:fire —
# supervised by multirun via entrypoint.sh; disable with CRON_EVENTS=0
# (see README.md)
COPY tools/cron-events.sh /opt/emergence/tools/cron-events.sh
RUN chmod +x /opt/emergence/tools/cron-events.sh

# --- multirun: tiny PID-1 supervisor for the container's long-running
# processes (php-fpm, nginx, bundled mysqld, cron-events) — any child dying
# exits the container, signals forward to all children, zombies get reaped.
# No bookworm package; pinned release binary, checksum-verified.
ARG MULTIRUN_VERSION=1.1.3
ARG MULTIRUN_SHA256=0b8967dc6cf3111435db41642fe42448051e5f942f028c515c576a7a4509d400
RUN curl -fsSL -o /tmp/multirun.tar.gz \
        "https://github.com/nicolas-van/multirun/releases/download/${MULTIRUN_VERSION}/multirun-x86_64-linux-gnu-${MULTIRUN_VERSION}.tar.gz" \
    && echo "${MULTIRUN_SHA256}  /tmp/multirun.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/multirun.tar.gz -C /usr/local/bin multirun \
    && rm /tmp/multirun.tar.gz

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# the php-fpm base sets STOPSIGNAL SIGQUIT (php-fpm's graceful stop), which
# multirun does not handle — and PID 1 ignores unhandled signals' default
# dispositions, so `docker stop` would hang until SIGKILL and mysqld would
# lose its clean shutdown. SIGTERM is what multirun forwards to children.
STOPSIGNAL SIGTERM

EXPOSE 80
ENTRYPOINT ["/entrypoint.sh"]
