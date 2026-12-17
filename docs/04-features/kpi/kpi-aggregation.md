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
30 (default), 90 or 365 Berlin calendar days including today, or all data (`?period=30|90|365|all`, `KpiPeriod`;
other values fall back to 30). All data starts with the first day of the global `kpi_daily` rows. Every card and
chart follows the switch (#2656), with one exception: "Active users" always counts 30 days, because distinct users can
only be counted from the raw rows, which are kept for 30 days; the card says so when another period is selected.

Each card is compared with the period of the same length before it, which ends with the day before the current
period starts. The comparison line reads, for example, "+38.5 % vs. previous 90 days" and turns green or red
depending on which direction is better. When there is nothing to compare with, it reads
"No previous value to compare". All data has no previous period, so the cards show no comparison line, except
"Active users".

| Card | Value | Secondary line | Change |
|------|-------|----------------|--------|
| Active users | MAU: distinct users in the last 30 days | DAU (today) and WAU (last 7 days) | Relative change in percent against the stored MAU of the day 30 days ago ([rolling users](../analytics/aggregation-and-retention.md#rolling-weekly-and-monthly-users)); none until that day has a stored MAU |
| Active hospitals | Hospitals that participate today and were [active](#active-hospitals-in-a-period) on at least one day of the period | Number of hospitals that participate today | Difference in hospitals against the previous period, counted the same way |
| Records imported | Rows read minus rows rejected, from completed, partial and failed imports (global rows) | Rows read and number of imports | Relative change in percent, one decimal; none when the previous period has no imported records |
| Rejection rate | Rows rejected / rows read × 100, two decimals; "–" when no rows were read | Rows rejected of rows read | Difference in percentage points; none when one of the periods has no rows; lower is better |

- The section titles do not repeat the period; the switch shows it.
- The charts group the days of the period (`KpiPeriod::bucket()`, `CalendarBucket`, #2656): one point per day for 30
  days, per calendar week (Monday to Sunday, labelled with the Monday) for 90 days, per calendar month for 365 days and
  all data. A chart of all data that spans more than 36 calendar months (`CalendarBucket::MAX_MONTHS`) shows calendar
  years instead; each chart decides this for its own data, so the charts of all data can use different units. The
  first and the last group can be partial; an average is taken over their days inside the period.
- Below the cards, the usage trend sits next to the imports chart, with a link to the usage analytics below it. Days
  without a counted value are null: they leave a gap and are left out of an average. All data starts with the first
  aggregated analytics day.

  | Grouping | Lines |
  |----------|-------|
  | Day | DAU, WAU and MAU of the day |
  | Week | Average DAU of the week (one decimal), and the users of the week: the stored WAU of its Sunday, which counts exactly the distinct users of that week; none for the current week |
  | Month | Average DAU of the month (one decimal), and the users in the month: the distinct users of the calendar month (#2695), stored for an ended month and counted to date for the current one; a month that could not be counted is a gap |
  | Year | Average DAU of the year (one decimal) |

  The lines share one axis while they are close together. When the largest value of the last line is more than four
  times the largest value of the others (`MAU_OWN_AXIS_RATIO` in `assets/lib/usage-trend-axes.js`), it moves to a
  second axis on the right, titled with its series name, and the legend adds "(right axis)" (#2112). The tooltip
  shows all values.
- The imports chart shows imported and rejected records per day as stacked bars and the rejection rate as a line. A
  week or month shows the average per day of its days, rounded, and the rate of its summed rows; a day, week or month
  without rows read has no rate. The chart and its link below it open the
  [import quality page](../import/import-quality-page.md) (#2113) with the same period; that page has no "all data"
  period, so all data opens its 365 days.
- The sign-in card in the operations row follows the switch, too: the finished days of the period, for all data every
  stored daily row (kept for one year), one bar per day, week or month with the sum of its attempts; see
  [authentication.md](../user/authentication.md#failed-sign-in-counters).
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

### Active hospitals in a period

A participating hospital is active on a day when its [upload cycle](../import/import-pipeline.md#upload-cycle-check)
(chosen submission rhythm, else the derived cycle; ADR 051) is on track or delayed on that day, not late. A
participating hospital without a cycle assessment (no chosen rhythm and fewer than `minimum_imports` imports, or a
chosen rhythm without any import) is active on a day when it has a `kpi_daily` row with at least one successful import
(completed or partial) in the 30 Berlin calendar days before that day (#2111).

A hospital is active in the period when it was active on at least one day of it (#2656). A hospital only changes from
active to late without a delivery, never back, so `ActiveHospitalCounter::countInPeriod()` counts a participating
hospital when

1. it delivered in the period: a completed or partial allocation import uploaded from the first day up to the end of
   the last day, or
2. it was active at the start of the first day: `ImportCycleMonitor::assessmentsAsOf()` assesses the cycle from the
   imports uploaded before that moment (derived cycle from the 12 months before it), or, without an assessment, it had
   a successful import in the 30 days before the first day.

Late phases inside the period do not matter: a monthly hospital with a gap that imported two days ago is active, and
a yearly hospital whose last delivery was 360 days ago is active for the 365-day period.

Limits: the submission rhythm and the participation have no history (`hospital.submission_rhythm`,
`hospital.is_participating`), so past days are assessed with today's rhythm, and only hospitals that participate
today count. The previous period is counted the same way. The platform figures of the monthly data import reminder
keep today's status (`ActiveHospitalCounter::count()`).

## Frontend

Admin KPI dashboard uses entrypoint `admin-kpi` in `importmap.php`.
