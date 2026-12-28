# Deployment

This application is deployed with [Deployer](https://deployer.org/) using the Symfony recipe. Production runs on [Uberspace](https://uberspace.de/) with a **user systemd** service for the Symfony Messenger worker.

The project **recommends Uberspace** for hosting. The operations docs assume it: deployment, [Messenger workers](messenger-workers.md), [backups](backup-restore.md) and [hosts.yaml.example](../../hosts.yaml.example) are written for Uberspace. Other hosts can work, but you have to adapt these steps yourself. The footer shows "Hosted on Uberspace" by default; on another host, set `APP_UBERSPACE_CREDIT=false` ([configuration](../06-reference/configuration.md)).

Upgrading an existing installation to a new release needs configuration changes and one-time commands that a deploy does not run: see [upgrading.md](upgrading.md).

## Paths on the server

The operations docs write server paths as `<deploy_path>/current` (the current release, a Deployer symlink) and `<deploy_path>/shared` (files kept across releases). `<deploy_path>` is the `deploy_path` of the host in your `hosts.yaml`. On Uberspace u8 it is usually `~/www`, as in [hosts.yaml.example](../../hosts.yaml.example).

## Quick operations

Most common commands:

```bash
vendor/bin/dep deploy
cd <deploy_path>/current && php bin/console app:maintenance
systemctl --user status messenger
systemctl --user restart messenger
cd <deploy_path>/current && php bin/console messenger:stats
cd <deploy_path>/current && php bin/console messenger:failed:show
```

### Media files (shared across releases)

Uploaded images and PDFs of the CMS and the blog live in the media storage `var/media`, which Deployer keeps in
`shared/var/media` ([ADR 039](../02-architecture/decisions/039-managed-media-storage.md)). Files are stored as
`originals/<YYYY>/<MM>/<uuid>.<ext>`, one directory per month of the upload, and served by the application under
`/media/<YYYY>/<MM>/<uuid>.<ext>` with long-lived caching. Upload is admin-only with a MIME allowlist. Nothing below
`public/` holds media any more, so there is no directory listing or script rule to maintain.

**Old upload directory.** Releases before v0.3 kept media in `shared/public/uploads/media`; v0.3 moved them into the
storage on deploy. Since v0.4-beta nothing reads the old directory any more, the URLs `/uploads/media/<file>` answer
`404`, and the Deployer tasks `media:migrate-storage` and `media:rewrite-content-urls` are gone (#1450). Before the
first deploy of v0.4 the installation must run v0.3 with every file moved; the database migration stops otherwise.
Once v0.4 runs, `shared/public/uploads/media` (on the demo host `shared/public/uploads/demo`) can be deleted.

**Integrity check.** The scheduler runs the media integrity check (by hand: `app:media:verify --apply`) daily at 05:10 (Europe/Berlin): missing or damaged files
show up in the admin dashboard and `/health` (check `media`) and are sent to administrators; files no media item refers
to are deleted after 24 hours ([media storage](../04-features/content/media-storage.md)).

### Data extract archives (shared across releases)

Export runs of data extract requests write their `.tar.gz` archives to `var/research/exports`, which Deployer keeps in
`shared/var/research/exports`, so an archive stays downloadable for its seven days across deploys
([data extract requests](../04-features/research/README.md#release-and-export-run)). The archives hold pseudonymised
data; they are not part of the backups.

### Hospital isochrones (shared across releases)

Destination isochrones live in `var/geo/hospital-isochrones`, which Deployer keeps in
`shared/var/geo/hospital-isochrones` so files survive release changes. Allocation
detail maps read these files only; they do not call OpenRouteService.

If the shared directory is empty after a deploy, or after hospital coordinates were geocoded, fetch them:

```bash
cd <deploy_path>/current
php bin/console dbal:run-sql "SELECT id, name FROM state ORDER BY id"
php bin/console app:geo:geocode-hospitals --state=<stateId>
php bin/console app:geo:geocode-hospitals --state=<stateId> --apply --overwrite
php bin/console app:geo:fetch-isochrones --state=<stateId> --apply --overwrite
```

The first geocode run needs `--overwrite` because existing coordinates are city/postal-code centroids. Full operator runbook (new hospitals, address changes, adding a federal state): [hospital-geodata.md](hospital-geodata.md).

Related docs:

- [../06-reference/configuration.md](../06-reference/configuration.md) — environment variables
- [backup-restore.md](backup-restore.md) — backups and restore
- [messenger-workers.md](messenger-workers.md) — systemd worker setup
- [transactional-mail.md](transactional-mail.md) — mail configuration
- [health-check.md](health-check.md) — uptime endpoint
- [troubleshooting.md](troubleshooting.md) — runtime diagnostics
- [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md), [../04-features/import/batch-requeue.md](../04-features/import/batch-requeue.md)

Further reading:

- [Uberspace: Systemd user services](https://u8manual.uberspace.de/services_systemd/)
- [Symfony Messenger with systemd (JoliCode)](https://jolicode.com/blog/symfony-messenger-systemd)

## Prerequisites

On the server:

- The PHP and PostgreSQL versions the application supports: the `php` constraint in `composer.json` and the PostgreSQL major version in `compose.yaml`. Which versions production should run and when they change is recorded in [ADR 053](../02-architecture/decisions/053-platform-support-policy.md). Moving to a new PostgreSQL major version: [backup-restore.md](backup-restore.md#upgrading-the-postgresql-major-version).
- Document root pointing at `public/` under the Deployer `current` symlink
- Server `.env.local` (shared across releases via Deployer)

Required variables: see [../06-reference/configuration.md](../06-reference/configuration.md). At minimum set `APP_ENV=prod`, `APP_DEBUG=0`, `APP_SECRET`, `DATABASE_URL`, `MAILER_DSN`, `MAILER_FROM`, `DEFAULT_URI`, and `MESSENGER_TRANSPORT_DSN`.

Also set `SYMFONY_TRUSTED_HOSTS` to the host of `DEFAULT_URI`. Password reset and e-mail verification links are built from the host of the request, so the application should only answer to its own host. Set `SYMFONY_TRUSTED_PROXIES` only when a reverse proxy in front of PHP forwards the client address in `X-Forwarded-For`, and then to exactly that proxy's address or range. Rate limits per IP address, such as the one of the public `/monitoring/csp-report` endpoint, depend on it: without the setting behind a proxy all visitors share the proxy's address and one limit; with too broad a setting a client can send its own `X-Forwarded-For` and get a new limit with every request.

Run database migrations so the `messenger_messages` table exists (included in the default deploy workflow).

## Pre-deploy verification

Validate server configuration before going live:

```bash
cd <deploy_path>/current
set -a && source ../shared/.env.local && set +a
php bin/console app:check:environment --check-profile=prod
```

Use `--skip-database` only for a quick env-format check without a DB ping. See [../06-reference/configuration.md](../06-reference/configuration.md) for `app:check:environment` profiles.

Manual checks that `app:check:environment` cannot perform:

- [ ] `APP_ENV=prod` and `APP_DEBUG=0` in `shared/.env.local`
- [ ] `APP_HASH_KEY` backed up together with `shared/.env.local`; a new installation generates it once, an existing one keeps its value (never change it, see [secrets and rotation](../06-reference/configuration.md#secrets-and-rotation))
- [ ] `SYMFONY_TRUSTED_HOSTS` matches the host of `DEFAULT_URI`: `curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: other.invalid' <DEFAULT_URI>/health` returns `400` (or the web server refuses the host before PHP)
- [ ] Client IP is the visitor's, not a proxy's: change your language in the account settings, then compare `clientIp` in the metadata of the newest audit entry with your public IP (logins are not audited, see [audit-log.md](audit-log.md)); if it is a proxy address, set `SYMFONY_TRUSTED_PROXIES`
- [ ] Messenger worker running: `systemctl --user status messenger` — see [messenger-workers.md](messenger-workers.md)
- [ ] Queue consumers active: `php bin/console messenger:stats`
- [ ] No stuck failed messages: `php bin/console messenger:failed:show`
- [ ] Transactional mail works (registration or password reset test) — see [transactional-mail.md](transactional-mail.md)
- [ ] Sentry receives a test event (if `SENTRY_DSN` is set) — see [observability-sentry.md](observability-sentry.md)
- [ ] Session cookies are HTTPS-only in prod (`Secure`, `HttpOnly`, `SameSite=Lax` in `framework.yaml`; requires HTTPS via Nelmio forced SSL)
- [ ] CSP header present (enforced, not report-only): `curl -sI <DEFAULT_URI>/login | grep -i content-security-policy` — see [content-security-policy.md](content-security-policy.md#verification)
- [ ] With `SENTRY_DSN` set: the CSP header contains `report-uri /monitoring/csp-report` and a test violation appears in Sentry — see [content-security-policy.md#sentry-integration](content-security-policy.md#sentry-integration)
- [ ] Backups scheduled on Uberspace (cron — see [backup-restore.md](backup-restore.md))
- [ ] Sentry Uptime Monitor on `GET /health` — see [health-check.md](health-check.md)
- [ ] Storage budget set: `STORAGE_BUDGET_BYTES` in `shared/.env.local` — see [../06-reference/configuration.md](../06-reference/configuration.md#storage-monitoring)
- [ ] First storage measurement stored, so health is not `unavailable` until the scheduled run at 03:30: `cd <deploy_path>/current && php bin/console app:storage:analyze --apply` — see [../04-features/storage/README.md](../04-features/storage/README.md)

### P1 - before first invite (beta)

- [ ] Sentry Error Alert rule is active and scoped to `environment=beta` (for example: more than `N` new issues in 1 hour) — see [observability-sentry.md](observability-sentry.md#proactive-error-alerts-beta)
- [ ] Ops response for `/health` = `degraded` is documented and known by maintainers — see [health-check.md](health-check.md#runbook-degraded-or-failed-queue-entries)
- [ ] A recurring failed-message check rhythm is defined (at least weekly): `cd <deploy_path>/current && php bin/console messenger:failed:show`

## Bootstrap order on a new server

1. Configure `shared/.env.local`
2. `php bin/console app:check:environment --check-profile=prod`
3. Deploy / migrate database
4. Create the first administrative user: `php bin/console app:user:create` (interactive; grant administrator privileges when prompted)
5. Start Messenger worker — see [messenger-workers.md](messenger-workers.md)

Do not use demo-fixture accounts in production. After setup, existing users can be granted or stripped of `ROLE_ADMIN` with `php bin/console app:user:promote-admin <user id>` and `php bin/console app:user:demote-admin <user id>`, or removed with `php bin/console app:user:delete <user id>` (all identify the user by its **ID**, show the username and ask for confirmation). The last remaining administrator cannot be demoted or deleted. A user who still owns hospitals cannot be deleted until ownership is reassigned.

`app:user:create` writes a user; `app:check:environment` only validates configuration.

## Local Deployer setup

1. Install dependencies (Deployer is a dev dependency):

   ```bash
   composer install
   ```

2. Copy the host inventory template:

   ```bash
   cp hosts.yaml.example hosts.yaml
   ```

   Edit `hosts.yaml` with your hostname, `remote_user`, `deploy_path`, and `web_url`. The real `hosts.yaml` is gitignored.

   Set `web_url` to the same public HTTPS URL you will use for **`DEFAULT_URI`** in server `shared/.env.local` (see [transactional-mail.md](transactional-mail.md)).

3. Deploy:

   ```bash
   vendor/bin/dep deploy
   ```

   Use `-vvv` for verbose output.

### Host options

| Option | Default | Purpose |
|--------|---------|---------|
| `messenger_systemd_service` | `messenger.service` | systemd unit name under `~/.config/systemd/user/` |
| `messenger_restart_on_deploy` | `true` | Run stop/restart hooks; set `false` until the worker is configured |
| `keep_releases` | `2` | Releases kept under `<deploy_path>/releases`: the current one and one for `vendor/bin/dep rollback` |

## What happens on deploy

Typical order (Symfony recipe plus project tasks):

1. New release is prepared and vendors installed (`composer install --no-dev`; its Composer `auto-scripts` also run `assets:install`, which copies bundle assets such as EasyAdmin to `public/bundles/`)
2. Asset map compile and cache warmup
3. **`maintenance:on`** — `app:maintenance on` of the new release: from now on only administrators can use the application ([maintenance mode](#maintenance-mode))
4. **`messenger:stop`** — `systemctl --user stop messenger.service`, so no worker or scheduler runs during the migrations. With the PHP extension `pcntl` the worker finishes its current message first (up to `TimeoutStopSec`); without it the message is interrupted and delivered again. If the deploy fails after this step, the worker is started again on the previous release
5. Database migrations, then **`research:grant-export-access`** — `app:research:grant-export-access --apply` limits the export role of data extract requests to the allowlisted columns (#1636, [ADR 049](../02-architecture/decisions/049-column-privileges-for-the-export-role.md)); without `RESEARCH_DATABASE_URL` it does nothing
6. **`plugin:status`** — `app:plugin:status --strict` checks the installed plugins and stores their keys and data tables ([plugins.md](plugins.md#apppluginstatus)). It runs after the migrations, because a plugin with new migrations is a problem. When it finds a problem, the deploy fails before the switch: the old release stays active, but the migrations have already run and the maintenance mode stays on. Fix the reported problem and deploy again
7. Symlink switch to the new release (`current`)
8. **`messenger:restart`** — `systemctl --user restart messenger.service`
9. **`statistics:warm-caches`**: `app:statistics:warm-caches --apply` queues the warming of the default statistics views, because a release starts with an empty cache (#3205). The worker computes them in the background
10. **`maintenance:off-after-deploy`** — `app:maintenance off`, unless the deploy runs with `-o keep_maintenance=true`. A failed deploy leaves the maintenance mode on
11. Cleanup: releases beyond `keep_releases` (2) are deleted. Files that must survive a release change belong in `shared/`.

**First deploy:** If the systemd unit does not exist yet, `messenger:restart` fails. Either create the unit first (see [messenger-workers.md](messenger-workers.md)) or set `messenger_restart_on_deploy: false` in `hosts.yaml` until the worker is ready.

## Operations

| Task | Command |
|------|---------|
| Worker status | `systemctl --user status messenger` |
| Restart worker | `systemctl --user restart messenger` |
| Queue stats | `cd <deploy_path>/current && php bin/console messenger:stats` |
| Failed messages | `php bin/console messenger:failed:show` |
| Retry failed | `php bin/console messenger:failed:retry`; check the queue with `messenger:failed:show` first: failed mail keeps its recipient, so drop mail to removed accounts with `messenger:failed:remove <id>` ([personal data inventory](../04-features/user/personal-data-inventory.md#outside-the-database)) |
| Deprecation notices | `tail <deploy_path>/current/var/log/deprecation-*.log` (JSON, one file per day, the last 7 kept; not on stderr, so they stay out of command, cron and web server output, #1708) |

See [health-check.md](health-check.md) for the `/health` endpoint and [backup-restore.md](backup-restore.md) for backups.

### Maintenance mode

While the maintenance mode is on, only signed-in administrators can use the application, also when they impersonate
another user (#1680, [ADR 046](../02-architecture/decisions/046-maintenance-mode-by-flag-file.md)). Everyone else gets
a 503 with `Retry-After: 300` and a short page that maintenance work is in progress. `/health`, the sign-in with its
second factor, logout, the cookie and language choice and media files stay reachable. Administrators see a red banner
with the start time in the application; in the admin, the health check `maintenance` shows `on`. `/health` answers
503 with the status `maintenance`, so the uptime monitor reports a maintenance that lasts longer than its failure
tolerance, and `app:maintenance on` and `off` log `maintenance.enabled` and `maintenance.disabled` to Sentry Logs
([ADR 056](../02-architecture/decisions/056-health-status-in-sentry.md)).

The switch is the file `shared/var/maintenance/enabled`, shared between releases, so the old and the new release see
it at the same time. Console commands and the Messenger worker are not affected.

| Task | Command |
|------|---------|
| Status | `php bin/console app:maintenance` |
| On / off on the server | `php bin/console app:maintenance on` / `off` |
| On / off from the local machine | `vendor/bin/dep maintenance:on` / `maintenance:off` |
| Deploy and keep it on for one-time commands | `vendor/bin/dep deploy -o keep_maintenance=true` |
| Read-only mode on the server | `php bin/console app:maintenance read-only` (back to the normal mode: `on`) |
| Read-only mode from the local machine | `vendor/bin/dep maintenance:read-only` |

**Read-only mode.** A second mode for plugin operations (ADR 046, amendment of
[ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md)): administrators get past the maintenance
page as in the normal mode, but only with reading requests (GET, HEAD). Every other request, for example a saved form,
gets a 503 page "Changes are not possible right now"; background requests get an empty 503. The sign-in with its
second factor, logout and the cookie and language choice stay possible. The banner says "Read-only mode", the health
check `maintenance` shows `read-only`, and switching to it logs `maintenance.read_only_enabled`. The mode is the file
`shared/var/maintenance/read-only` next to `enabled`; it counts only while `enabled` exists, and the start time stays
the one of `enabled`. Console commands and the worker are not affected. It refuses changes by the HTTP method: records
that the application writes along a reading request (usage analytics, sessions) are still written. Interactive Live
components in the admin do not work, because they also send POST requests to render. `app:maintenance on`, and so
the `maintenance:on` task of a regular deploy, switches back to the normal mode. The release that brings the
read-only mode does not know the file yet while it is deployed, so the first read-only mode needs this release
already in place.

A regular deploy switches it on before the migrations and off after the switch, so users are kept out only for the
migrations and the data steps. Keep it on when an upgrade guide lists one-time commands: run them, check the
application as an administrator, then switch it off. If the deploy fails, the mode stays on and the previous release
shows the maintenance page; fix and deploy again, or switch it off.

The previous release must know the flag: a deploy from a release without it (v0.2.x to v0.3-beta) leaves the
migrations unprotected, and the mode takes effect with the switch to the new release.

### Usage analytics rollout

After deploying the Analytics migration (`Version20260804151958`) and the new `analytics` cookie preference:

1. Confirm migrations applied (`doctrine:migrations:status`).
2. Re-prompt existing users for consent (old rows treat missing `analytics` as false while `decidedAt` stays set — banner would not reappear otherwise). Prefer deleting consent rows rather than silently enabling analytics:

   ```bash
   cd <deploy_path>/current
   php bin/console dbal:run-sql 'SELECT COUNT(*) AS n FROM cookie_consent'
   php bin/console dbal:run-sql 'DELETE FROM cookie_consent'
   ```

   Details: [../04-features/analytics/usage-analytics.md](../04-features/analytics/usage-analytics.md#rollout-re-prompt-after-introducing-analytics).
3. Smoke-check Admin → **Usage analytics** → Overview after accepting cookies with “Accept all”.
4. Optional one-off: delete historical admin UI request rows so the Overview is not skewed — see [../04-features/analytics/usage-analytics.md](../04-features/analytics/usage-analytics.md#admin-area-exclusion).

Recommended beta operations rhythm:
- Weekly (minimum): `cd <deploy_path>/current && php bin/console messenger:failed:show`
- Immediately when `/health` reports `degraded`: follow [health-check.md](health-check.md#runbook-degraded-or-failed-queue-entries)

### Scanner path blocking (Apache)

`public/.htaccess` returns **403 Forbidden** for common WordPress scanner and exploit probe paths before requests reach Symfony. This applies on production (Uberspace/Apache) only.

After deploy, verify with:

```bash
curl -sI https://<host>/wp-login.php | head -1   # expect HTTP/1.1 403 Forbidden
curl -sI https://<host>/.env | head -1           # expect HTTP/1.1 403 Forbidden
curl -sI https://<host>/ | head -1               # expect HTTP/1.1 200 or 302
```

## Troubleshooting

| Symptom | Likely cause |
|---------|----------------|
| Deploy fails at `messenger:restart` | Unit missing or wrong name; check `messenger_systemd_service` |
| Messages stuck in `messenger_messages` | Worker not running; see [messenger-workers.md](messenger-workers.md) |
| No verification / reset / feedback mail | See [transactional-mail.md](transactional-mail.md) |
| Worker runs old code after deploy | `WorkingDirectory` points at a fixed `releases/N` instead of `current` |
| Stop hook skipped | First deploy has no `previous_release`; normal |

More symptoms: [troubleshooting.md](troubleshooting.md)
