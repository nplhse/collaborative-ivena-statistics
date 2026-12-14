# KPI aggregation

The `Kpi` bounded context aggregates daily metrics into the `kpi_daily` table for the admin KPI dashboard.

Related: [../../02-architecture/messenger-and-scheduler.md](../../02-architecture/messenger-and-scheduler.md), [../../05-operations/messenger-workers.md](../../05-operations/messenger-workers.md)

## Data model

- Entity: `KpiDaily` (`src/Kpi/Domain/Entity/KpiDaily.php`)
- Repository: `KpiDailyRepository`

## Aggregation service

`KpiAggregationService` is idempotent per day:

1. Deletes existing `kpi_daily` rows for the target date(s)
2. Aggregates via `KpiDayAggregationQuery` (per hospital + global)
3. Counts only finished imports: completed, partial and failed. Pending and running imports are not final yet;
   cancelled imports never count, neither as imports nor with their rows (#1912)

## Scheduled aggregation

`KpiScheduleContribution` registers `GenerateDailyKpisMessage` every 6 hours (`0 */6 * * *`) on the shared `DefaultScheduleProvider`.

`KpiScheduledAggregationService` aggregates **yesterday and today** (Europe/Berlin timezone).

Requires a running worker consuming `scheduler_default`. Locally: `make consume`.

## Manual command

```bash
php bin/console app:kpi:aggregate                                       # preview: which days it would aggregate
php bin/console app:kpi:aggregate --apply                               # last 30 days ending yesterday
php bin/console app:kpi:aggregate --from=2025-06-01 --to=2025-06-01 --apply
php bin/console app:kpi:aggregate --days=365 --apply
```

| Option | Default | Description |
|--------|---------|-------------|
| `--from` | — | First day (`YYYY-MM-DD`, Europe/Berlin); without `--to` the range runs through yesterday |
| `--to` | — | Last day, inclusive; needs `--from` |
| `--days` | 30 | Without `--from`: range ending yesterday (1–366); use 365 to backfill every admin dashboard period (30, 90, 365 days) |
| `--apply` | false | Write the aggregates; without it the command only lists the days |

## Message handler

`GenerateDailyKpisMessageHandler` acquires lock `kpi-scheduled-aggregation` and delegates to `KpiScheduledAggregationRunnerInterface`.

Messenger routing: `async_priority_low` (sync in `test`).

## Admin KPI row

The admin dashboard (`/admin`) shows four cards. A switch next to the section title selects the period: the last
30 (default), 90 or 365 Berlin calendar days including today (`?period=30|90|365`; other values fall back to 30).
Each card is compared with the period of the same length before it, which ends with the day before the current
period starts. The comparison line reads, for example, "+38.5 % vs. previous 90 days" and turns green or red
depending on which direction is better. When there is nothing to compare with, it reads
"No previous value to compare". "Active users" always counts 30 days (raw rows are kept for 30 days only) and
says so when another period is selected. "Active hospitals" is today's status, ignores the switch, says "status today"
when another period than 30 days is selected, and has no comparison line (#2111).

| Card | Value | Secondary line | Change |
|------|-------|----------------|--------|
| Active users | MAU: distinct users in the last 30 days | DAU (today) and WAU (last 7 days) | Relative change in percent against the stored MAU of the day 30 days ago ([rolling users](../analytics/aggregation-and-retention.md#rolling-weekly-and-monthly-users)); none until that day has a stored MAU |
| Active hospitals | Hospitals that participate today and whose [upload cycle](../import/import-pipeline.md#upload-cycle-check) is on track or delayed today, not late (chosen rhythm, else the derived cycle; `ImportCycleMonitor`). A participating hospital without a cycle assessment (no chosen rhythm and fewer than `minimum_imports` imports, or a chosen rhythm without any import) counts when it has a `kpi_daily` row with at least one successful import (completed or partial) in the last 30 Berlin calendar days including today (`ActiveHospitalCounter`, #2111) | Number of hospitals that participate today | None (today's status) |
| Records imported | Rows read minus rows rejected, from completed, partial and failed imports (global rows) | Rows read and number of imports | Relative change in percent, one decimal; none when the previous period has no imported records |
| Rejection rate | Rows rejected / rows read × 100, two decimals; "–" when no rows were read | Rows rejected of rows read | Difference in percentage points; none when one of the periods has no rows; lower is better |

- Below the cards, the usage trend shows DAU, WAU and MAU per day for the last 90 days (independent of the
  switch), next to the imports chart. The three lines share one axis while they are close together. When the largest
  MAU value is more than four times the largest DAU or WAU value (`MAU_OWN_AXIS_RATIO` in
  `assets/lib/usage-trend-axes.js`, i.e. WAU would use less than a quarter of a shared axis), MAU moves to a second
  axis on the right, titled with the MAU series name, and the legend adds "(right axis)" to the MAU series (#2112). The tooltip shows all three values. The imports chart follows the switch: imported and rejected records per
  day as stacked bars and the daily rejection rate as a line; a day without rows read has no rate. The chart and its title open the [import quality page](../import/import-quality-page.md) (#2113) with the same period. Days without a counted value leave a gap; the line fills up as the nightly aggregation adds days.
- Users come from the usage analytics ([usage-analytics.md](../analytics/usage-analytics.md)), the other cards from
  the global or per-hospital `kpi_daily` rows (`KpiDailyRepository`). Days without a row count as zero.
- Imports are counted on the day they were created, so a running import shows up after the next aggregation.
- Cancelled imports are left out of every card and chart: they are not counted as imports, and their rows count
  neither as read nor as rejected (#1912). A day or a hospital with only cancelled imports gets no `kpi_daily` row.
  Days aggregated before this rule still contain cancelled imports until they are aggregated again
  (`app:kpi:aggregate --days=365 --apply` covers every dashboard period, older days with `--from`/`--to`; see
  [Manual command](#manual-command)).
- Hospitals that do not participate can still import; they count towards "Records imported" and "Rejection rate",
  but not towards "Active hospitals".

## Frontend

Admin KPI dashboard uses entrypoint `admin-kpi` in `importmap.php`.
