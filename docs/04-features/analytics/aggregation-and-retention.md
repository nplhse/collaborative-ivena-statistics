# Analytics aggregation and retention

**Audience:** Developers and operators running usage-analytics rollups.

Related: [usage-analytics.md](usage-analytics.md), [../../02-architecture/messenger-and-scheduler.md](../../02-architecture/messenger-and-scheduler.md)

## Two-stage model

| Window | Storage |
|--------|---------|
| Last 30 calendar days plus today (default) | Detailed rows in `analytics_request` |
| Older completed days | Daily aggregate tables only |

**Retention:** raw rows are deleted after `app.analytics.raw_retention_days` (default 30), and only for
days with a successful aggregation run. Daily aggregate tables are kept indefinitely; nothing deletes
them, so long-term totals such as the [counted accesses](#counted-accesses-per-day) stay available.

A calendar **day** is always **Europe/Berlin** (`00:00` inclusive to next `00:00` exclusive), matching request collection (`TIMESTAMP WITHOUT TIME ZONE` stored as naive Berlin time).

## Daily aggregation

`AnalyticsDailyAggregationService` is idempotent per day:

1. Deletes existing aggregate rows and the run marker for that date
2. Rebuilds daily statistics from raw rows in the Berlin day window
3. Writes `analytics_aggregation_run` (including empty days with a raw request count of 0)

A day that already has a run marker but no raw rows left (raw data deleted by retention) is **not**
rebuilt: its aggregates and marker stay unchanged, and the command reports it as "kept unchanged".
Re-running `app:analytics:aggregate --from/--to/--days --apply` over older days is therefore safe and never
replaces historical totals with zeros.

Only **completed** days are aggregated by the scheduler (yesterday and catch-up). The current day is never rolled up automatically.

### Tables

| Table | Grain | Additive measures |
|-------|-------|-------------------|
| `analytics_aggregation_run` | date | Marker required before raw cleanup |
| `analytics_request_daily` | date + area + route + auth + role | request counts |
| `analytics_uniques_daily` | date | daily distinct users/visitors/sessions (not summable across days) |
| `analytics_access_daily` | date + auth | counted accesses (page views, [definition](usage-analytics.md#counted-accesses)); only for counted days, see below |
| `analytics_active_users_daily` | date | rolling WAU (7 days) and MAU (30 days) ending with the day; see [below](#rolling-weekly-and-monthly-users) |

### Counted accesses per day

`analytics_access_daily` holds the counted accesses of a day, one row for signed-in and one for
anonymous requests. A day has these two rows exactly when its accesses could be counted, also when
both counts are zero, so a day without rows is outside the counted period, not a day without accesses:

- A day with requests gets rows only when **every** request of the day has `counted_access` set.
  A day with unclassified requests (recorded before the flag, not yet backfilled) gets no rows; the
  command reports it.
- A day without requests gets zero rows only when an earlier day already has rows, i.e. after the
  counting started. Empty days before that (for example markers written before tracking began)
  stay outside the counted period.
- The counting starts at the first day with rows. Aggregate days in ascending order, as the
  scheduler and `--days` do, so that empty days after the start get their zero rows.

The rows follow the same idempotency and retention rules as the other tables: rebuilt with the
day while raw rows exist, kept unchanged once the raw rows are deleted, never deleted by retention.

### Rolling weekly and monthly users

`analytics_active_users_daily` stores, per day, the distinct users of the 7 days (WAU) and of the 30 days (MAU)
ending with that day (#1322). Distinct users cannot be added up from daily counts, so both values are counted
from the raw rows when the day is aggregated:

- A window is counted only when it starts on or after the retention cutoff (today minus
  `app.analytics.raw_retention_days`). Older raw days may be deleted already, and counting without them would
  understate the users. With the default of 30 days, the nightly run of yesterday counts both windows;
  re-aggregating older days counts at most the WAU.
- A window that cannot be counted is left as it is: a stored value is never replaced by an incomplete one, and
  a day where neither window can be counted gets no row.
- The rows are not part of the day's rebuild (`AnalyticsDailyAggregateStore::deleteByDate()`) and are never
  deleted by retention.

A day that the scheduler misses and catches up later gets no MAU, because its window starts before the cutoff
by then. The usage trend shows such a day as a gap.

## What reporting uses

Admin Usage Analytics views keep their existing 7-/30-day windows.

| Metric | Source |
|--------|--------|
| Request counts, feature areas, top routes, auth split | Aggregate tables for completed days with a run marker, plus raw rows for today and any unaggregated gaps |
| DAU/WAU/MAU, sessions | Raw tables (not reconstructable from daily counts) |
| Usage trend on the admin dashboard (selected period; all data from the first aggregated day) | `analytics_uniques_daily` (DAU) and `analytics_active_users_daily` (WAU/MAU) for aggregated days, raw rows for today |
| Previous MAU on the admin users card | `analytics_active_users_daily.mau` of the day 30 days ago |
| Accesses page (total, years, months) | `analytics_access_daily` for days with rows, plus raw rows for days without rows when all their requests are classified (today, days not aggregated yet); never both for one day |

Failed aggregation never deletes the corresponding raw day, so those metrics stay available until the day is successfully rolled up.

## Scheduled job

`AnalyticsScheduleContribution` dispatches `AggregateDailyAnalyticsMessage` at **02:15 Europe/Berlin**.

`AnalyticsScheduledAggregationService`:

1. Aggregates yesterday
2. Catch-up: up to 30 older completed days that still have raw data and no marker
3. Deletes raw rows for days with a success marker older than `app.analytics.raw_retention_days`

Requires a worker consuming `scheduler_default`. Locally: `make consume`.

## Manual command

```bash
php bin/console app:analytics:aggregate                    # preview: days to aggregate and raw rows the cleanup would delete
php bin/console app:analytics:aggregate --apply            # yesterday, then cleanup
php bin/console app:analytics:aggregate --from=2026-09-01 --to=2026-09-01 --apply
php bin/console app:analytics:aggregate --days=90 --no-cleanup --apply
php bin/console app:analytics:aggregate --cleanup-only     # preview of the cleanup alone
```

| Option | Default | Description |
|--------|---------|-------------|
| `--from` | — | First day (`YYYY-MM-DD`, Europe/Berlin); without `--to` the range runs through yesterday |
| `--to` | — | Last day, inclusive; needs `--from` |
| `--days` | 1 | Without `--from`: range ending yesterday (1–366) |
| `--no-cleanup` | false | Skip raw deletion |
| `--cleanup-only` | false | Only retention cleanup (no `--from`, `--to` or `--days`) |
| `--apply` | false | Write the aggregates and delete expired raw rows; without it both are only previewed |

First deploy: run `app:analytics:aggregate --days=… --apply` to backfill existing history, then let the scheduler catch up and purge.

## Configuration

`app.analytics.raw_retention_days` (default `30`) in `config/packages/app.yaml`, a project rule without an
environment variable (formerly `ANALYTICS_RAW_RETENTION_DAYS`, #551).

## Message handler

`AggregateDailyAnalyticsMessageHandler` acquires lock `analytics-scheduled-aggregation` and delegates to `AnalyticsScheduledAggregationRunnerInterface`.

Messenger routing: `async_priority_low` (sync in `test`).
