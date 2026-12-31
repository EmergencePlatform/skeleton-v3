# PHP-8 site runtime image

Container build context for serving a hologit-projected skeleton-v3 site
(e.g. Slate's `emergence-site` holobranch, or a leaf repo's projection):
`php:8.3-fpm-bookworm` + nginx, `emergence/php-core` composer-installed at
image build, single-site front controller, optional bundled MySQL 8
(`DB_HOST` unset) that seeds `/opt/seed/*.sql.gz` on first init.

Provenance: extracted from the Track A live-pipeline image that serves the
first modernized production sites (proven there since 2026-07), moved here so
the runtime lives beside the skeleton it pairs with and so public CI (e.g.
Cypress e2e in consuming site repos) can build it without private-repo
access.

## Build

Stage a projected site tree at `.build/site/` inside this directory, then:

```bash
git holo project emergence-site --fetch --lens   # in the site repo
# stage the tree: git archive <tree> | tar -x -C <this dir>/.build/site
docker build -t my-site docker/
```

## Process model

Init runs sequentially in `entrypoint.sh` — nginx config rendering, then
(bundled MySQL only) datadir initialize / root provisioning / first-boot
seeding via a **temporary** mysqld that is shut down cleanly — before the
entrypoint execs [multirun](https://github.com/nicolas-van/multirun)
(pinned, checksum-verified) as PID 1 supervising every long-running
process as a first-class child:

- `php-fpm -F`
- `nginx -g 'daemon off;'` (access log to the container's stdout, error log to
  its stderr)
- `mysqld` (only when `DB_HOST` is unset — logs to the container log; the
  provisioning instance's log stays in `/var/log/mysqld.log`)
- `tools/cron-events.sh` (only when `CRON_EVENTS` != 0)

If **any** supervised process dies, multirun stops the rest and the
container exits so the orchestrator restarts it; signals (`docker stop`,
Cloud Run shutdown) are forwarded to all children so mysqld shuts down
cleanly — give the container a stop grace period that covers an InnoDB
shutdown (e.g. `docker stop -t 30`); zombies are reaped by PID 1. The
services start together **after** provisioning completes, so requests in
the first seconds of a boot (and throughout first-boot seeding) can see
connection errors/502s until nginx, php-fpm, and mysqld are all up.

## Runtime env

| Var | Meaning |
| --- | --- |
| `SITE_HANDLE` / `SITE_DB` | site handle / database name (db defaults to handle) |
| `DB_HOST`/`DB_PORT`/`DB_USER`/`DB_PASS` | external MySQL; unset `DB_HOST` = bundled MySQL 8 |
| `SITE_DEBUG` | Whoops debug pages |
| `ASSUME_HTTPS` | default 1: tells PHP requests are https (TLS terminates upstream, e.g. Cloud Run). Set `0` for plain-HTTP serving (local dev, e2e) so redirects stay on http |
| `MEDIA_GCS_BUCKET` (+ADC) | GCS-backed media; unset = local scratch |
| `CRON_EVENTS` | default 1: run the named-cron-events scheduler (below). Set `0` to disable |
| `PHP_OPCACHE_VALIDATE_TIMESTAMPS` | default 0 (immutable image). Set `1` to have opcache notice changed files in a bind-mounted tree |
| `FPM_MAX_CHILDREN` | default 20: most PHP requests one container handles at a time (below). Minimum 10 |
| `CRON_HOURLY_MINUTE` | minute-of-hour the `hourly` event fires (UTC, zero-padded `MM`; default `20`) |
| `CRON_DAILY_TIME` | time-of-day the `daily` event fires (UTC `HH:MM`; default `02:40`) |
| `CRON_WEEKLY_DAY` / `CRON_WEEKLY_TIME` | ISO day-of-week (1=Mon..7=Sun; default `7`) and time-of-day (UTC `HH:MM`; default `03:10`) the `weekly` event fires |

## PHP workers

`FPM_MAX_CHILDREN` sets php-fpm's `pm.max_children`. The start and spare
worker counts stay fixed (6 at start, 4 to 10 idle), and php-fpm adds workers
up to the limit as requests arrive.

- **Use 10 or more.** Below 10 (the idle maximum), or with an empty or
  non-numeric value, php-fpm refuses to start and the container exits.
- **Match the platform's concurrency.** Requests allowed per instance (Cloud
  Run's `--concurrency`) should not be much above the worker count. The extra
  ones wait inside the container instead of going to another instance.
- **Watch memory after raising it.** A worker peaks at about 60-90 MB, so 40
  busy workers can need 2.4-3.6 GB. Each busy worker also holds a database
  connection.

## Caches

The image installs **APCu** (64 MB, `apc.shm_size` in
`php/zz-emergence.ini`) and php-fpm uses it as the backend of the
framework's `Cache` class. Without it `Cache` falls back to a per-request
array and nothing cached outlives the request. The CLI keeps that array
(`apc.enable_cli` stays off), so console commands, migrations and cron
events behave as before.

APCu is **per container**. One cache per instance is the design target:
each site runs on one instance. What that means when more than one
instance serves a site, or when a CLI process writes:

| Cache user | Across instances / CLI writes |
| --- | --- |
| ActiveRecord row cache (`$useCache` models, people included), tag-item lists, advisee counts | Keys carry a per-table write generation, so a write through *this* instance (ActiveRecord or raw SQL) retires them at once. A write on another instance, from the CLI or straight to MySQL is seen only after the TTL (300 s); for people that includes account level and status of an existing session. Logins and password checks always read the database |
| Minified JS/CSS bundles, event-handler lists, class config, Sencha package lists | Derived from files in the immutable image: safe |
| Locale lists, RSS/feed/social widgets, storage auth tokens, DB time-zone support | Have their own TTL or are per-instance by nature: safe |
| Signed URLs that media redirect to (`media-url/*`) | Kept for half the life of the signature; each instance signs its own: safe |
| Content-block HTML (`content-block-html/*`), deactivated-people IDs | Cleared on save, no TTL: an edit on one instance (or from the CLI) is not seen by another until it restarts. Unsafe with more than one instance |
| Single sign-on request store backed by `Cache` | An authentication request issued by one instance and answered on another fails (the id is not in that instance's cache), and the replay check only sees its own instance. Use a database-backed store with more than one instance |

opcache runs with `validate_timestamps = 0`: code never changes under a
running container. Set `PHP_OPCACHE_VALIDATE_TIMESTAMPS=1` when serving a
bind-mounted tree that does change.

## Media redirects

With media in remote storage, `/media/open/*` and `/media/download/*` check
read access, then answer `302` to a signed storage URL, for files of any size.
Settings, on `MediaRequestHandler` in `php-config`:

| Setting | Default | Meaning |
| --- | --- | --- |
| `$redirectMinBytes` | `0` | smallest file to redirect; smaller ones are streamed through PHP. `null` or `false` streams every file |
| `$redirectUrlTtl` | `3600` | seconds a signed URL works for |
| `$redirectCacheTtl` | `120` | seconds a browser may reuse the redirect |

- **Permission to sign.** With Application Default Credentials on Cloud Run or
  GCE, the runtime service account needs `iam.serviceAccounts.signBlob` on
  itself (role `roles/iam.serviceAccountTokenCreator`). Without it, each request
  logs a warning (`Could not sign a URL for media storage`) and streams the
  file, which fails on Cloud Run for files over 32 MiB.
- **A signed URL works for anyone who has it** until it expires.
- **Scripts that read media with `fetch()` or draw it to a canvas** now read
  from the storage host, so the bucket needs a CORS policy for the site's
  origin. Plain images, players, links and downloads do not. A site with a
  Content-Security-Policy must allow the storage host in it for all of them.

## Scheduled events

The container fires four **named cron events** into the composed site's
event bus on fixed cadences — this is the contract every composed layer
targets to ship scheduled work with no external plumbing per activity:

| Event | Context | Cadence | Deadline |
| --- | --- | --- | --- |
| `minutely` | `Emergence\Site` | every minute | 50s |
| `hourly` | `Emergence\Site` | hourly (`CRON_HOURLY_MINUTE`) | 50m |
| `daily` | `Emergence\Site` | daily (`CRON_DAILY_TIME`) | 15m |
| `weekly` | `Emergence\Site` | weekly (`CRON_WEEKLY_DAY`/`_TIME`) | 15m |

A layer schedules an activity by contributing one file, e.g.
`event-handlers/Emergence/Site/daily/50_sync-reports.php` — the numeric
prefix orders handlers across layers (`ksort`). The event names carry **no
purpose and no time-of-day**: the event is just the tick (purpose lives in
handlers; when the tick lands is the scheduler's business, tuned via the
`CRON_*` env vars above). Do not introduce suffixed variants
(`daily-maintenance`, `nightly`, ...) — new scheduled work belongs under
one of these four names.

Mechanics (`tools/cron-events.sh`, a multirun-supervised process): each firing
runs `console-run.php events:fire <event> Emergence\Site` — a `system`-user
session, handlers aggregated across all composed layers by
`Emergence\EventBus`. Runs of the same event never overlap (per-event
`flock`; a tick that finds the previous run still active is skipped and
logged); a run past its deadline is killed (`timeout`, exit 124); every
firing and exit status is logged to the container log with a
`[cron-events]` prefix. Events with no handlers are cheap no-ops.

**The scheduler is deliberately boring**: it only fires the events and
ignores what happens after — no retries, no outcome interpretation, no
failure escalation, and it never exits based on a run's result. The
`flock` and `timeout` are firing discipline (protecting the scheduler's
own ability to keep ticking), not outcome handling, and the exit-status
log lines are passive observation for operators. Success/failure
semantics belong to handlers and to external monitoring (a dead-man
snitch like menunet's, if ever wanted, belongs in a handler or the
orchestrator — not this loop). Keep it that way: do not "improve" the
loop into something outcome-aware.

## Tools

- `tools/console-run.php` — run a site console-command
  (`docker exec <ctr> php /opt/emergence/tools/console-run.php migrations:execute --all`)
- `tools/sync-search-indexes.php` — recreate the FULLTEXT indexes search
  needs; run after every DB seed/cutover
