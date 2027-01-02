# Configuration

## Basics

- **Defaults:** Every optional setting has its default in `config/packages/app.yaml`, in the commented
  `parameters:` block at the top (`env(NAME): default`). An environment variable only overrides it (#551).
- **What sets a variable:**
  - `.env` holds what local development needs (database, mail, `DEFAULT_URI`).
  - `.env.example` is the template for `.env.local`, which is never committed.
  - Production sets only what differs in the server-side `shared/.env.local` (Deployer).
- **Project rules** that no installation changes (retention periods, thresholds, behaviour) are keys under `app:`
  in `app.yaml`, without a variable (see [Application configuration](#application-configuration-appyaml)).

Columns below: **Required** in production; **Secret** values belong only in `.env.local`, never in committed files
or logs.

## Required variables

| Variable | Purpose | Required | Secret | Format and default |
|---|---|---|---|---|
| `APP_ENV` | Environment | yes | no | `prod`, `dev`, `test`, `demo`; any other value fails at boot (`Kernel::getAllowedEnvs()`, #2578) |
| `APP_SECRET` | Symfony secret | yes | yes | hex string, at least 32 characters; can be rotated, see [secrets and rotation](#secrets-and-rotation) |
| `APP_HASH_KEY` | Key of the stored case-ID hashes and analytics user keys | yes | yes | at least 32 characters; on upgrade the current `APP_SECRET` value, then never changed. Empty falls back to `APP_SECRET`. ADR 048 |
| `DATABASE_URL` | Primary database (PostgreSQL) | yes | yes (password) | `postgresql://user:password@host:5432/db?serverVersion=18&charset=utf8` |
| `MAILER_DSN` | Mail transport | yes | yes (credentials) | Symfony Mailer DSN; `.env` has `null://null`, locally Mailpit `smtp://127.0.0.1:1025` |
| `DEFAULT_URI` | Public base URL for links built without a request (mail from the worker, exports, console commands) | yes | no | HTTPS, no trailing slash; default empty. Sets `router.default_uri` in every environment, as the Symfony routing recipe does. Renamed from `APP_URL` in v0.5 (#2685). Also closes the prepared feedback replies ([feedback](../04-features/feedback/README.md#replies)); empty leaves the URL out |
| `MAILER_FROM` | Sender address of transactional mail | yes | no | default `no-reply@localhost` |

## Optional variables

Each has a working default in `app.yaml`; set one only to change it.

| Variable | Purpose | Secret | Format and default |
|---|---|---|---|
| `MAILER_REPLY_TO` | Reply-to address | no | default empty |
| `MESSENGER_TRANSPORT_DSN` | Queue backend | no | default `doctrine://default?auto_setup=0`; only Doctrine is supported, see [other transports](../02-architecture/messenger-and-scheduler.md#other-transports) |
| `SYMFONY_TRUSTED_HOSTS` | Host names the application answers to | no | recommended in prod: a regular expression for the host of `DEFAULT_URI`, for example `^statistik\.example\.org$`. Requests with any other `Host` header get `400`. Read by Symfony itself (`framework.trusted_hosts`); empty accepts every host |
| `SYMFONY_TRUSTED_PROXIES` | Reverse proxies whose `X-Forwarded-*` headers are trusted | no | only behind a proxy that sets these headers: its address or range, for example `127.0.0.1`. Without it, client IPs (rate limits, audit log) are the proxy's address. Never `REMOTE_ADDR` or `0.0.0.0/0` unless only the proxy can reach the server |
| `APP_TITLE` | Application display title | no | default `app.default.title` (Collaborative IVENA statistics). Also the source named in data extracts (manifest, read-me, citation); set it to the name researchers should cite |
| `APP_CONTENT_DEFAULT_LOCALE` | Language of a CMS page shown when it has no published translation in the visitor's language | no | `en` (default) or `de`; `de` where pages are written in German first. Independent of the interface language, which exists in full in both. See [page translations](../04-features/content/page-translations.md#configuration) |
| `APP_UBERSPACE_CREDIT` | "Hosted on Uberspace" in the footer | no | default `true`; `false` when the installation is not hosted on Uberspace (the project recommends Uberspace, see [deployment](../05-operations/deployment.md)) |
| `APP_TERMS_VERSION` | Current version of the terms of use | no | for example `2026-12`, 1 to 32 letters, digits, dots, dashes or underscores; default empty. Raise it after a material change of the terms page; it takes effect with the next request: users without an acceptance of this version accept it on `/terms/accept` before they continue. Editorial edits need no new version. Empty: nobody is asked, and registrations store their acceptance without a version. Never asked in demo and test. See [authentication.md](../04-features/user/authentication.md#terms-of-use-acceptance), ADR 043 |
| `APP_TWO_FACTOR_KEY` | Key that encrypts the TOTP secrets of two-factor authentication | yes | 64 hex characters (`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`); default empty: two-factor authentication is not offered. Back it up with the other secrets; without it, existing setups only accept backup codes. See [authentication.md](../04-features/user/authentication.md#two-factor-authentication), ADR 040 |
| `RESEARCH_DATABASE_URL` | Export connection of data extract requests: the hosting's read-only database user | yes (password) | on Uberspace `<account>_ro` with its password from `~/.pgpass`, locally `app_ro` (`make db-readonly-role`); default empty: queries of data extract requests are not checked or run, no export starts; nothing falls back to the application user. See [data extract requests](../04-features/research/README.md#export-connection), ADR 045 |
| `OPENROUTESERVICE_API_KEY` | OpenRouteService key for `app:geo:geocode-hospitals`, `app:geo:fetch-isochrones` and `app:geo:prepare-location` | yes | default empty: the commands skip fetching. Maps read stored GeoJSON only. See [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md) |
| `MAP_TILE_URL` | Leaflet tile URL template of all maps | no | default OpenStreetMap (`https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png`). Empty: no basemap (switch for a demo without network). If the tile server is unreachable, maps drop the basemap on their own. See [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md#map-tiles-and-offline-use) |
| `MAP_TILE_ATTRIBUTION` | Attribution HTML shown on the maps | no | default OpenStreetMap; set it to match the tile source |
| `MAP_TILE_MAX_ZOOM` | Highest zoom level of the maps | no | default `18`; match it to the tile server |
| `SENTRY_DSN` | Sentry DSN | yes | default empty: Sentry is off; when set, also the target of the browser tunnel and of CSP reports (`/monitoring/tunnel`, `/monitoring/csp-report`, #974) |
| `SENTRY_ENVIRONMENT` | Sentry environment | no | default empty: `APP_ENV` |
| `SENTRY_RELEASE` | Sentry release | no | default empty: `App\Kernel::APP_VERSION` |
| `SENTRY_TRACES_SAMPLE_RATE` | Trace sampling rate | no | `0.0`–`1.0`, default `0.2` |
| `SENTRY_BROWSER_TRACES_SAMPLE_RATE` | Trace sampling rate of the browser SDK (#974) | no | `0.0`–`1.0`, default `0.1`; page loads follow the decision of their request |
| `SENTRY_ENABLE_LOGS` | Structured logs | no | `true` (default) / `false` |
| `SENTRY_DATA_LOCATION` | Where Sentry stores the data, named in the cookie consent | no | `eu`, `us` or `self_hosted`; default empty: derived from the DSN host |
| `STORAGE_BUDGET_BYTES` | Storage budget in bytes, the default capacity reference | no | default `0`: no budget (level `unknown`). See [Storage monitoring](#storage-monitoring) |
| `STORAGE_CAPACITY_SOURCE` | Capacity reference | no | `budget` (default) or `filesystem` (only on a dedicated server or VPS) |
| `BACKUP_DIR` | Default target directory of `app:backup:create` | no | default `var/backups`; on a Deployer host set a directory outside the deploy path, e.g. `~/backups`. See [../05-operations/backup-restore.md](../05-operations/backup-restore.md) |
| `BACKUP_PG_TOOLS` | Where the PostgreSQL client tools run for backups | no | `local` (default, `pg_dump` on `PATH`) or `docker` (Compose service `database`, local development); ADR 038 |
| `BACKUP_TOOL_TIMEOUT` | Longest run of one backup tool call (`pg_dump`, `pg_restore`, `docker compose cp`, `tar`) in seconds | no | default `1800` (30 minutes; a complete backup takes a few minutes); `0`: no limit. See [../05-operations/backup-restore.md](../05-operations/backup-restore.md) |

### Deploying machine (not the server)

Read by the Deployer task `sentry:release` from the environment of the machine that runs `dep deploy` (#974,
[observability-sentry.md](../05-operations/observability-sentry.md#releases-and-deploys)). Never put them into
`shared/.env.local`.

| Variable | Purpose | Secret | Notes |
|---|---|---|---|
| `SENTRY_AUTH_TOKEN` | Sentry API token for releases and deploys | yes | scopes `project:releases`, `org:read`; without it the task is skipped |
| `SENTRY_ORG` | Sentry organization slug | no | |
| `SENTRY_PROJECT` | Sentry project slug | no | |
| `SENTRY_URL` | Sentry API host | no | default `https://sentry.io`; `https://de.sentry.io` for the EU region |

## Development, test and demo variables

Not for production. Most are set per command, for example `FIXTURES_PROFILE=large make fixtures`.

| Variable | Purpose | Format and default |
|---|---|---|
| `APP_DEBUG` | Symfony debug mode | follows `APP_ENV`; `0` or `1` |
| `DEMO_MAIL` | Mail of the demo environment | `mailpit` (default, local Mailpit) or `off` (discard all mail); no other value; demo only, see [../05-operations/demo-environment.md](../05-operations/demo-environment.md#preview-demo-emails) |
| `FIXTURES_PROFILE` | Which hospitals get synthetic allocations | `single`, `minimal`, `medium`, `realistic`, `large`; default `medium` in `dev`, `minimal` in `test`, `large` in `demo`; see [../03-development/fixtures.md](../03-development/fixtures.md#profiles) |
| `FIXTURES_SCALE` | Factor on the synthetic allocations per day | `0.01`–`10`, default `1` (close to real volumes); see [../03-development/fixtures.md](../03-development/fixtures.md) |
| `FIXTURES_UNTIL` | Last day of the synthetic data | `Y-m-d`, default empty (yesterday); a fixed date gives the same data on every day; see [../03-development/fixtures.md](../03-development/fixtures.md) |
| `FIXTURES_MONTHS` | Whole months of synthetic data before the month of the last day | default empty (the months of the preset, else 12); see [../03-development/fixtures.md](../03-development/fixtures.md#parameters) |
| `FIXTURES_PATTERNS` | Distribution patterns of the synthetic allocations | default `defaults` (code defaults), or a pattern package as a file name in `var/patterns/` or a path; see [../03-development/synthetic-data-generator.md](../03-development/synthetic-data-generator.md#pattern-packages) |
| `FIXTURES_REFERENCE_PACKAGE` | Reference package (JSON) whose catalog replaces the synthetic one; states, dispatch areas and hospitals stay synthetic | default empty; see [../03-development/synthetic-data-generator.md](../03-development/synthetic-data-generator.md#composed-catalog) |
| `FIXTURES_CATALOG_MAPPING` | Mapping file (JSON) that binds the generator's names to another catalog | default empty; see [../03-development/synthetic-data-generator.md](../03-development/synthetic-data-generator.md#mapping-file) |
| `GITHUB_TOKEN` | Token that `importmap:audit` sends to the GitHub advisory API and the page editor to the GitHub repository API ([plugins on pages](../04-features/content/page-translations.md#plugins-on-pages)) | default empty: requests without a token, which GitHub limits to 60 per hour and IP. The weekly dependency audit passes the workflow token (#3400). A read-only token is enough |
| `TEST_TOKEN`, `TEST_DATABASE_SUFFIX` | Separate databases, caches and locks of parallel test runs and worktrees | set by ParaTest and `bin/worktree-init`; see [testing.md](../03-development/testing.md) |
| `KERNEL_CLASS` | Kernel of the PHPUnit kernel tests | `App\Kernel` in `.env.test` |
| `VAR_DUMPER_SERVER`, `SYMFONY_IDE` | Dump server and editor links of the debug tools | dev only |

## Secrets and rotation

Three secrets protect different data. Back them up together with `shared/.env.local`.

| Secret | Protects | Effect of a change |
|---|---|---|
| `APP_SECRET` | Sessions and remember-me cookies, login links, CSRF tokens, the hashes of failed sign-ins (kept 30 days), the IP, email and sign-in identifier hashes in rate limiter keys and log context (`KeyedHash`, #1982, #2017) | Users sign in again; open login links stop working; failed sign-ins of the current day may be counted as new identifiers; running rate limit windows start over and log hashes no longer match earlier entries. Safe to rotate once `APP_HASH_KEY` is set |
| `APP_HASH_KEY` | Case-ID hashes of allocations (duplicate detection on re-import), analytics user keys | Re-imports no longer match earlier cases and inflate the statistics; access statistics break their series. Do not change it |
| `APP_TWO_FACTOR_KEY` | TOTP secrets of two-factor authentication | Existing setups only accept backup codes (ADR 040) |

To rotate `APP_SECRET` (for example after a possible exposure, or when `app:check:environment` reports it too short):

1. Check that `APP_HASH_KEY` is set (`php bin/console app:check:environment --check-profile=prod`). If not, set it to the
   current `APP_SECRET` value first.
2. Generate a new value (`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`), write it to `shared/.env.local`, then
   clear the cache and restart the workers (`php bin/console cache:clear`, `systemctl --user restart messenger`).

## Application configuration (`app.yaml`)

Custom app settings in `config/packages/app.yaml` (via `AppExtension`):

| Key | Default | Purpose |
|-----|---------|---------|
| `app.title` | Collaborative IVENA statistics | Display name (override with `APP_TITLE`) |
| `app.short_title` | COIS | Short brand label |
| `app.content.default_locale` | `en` (`APP_CONTENT_DEFAULT_LOCALE`) | Language of a CMS page shown when its translation is missing (independent of the interface language) |
| `app.analytics.raw_retention_days` | `30` | Days of detailed `analytics_request` rows of the access statistics; the daily aggregation keeps the totals ([aggregation and retention](../04-features/analytics/aggregation-and-retention.md)). Formerly `ANALYTICS_RAW_RETENTION_DAYS` |
| `app.research.expect_read_only` | `true` | Application Health and the export refuse a research connection whose role could change data. Only the test environment turns it off, because the tests share the application user. Formerly `RESEARCH_EXPECT_READ_ONLY` |
| `app.blog.title` / `app.blog.description` | — | Blog metadata |
| `app.import.reject_writer` | `db` | Reject persistence: `db` or `csv` |
| `app.import.csv_reject_dir` | `var/import_rejects` | CSV reject output directory |
| `app.import.raw_data_retention.auto_purge` | `false` | Lets the daily job delete source files and rejected rows of imports after the retention period; off until v1.0 (#1574) |
| `app.import.raw_data_retention.retention_period` | `12M` | How long source files and rejected rows are kept after the upload: a number and `D`, `W`, `M` or `Y` (`90D`, `6W`, `1Y`) |
| `app.import.cycle.*` | `factor` 3, `delay_factor` 1.5, `floor_days` 7, `minimum_days` 30, `minimum_imports` 4, `history_months` 12; `rhythms.monthly` 30/45/90, `rhythms.quarterly` 91/120/182, `rhythms.yearly` 365/425/545 days (expected/delayed/overdue) | Overdue check of allocation uploads per hospital ([upload cycle check](../04-features/import/import-pipeline.md#upload-cycle-check)) |
| `app.encounter.data_prep.min_version` | `1.0.0` | Lowest data preparation tool version whose encounter files are accepted; older files are rejected as a whole ([encounter import](../04-features/encounter/README.md#import)) |
| `app.security.account_lock.enabled` | `false` | Locks sign-in with password for three hours after 20 wrong passwords per hour and account, and tells the owner (#1762). The login link and the password reset still work and lift the lock (#2506). Off, reaching the threshold is only logged as `security.login.account_lock_threshold_reached`. On in test. See [authentication.md](../04-features/user/authentication.md#account-lock) |
| `app.security.two_factor.required_for_admins` | `true` | Administrators must set up two-factor authentication before they can use the application and cannot switch it off (#1357, #1567, ADR 040). Always off in dev, demo and test; has no effect without `APP_TWO_FACTOR_KEY` |
| `app.registration.blocked_email_domains` | `.ru` | Domain suffixes that silently suppress registration (exact domain or TLD; case-insensitive, label-based; UI matches a successful registration) |
| `app.feedback.spam.*` | — | Feedback spam check: thresholds, limits, keywords ([feedback](../04-features/feedback/README.md#score)) |
| `app.feedback.spam.blocked_link_domains` | `telegra.ph` | Link hosts (and subdomains) that send a guest submission into quarantine on their own |
| `app.feedback.spam.patterns` | one pattern for "earn $… per month" | PCRE patterns with delimiters for clear spam; a match sends a guest submission into quarantine on its own (checked at container build) |
| `app.feedback.spam.history_days` | `30` | Window for repeated guest emails and repeated messages |
| `app.feedback.quarantine.retention_days` | `30` | Days after going into quarantine until quarantined feedback is deleted ([feedback](../04-features/feedback/README.md#retention-and-stored-data)) |
| `app.meta.copyright_start_year` | `2025` | Start year for footer copyright range (`© 2025–{current year}`) |
| `app.meta.uberspace_credit` | `true` (`APP_UBERSPACE_CREDIT`) | Shows "Hosted on Uberspace" with a link in the footer meta line; off leaves the item out. There is no setting for other hosters |
| `app.storage.thresholds.notice_percent` / `warning_percent` / `critical_percent` | `80` / `90` / `99` | Storage levels in percent of the capacity reference; must increase strictly and stay below 100 (checked at container build) |
| `app.storage.measurement_max_age_hours` | `36` | A storage measurement older than this is `stale` for Application Health |

See [../02-architecture/decisions/005-reject-writer-strategy.md](../02-architecture/decisions/005-reject-writer-strategy.md).

## Storage monitoring

Daily storage measurement, levels and alerts ([feature guide](../04-features/storage/README.md), [ADR 017](../02-architecture/decisions/017-storage-monitoring.md)):

- **Budget:** `STORAGE_BUDGET_BYTES` in `shared/.env.local`, e.g. `10737418240` for 10 GiB. Compared with files + database. The former `APP_ADMIN_STORAGE_LIMIT_BYTES` is no longer read (since v0.4).
- **Reference:** `STORAGE_CAPACITY_SOURCE=filesystem` compares the filesystem-wide usage with the filesystem size instead. On shared hosting this is the host disk, so keep `budget` there. Without plausible filesystem values the budget is used.
- **Levels:** `app.storage.thresholds.*` in `config/packages/app.yaml` (application configuration, not environment variables, so the container build can validate them). `exceeded` always starts at 100 %.
- **Freshness:** `app.storage.measurement_max_age_hours` decides when the health check reports `stale`.

## Database

- `default`: PostgreSQL (application data)
- Test database uses a suffix (`_test...`)

See also `config/packages/doctrine.yaml`.

## Messenger / queue

Transports (see `config/packages/messenger.yaml`):

- `async_priority_high`
- `async_priority_low`
- `async_mail`
- `scheduler_default`
- `failed`
- `sync`

Routing examples:

- Import dispatch → `async_priority_high`
- Statistics rebuild → `async_priority_low`
- Mail / notifier → `async_mail` in prod, sync in dev/test

Details: [../02-architecture/messenger-and-scheduler.md](../02-architecture/messenger-and-scheduler.md)

## External dependencies

- PostgreSQL
- Optional SMTP provider (`MAILER_DSN`)
- Optional Sentry

## `app:check:environment`

Validate environment variables before deployment:

```bash
php bin/console app:check:environment              # dev profile locally
php bin/console app:check:environment --check-profile=prod
make env-check
```

| Profile | Use case |
|---------|----------|
| `dev` (default in `APP_ENV=dev`) | Local development; failures become warnings |
| `prod` | Production deployment gate |
| `beta` | Same as prod plus required `SENTRY_DSN` |

Options:

- `--skip-database` — skip DB connectivity ping
- `--check-profile=prod` — production gate on server

`app:check:environment` prints status per variable but **never** prints secret values. Exit codes: `0` no check failed
(warnings allowed), `1` at least one check failed, `2` unknown profile.

It validates the configuration before a deploy. The running application's health (database, queues, scheduler,
storage, …) is checked by `app:check:health` ([health-check.md](../05-operations/health-check.md#console-appcheckhealth)).

Production verification checklist: [../05-operations/deployment.md](../05-operations/deployment.md#pre-deploy-verification)

## Operations-related configuration

- [../05-operations/deployment.md](../05-operations/deployment.md)
- [../05-operations/observability-sentry.md](../05-operations/observability-sentry.md)
- [../05-operations/content-security-policy.md](../05-operations/content-security-policy.md)
- [../05-operations/transactional-mail.md](../05-operations/transactional-mail.md)
