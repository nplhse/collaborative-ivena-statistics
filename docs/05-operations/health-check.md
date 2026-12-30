# Health check

`GET /health` is a public endpoint (no login) that returns slim JSON for uptime monitoring. The route is stateless
(#1685): it uses no session and sets no cookie, and no cookie consent or analytics is read before it, so with the
database down it still answers `unhealthy` with 503.

Related: [observability-sentry.md](observability-sentry.md), [deployment.md](deployment.md), [troubleshooting.md](troubleshooting.md)

## Response statuses

| `status` | HTTP | Meaning |
|--------|------|---------|
| `healthy` | 200 | Database reachable, no failed Messenger messages, queues and scheduler jobs fine, storage fine |
| `degraded` | 200 | Database OK, but the failed queue has messages, a queue falls behind, many messages are retried, a scheduler job is overdue or its last run failed, or storage is at `warning`, `stale`, `unavailable` or `incomplete`. Check the Admin ops dashboard |
| `unhealthy` | 503 | Database unreachable, processing stalled, a queue far behind, a scheduler job overdue by more than twice its interval, or storage `critical` / `exceeded` |
| `maintenance` | 503 | The maintenance mode is on, whatever the other checks say. The response has `Retry-After: 300` ([ADR 056](../02-architecture/decisions/056-health-status-in-sentry.md)) |

The overall status is the worst of all checks, except during a maintenance. Public JSON includes only `status`, `checks.database` and `checks.storage` (no app `version`, no Messenger or scheduler details, no sizes or paths). Full details remain available in the Admin ops dashboard.

Example:

```bash
curl -sS https://<host>/health | jq
# { "status": "healthy", "checks": { "database": "ok", "storage": "ok" } }
```

## Checks

| Check | Public | Source |
|-------|--------|--------|
| `database` | yes | `SELECT 1`. If it fails, no other check runs (`messenger_failed` shows `skipped`) |
| `messenger_failed` | no | Rows in the `failed` Messenger queue |
| `storage` | yes | Latest stored storage measurement (ADR 017), one indexed query, no filesystem scan |
| `messenger_backlog` | no | Oldest message ready to be handled (ADR 019) |
| `messenger_stalled` | no | Ready messages without any handling attempt (ADR 019) |
| `messenger_retries` | no | Retry rate of the last 24 hours (ADR 019) |
| `scheduled_jobs` | no | Last finished run of every scheduler job (ADR 019) |
| `media` | no | Latest stored media integrity check (ADR 039), one query: `ok`, `unchecked` before the first run (healthy), or `missing=<n> damaged=<n>` (degraded). Details: `php bin/console app:media:verify` ([media storage](../04-features/content/media-storage.md#integrity-check)) |

| `two_factor` | no | Two-factor key (ADR 040), at most two queries: `ok`, `disabled` without `APP_TWO_FACTOR_KEY` and without users of it (healthy), `missing_key users=<n>` or `key_mismatch` when accounts use two-factor authentication but their secrets cannot be decrypted (degraded; their codes fail, backup codes work) |
| `maintenance` | no | Maintenance mode flag (#1680, [ADR 046](../02-architecture/decisions/046-maintenance-mode-by-flag-file.md)), no query: `off` (healthy) or `on` (degraded in the admin dashboard and `app:check:health`), so a mode left on after a deploy shows up. `/health` stays reachable during the maintenance and answers 503 with the status `maintenance` ([maintenance mode](deployment.md#maintenance-mode)) |
| `plugins` | no | Executed migrations (#2873, [ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md#removal-of-a-plugin)), one query: `ok`, or `removed, data not purged: <namespaces>` (degraded) while a plugin is removed with its data kept. The page "Plugins" lists the data; reinstall the plugin or purge its data ([plugins](plugins.md#removing-a-plugin)) |
| `research_export` | no | Export connection of data extract requests (ADR 045), one query: `read_only` or `disabled` without `RESEARCH_DATABASE_URL` (healthy), `writable` when its role could change data, `unrestricted` when it can read more than the allowlist (run `app:research:grant-export-access --apply`, #1636) or `unreachable` when it fails (degraded). Details: [data extract requests](../04-features/research/README.md#export-connection) |

Further checks come from services implementing `App\Shared\Application\Health\HealthCheckContributorInterface` (autoconfigured tag `app.health_check_contributor`). They run after the database check, in container order, and only mark themselves public when their value is a plain status string.

### Storage states

The storage check reads the latest row of `storage_measurement`, written daily at 03:30 Europe/Berlin by the scheduler or by hand with `php bin/console app:storage:analyze --apply`.

| `checks.storage` | Health | Meaning |
|------------------|--------|---------|
| `ok` | healthy | Level `normal` (below 80 % of the capacity reference) |
| `notice` | healthy | Level `notice` (from 80 %) |
| `not_configured` | healthy | Measured, but there is no capacity reference (no budget, no filesystem total) |
| `warning` | degraded | Level `warning` (from 90 %) |
| `incomplete` | degraded | Latest measurement has no total because the file walk or the database size failed |
| `stale` | degraded | Latest measurement is older than `app.storage.measurement_max_age_hours` (default 36). An old measurement is never reported as healthy, whatever its level |
| `unavailable` | degraded | No measurement at all (fresh install, scheduler not running) |
| `critical` | unhealthy (503) | Level `critical` (from 99 %) |
| `exceeded` | unhealthy (503) | Level `exceeded` (100 % or more) |

Thresholds are configured in `config/packages/app.yaml` (`app.storage.thresholds.*`). The Admin health card shows the storage item with usage, capacity and its source, remaining percentage, level and measurement time, and links to the storage details.

### Messenger and scheduler checks

Limits are configured under `app.messenger_monitoring.health` and `app.job_runs.<job>.overdue_after_minutes`; the values below are the defaults. "Ready" means in a queue other than `failed`, not delayed and not in progress. An empty queue or an idle worker is never a failure. With a transport other than the default Doctrine one, `messenger_backlog` and `messenger_stalled` are `degraded` with the value `unknown: the queues cannot be read` ([other transports](../02-architecture/messenger-and-scheduler.md#other-transports)).

| Check | `degraded` | `unhealthy` |
|-------|------------|-------------|
| `messenger_backlog` | oldest ready message waits more than 30 min | more than 120 min |
| `messenger_stalled` | – | ready messages older than 15 min and no handling attempt for 15 min (worker stopped) |
| `messenger_retries` | more than 10 % of the attempts of the last 24 h were retried (from 20 attempts on) | – |
| `scheduled_jobs` | a job has no finished run within its interval, or its last run failed | a job has no finished run within twice its interval |

The value is `ok` or a short reason, for example `oldest message waits 45 min (low)` or `overdue: kpi_daily (9 h)`. A skipped run counts as a run. A job that never ran counts from the oldest `job_run` row or from the last Doctrine migration (`doctrine_migration_versions.executed_at`), whichever is later, so a job that a release adds is not overdue right after its deploy (#1562). A release that adds a scheduled job therefore also ships a migration, or `scheduled_jobs` may be `degraded` or `unhealthy` until the new job first runs. Runbooks: [messenger-monitoring.md](messenger-monitoring.md#runbooks).

## Console: `app:check:health`

`php bin/console app:check:health` runs the same checks through the same `HealthCheckService` on the server itself,
without an HTTP request. It is read-only and repairs nothing.

Unlike the public endpoint, the console shows every check with its status and value and the application version, like
the Admin ops dashboard; the endpoint keeps its slim payload. A check that could not run is shown as `not executed`:
with the database unreachable, `messenger_failed` and all contributed checks do not run.

```bash
php bin/console app:check:health                # table and overall status
php bin/console app:check:health --format=json  # status, version, checks_skipped, checks.<key>.status|result
```

| Exit code | Meaning |
|-----------|---------|
| `0` | `healthy` |
| `1` | `degraded` |
| `2` | `unhealthy` (the endpoint answers 503) |
| `3` | unknown `--format` |

`app:check:environment` validates the configuration before a deploy
([configuration.md](../06-reference/configuration.md#appcheckenvironment)); `app:check:health` checks the running
application. They share only the database reachability check.

The admin page **System diagnostics** shows the same checks together with versions, PHP extensions and configuration,
database and writable directories ([troubleshooting.md](troubleshooting.md#system-diagnostics-in-the-admin-backend)).

## Uptime monitoring

For external uptime monitoring (Sentry Uptime or similar), point the monitor at `<DEFAULT_URI>/health` and expect HTTP **200**.

| Condition | Uptime alert |
|-----------|--------------|
| Timeout or connection failure | yes |
| HTTP **503** (`unhealthy`: database down, processing stalled, backlog or scheduler job far behind, or storage `critical` / `exceeded`) | yes |
| HTTP **503** with `"status": "maintenance"` (planned maintenance) | yes, when it lasts longer than the failure tolerance (3 failed checks in a row) |
| HTTP **200** with `"status": "degraded"` | no; the [health watch](observability-sentry.md#health-watch) opens a Sentry issue per failing check |

Sentry Uptime looks only at the HTTP status; it does not parse the JSON body. An uptime issue during a planned
maintenance shows `maintenance` in the response of the failed checks, and the switch is logged as
`maintenance.enabled` and `maintenance.disabled` in Sentry Logs. Resolve the issue after the maintenance.

`degraded` means the app is up but the failed queue has messages, background processing falls behind or storage needs attention. Investigate with `php bin/console messenger:failed:show` or the Admin ops panel.

## Runbook: `degraded` or failed queue entries

Use this when `/health` returns `degraded` or when routine checks show failed messages.

1. Inspect failed messages from the current release ([paths on the server](deployment.md#paths-on-the-server)):
   ```bash
   cd <deploy_path>/current
   php bin/console messenger:failed:show
   ```
2. Identify the failing message class and error details.
3. Fix the underlying cause (for example env/config mismatch, temporary dependency outage, or bad payload source).
4. Retry safe messages. Failed mail keeps its recipient: drop mail to accounts removed in the meantime with
   `messenger:failed:remove <id>` before retrying
   ([personal data inventory](../04-features/user/personal-data-inventory.md#outside-the-database)):
   ```bash
   php bin/console messenger:failed:retry
   ```
5. Re-check queue and health status:
   ```bash
   php bin/console messenger:failed:show
   curl -sS https://<host>/health | jq
   ```

If failures keep reappearing, escalate as an incident and keep the failed queue under active observation until stable.

## Runbook: storage `stale`, `unavailable` or `incomplete`

1. Check that the scheduler worker runs (the daily measurement is a scheduled message).
2. Measure by hand and look at the output for failed parts:
   ```bash
   cd <deploy_path>/current
   php bin/console app:storage:analyze --apply
   ```
3. Re-check `curl -sS https://<host>/health | jq`.

For `warning`, `critical` or `exceeded`, free space (old releases, leftover imports or media) or raise the budget (`STORAGE_BUDGET_BYTES`).

### Sentry Uptime setup

1. Open **Alerts** → **Uptime Monitors** → create monitor.
2. URL: `<DEFAULT_URI>/health` (same value as `DEFAULT_URI` in `shared/.env.local`).
3. Interval: e.g. every minute (production) or every 5 minutes.
4. Expected HTTP status: **200** (the default: any 2xx).
5. Failure tolerance: keep the default of 3 failed checks in a row. With a check every minute, the maintenance of a
   regular deploy (usually less than 3 minutes) then opens no issue.

Details: [observability-sentry.md](observability-sentry.md#uptime-monitoring)
