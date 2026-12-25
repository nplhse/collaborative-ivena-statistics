# Data quality indicator (statistics)

Statistics pages with **scope** and **period** filters show a **Data Quality** badge in the breadcrumb row. It answers:

> How trustworthy are the deployment statistics for the active scope and period?

On the Insights indication dashboard, evaluation is additionally limited to the selected indication. Everywhere else, all allocations in the scope and period are considered.

The badge uses a three-level traffic light (`LOW` / `MEDIUM` / `HIGH`). Clicking it opens an offcanvas drawer with per-dimension scores, short explanations, and optional detail panels.

This is a **read-side transparency feature**. It does not block access to statistics or change query results.

## Where it appears

| Page | Route | `indicationId` |
|---|---|---|
| Overview | `/statistics/` | — (scope-wide) |
| Insights overview | `/statistics/insights` | — |
| Insights dimension directory | `/statistics/insights/{dimension}` | — |
| Insights detail | `/statistics/insights/{dimension}/{id}` | indication id only for the indications dimension |
| Case Flow | `/statistics/case-flow` | — |
| Top Lists | `/statistics/top-lists`, `/statistics/top-lists/{report}` | — |
| Reports | `/statistics/reports` | Report catalog; open a type e.g. `/statistics/reports/monthly` |
| Analysis library / explorer | `/statistics/analysis/*` | — |
| Closed-department assignments | `/statistics/closed-department-assignments` | — |

**Excluded:** Hospital Population (`/statistics/hospital-population` and section URLs under that path) — no scope/period filter context.

Pages with extra filters (comparison scope in benchmarking, analytics dimensions) still show **scope + period** quality only, not filter-specific quality.

## Progressive loading

The overview dashboard (`/statistics/`) and closed-department assignments (`/statistics/closed-department-assignments`) do **not** compute the data-quality report in the initial HTML response. Instead:

1. The page renders a placeholder indicator button and an empty offcanvas drawer shell.
2. A Stimulus controller (`data-quality-indicator`) prefetches `/statistics/data-quality/drawer` in the background via `requestIdleCallback` (with a short `setTimeout` fallback).
3. When the response arrives, the overall badge (`HIGH` / `MEDIUM` / `LOW`) is filled in; the HTML is cached for the drawer.
4. Opening the drawer reuses the cached HTML when available, so the first open does not trigger a second request.

All other statistics pages still render the full report synchronously in the controller.

## Scope and inputs

Evaluation uses the same scope and period as the page header controls:

| Input | Source |
|---|---|
| Scope | `StatisticsFilter` (public, hospital, state, dispatch area, cohort, my hospitals) |
| Period | Overview/dashboard period resolver |
| Indication | Route parameter on indication dashboard only; omitted elsewhere |

Two hospital sets are derived:

| Set | Definition |
|---|---|
| **Population** | All hospitals in the organisational scope, loaded from the `Hospital` entity (`DataQualityPopulationResolver` → `DataQualityHospitalPopulationQuery`) |
| **Participants** | Hospitals with at least one matching row in `allocation_stats_projection` for scope + period (+ indication when set) (`DataQualityParticipantHospitalIdsQuery`) |

Population snapshots carry `size`, `careLevel` (tier), `urbanity` (location), and `landkreis` for representativeness and subgroup checks.

## Dimensions

The first four dimensions are scored independently, then combined into an overall level. The fifth one, the temporal data
coverage, limits the overall level and does not enter the average.

### 1. Coverage

Share of population hospitals that contributed data in the selected period (and indication, when set).

| Level | Threshold |
|---|---|
| LOW | &lt; 20 % |
| MEDIUM | 20 % – 89.9 % |
| HIGH | ≥ 90 % |

### 2. Representativeness

Compares the **distribution** of participating hospitals to the population across four sub-dimensions:

- hospital size
- care level (tier)
- urbanity (location)
- Landkreis

For each sub-dimension the calculator measures **total variation distance (TVD)** between population and participant category shares (reported as `0.5 × Σ|Δshare|`).

| Level | TVD per sub-dimension |
|---|---|
| HIGH | &lt; 0.10 |
| MEDIUM | 0.10 – 0.24 |
| LOW | ≥ 0.25 |

**Cap rule:** if any sub-dimension is not `HIGH`, the representativeness dimension cannot be `HIGH` (maximum `MEDIUM`).

Populations with fewer than five hospitals are still evaluated, but individual sub-dimension rows are flagged as based on a small base.

### 3. Subgroup support

Checks whether enough participants exist in relevant hospital **profile cells**:

- size × care level (12 cells: Small/Medium/Large × Basic/Extended/Full/unknown)
- urbanity × care level (12 cells: Urban/Mixed/Rural × Basic/Extended/Full/unknown)

A cell is **supported** when participant count ≥ `min(5, population in cell)` (adaptive minimum).

Each hospital of the population is assigned to two cells: one for its size and one for its urbanity, each combined with its care level. A missing care level belongs to the `unknown` cells. The rating uses the share of supported **assignments**:

| Part | Definition |
|---|---|
| Numerator | Hospitals of the population in supported cells, added up over all cells. A hospital counts once for each of its cells that is supported |
| Denominator | All assignments, which is twice the number of hospitals in the population |

The value lies between 0 and 100 %. Large cells have more weight than small ones. Example: 10 hospitals have 20 assignments. 6 of them are large, urban and have full care, and 5 of these 6 participate. Both cells of these 6 hospitals are supported, all other cells are not. The share is 12 of 20 = 60 %, so the level is MEDIUM.

For **narrow scopes** with fewer than five populated cells, rating switches to the share of supported **cells** instead (so small scopes are not unfairly penalised). The drawer always shows the share that the level is based on.

| Level | Supported share |
|---|---|
| LOW | &lt; 50 % |
| MEDIUM | 50 % – 79 % |
| HIGH | ≥ 80 % |

Weak cells are listed in the drawer accordion.

### 4. Allocation volume

Among participating hospitals, how many have enough allocation rows to stabilise rates and comparisons?

| Level | Share of participants with ≥ 100 allocations |
|---|---|
| LOW | &lt; 50 % |
| MEDIUM | 50 % – 79 % |
| HIGH | ≥ 80 % |

The drawer shows the total allocations, the participating hospitals and the mean per hospital. Administrators also see the median, the share of hospitals with a sufficient volume (x / N) and the histogram of hospitals per volume band (0–24, 25–99, 100–249, 250+); in a small scope these describe single hospitals, so other viewers do not get them, also not in the dimension summary or the explanation (#1860, #2009, `DataQualityReport::$showsHospitalVolumes`). The
total and the mean are the page's figures: for other viewers they follow the
[comparison rule](statistics-filter-and-scope.md#comparison-rule-after-all-filters-1857) on the drawer's own counts per
hospital and show "—" when the result fails it, also when the drawer is called directly (#2795,
`DataQualityReport::$showsAllocationTotals`). The participating hospitals stay, as in the coverage dimension.

### 5. Temporal data coverage

For which part of the period data was delivered (#3004). It does not show that every case of a month is included.

| Rule | Definition |
|---|---|
| Population | Hospitals of the scope with at least one allocation in the period. The indication filter is ignored, so a rare indication does not lower the value. Hospitals without any data in the period are part of the coverage dimension |
| Period | The chosen period, up to the last day that is due. For the whole period, it starts with the first data of these hospitals |
| Last day that is due | The end of the period before last of the hospital's [submission rhythm](../allocation/my-hospitals.md#submission-rhythm) (ADR 051), monthly without a chosen rhythm: on 6 December 2026 the 31 October 2026, 30 June 2026 or 31 December 2024. This also holds for a finished period, so November 2026 is not due on 6 December |
| Denominator | All days of this period, added up over the hospitals. The days before a hospital joined count as not covered |
| Numerator | The days covered by the export period of a completed or partial allocation import. Overlapping imports count once. Without an export period, the days from the first to the last record of the import count. A day in the export period counts also without cases |
| Short gaps | IVENA files carry no export period, so it is usually derived from the first and the last record. A gap between two imports counts only when the hospital would normally have recorded at least 5 allocations in it, as for the [time series](statistics-filter-and-scope.md#time-series-data-levels-2997) |

| Level | Covered days |
|---|---|
| LOW | &lt; 50 % |
| MEDIUM | 50 % – 89.9 % |
| HIGH | ≥ 90 % |

Example: two hospitals, the year 2025. One delivered the whole year, the other January to June. The value is
(365 + 181) of 730 days = 74.8 %, so the level is MEDIUM.

When no day is due yet, the dimension shows "n/a" and does not change the overall level.

**Limits:** months that are missing inside one import file count as covered. *My hospitals* does not count an imported
month without allocations as covered ([monthly coverage](../allocation/my-hospitals.md#monthly-coverage)); this dimension
does. Long periods often get MEDIUM or LOW when hospitals joined later.

**Who sees it** ([ADR 058](../../02-architecture/decisions/058-differencing-between-published-results.md#temporal-data-coverage-in-the-data-quality-rating-3004)),
also when the drawer is called directly:

| Viewer | Sees |
|---|---|
| Administrators, and viewers whose scope contains only their own hospitals | level, percentage and days |
| Others, if the scope and period pass the comparison rule and the remainder check (`ComparisonPrivacyGate`) | level only |
| Others, if not | no level. The overall level leaves the dimension out, and a note says so, with and without gaps (`DataQualityReport::$includesTemporalCoverage`) |

## Data up to date (hint, not scored)

Besides the dimensions, the drawer says whether the hospitals with data in the period have data up to its end
(#578). A hospital whose last export ends mid-month still counts as covered, yet the figures for the end of the period
miss its cases. This hint does **not** enter the overall level or the badge, and it changes no figure.

| Input | Definition |
|---|---|
| Hospitals | Hospitals with at least one allocation in scope + period. The indication filter is ignored, so a rare indication does not make every hospital look out of date |
| Last day with data | The later of the end of the hospital's export periods (completed or partial allocation imports; an export ending exactly at midnight does not cover that day) and its last allocation in the projection, also after the period (`DataQualityHospitalLastDataDayQuery`) |
| Reference day | Finished period (its end lies before or on today): the period's last day, for every hospital. Period that reaches today (running month, last 12 months, all time): the end of the period before last of the hospital's [submission rhythm](../allocation/my-hospitals.md#submission-rhythm) (ADR 051). Monthly and without a chosen rhythm: the last day of the month before last (on 29 November or 3 December: 30 September or 31 October). Quarterly: the last day of the quarter before last (on 6 December 2026: 30 June 2026). Yearly: the last day of the year before last (on 6 December 2026: 31 December 2024). A hospital imports a month, quarter or year after it has ended, so the last one may still be missing, the one before it may not. Calendar months also cover their different lengths |

A hospital is listed when its last day with data lies before its reference day. The drawer shows one summary line under
the overall explanation and, when hospitals are listed, a "Data up to date" panel with each hospital's last day,
oldest first. When all hospitals with data share one reference day (a finished period, or only monthly hospitals and
hospitals without a chosen rhythm), the summary and the panel name that day. In a period that reaches today with
quarterly or yearly hospitals, the summary speaks of the period before last of each hospital's import rhythm, the panel
names the reference day per rhythm, and each listed hospital shows its rhythm next to its last day
(`DataFreshnessResult::followsRhythms()`).

The last day with data can come from an export after the period. It shows how far the data reach, not that every month
before it was delivered. When no hospital is listed, the summary therefore always adds that months before that day may be
missing (#3004). This addition does not depend on the data, so it says nothing about a single hospital.

The panel names hospitals for administrators only. Other viewers see the summary line with the full count, their own
stale hospitals (those they can access) by name, and one line "n more hospitals" for the others, without names, days or
rhythms; this also holds when the drawer is called directly (#2802, `DataFreshnessResult::visibleTo()`).

## Overall level

1. Map each dimension to a score: `LOW = 1`, `MEDIUM = 2`, `HIGH = 3`.
2. Average the scores of the first four dimensions.
3. Map the average back to a level:

| Average score | Overall level |
|---|---|
| &lt; 1.5 | LOW |
| 1.5 – 2.49 | MEDIUM |
| ≥ 2.5 | HIGH |

**Cap rule:** if any dimension is `LOW`, the overall level cannot be `HIGH` (maximum `MEDIUM`).

**Limit by the temporal data coverage:** the overall level is not better than the level of the temporal data coverage
(`DataQualityScoreCalculator::limitByTemporalCoverage()`). Without gaps, the overall level is the one of the other four
dimensions.

A short explanation string is chosen from the weakest dimensions (`DataQualityExplanationBuilder`). When the temporal data
coverage lowers the overall level, the explanation names the missing data instead.

## Code map

Namespace: `App\Statistics\DataQuality\`

| Area | Location |
|---|---|
| Thresholds | `DataQualityThresholds.php` |
| Dimension calculators | `CoverageDataQualityCalculator`, `RepresentativenessDataQualityCalculator`, `SubgroupSupportDataQualityCalculator`, `AllocationVolumeDataQualityCalculator`, `TemporalCoverageDataQualityCalculator` |
| Last day that is due by the rhythm | `SubmissionDueDay` |
| Delivered days of a hospital | `App\Statistics\Application\TimeSeries\DeliveredPeriods`, shared with the time series |
| Data up to date (hint) | `DataFreshnessCalculator`, `Infrastructure/Query/DataQualityHospitalLastDataDayQuery.php` |
| Overall score + cap | `DataQualityScoreCalculator` |
| Orchestration | `Application/DataQualityReportService.php` |
| Population by scope | `Application/DataQualityPopulationResolver.php` |
| SQL reads | `Infrastructure/Query/DataQuality*Query.php` |
| Controller wiring | `StatisticsDataQualityReportFactory` |
| Templates | `_data_quality_indicator.html.twig`, `_data_quality_drawer.html.twig` |
| Overview prefetch (JS) | `assets/controllers/data-quality-indicator_controller.js`, `assets/lib/data-quality-prefetch.js` |
| Drawer lazy load (JS) | `assets/controllers/data-quality-drawer_controller.js` |
| Styles | `assets/styles/app.css` (`.data-quality-*`) |
| Translations | `stats.data_quality.*` in `translations/statistics+intl-icu.{en,de}.xlf` |

`DataQualityCriteria.indicationId` is `null` for scope-wide evaluation; set on the indication dashboard.

Service wiring: `DataQualityHospitalPopulationReaderInterface` → `DataQualityHospitalPopulationQuery` in `config/services.yaml`.

## Changing thresholds

All numeric thresholds live in `DataQualityThresholds.php`. After changing values:

1. Update the matching unit tests under `tests/Statistics/Unit/DataQuality/`.
2. Run `make check` and the tests in `tests/Statistics/`.

There is no runtime configuration or admin UI for thresholds yet.

## Tests

| Type | Location |
|---|---|
| Unit | `tests/Statistics/Unit/DataQuality/` — calculators (including the data-up-to-date reference day), cap rules, population resolver, SQL filter |
| Integration | `tests/Statistics/Integration/DataQuality/DataQualityHospitalLastDataDayQueryTest.php` — last day with data from export periods and allocations |
| Functional | `IndicationDashboardControllerTest`, `DashboardControllerWidgetsTest`, `IndicationInsightsIndexControllerTest` — assert `data-testid="stats-data-quality-indicator"`; overview also asserts `data-controller="data-quality-indicator"`. `DataQualityDrawerFreshnessTest` renders the data-up-to-date summary and list, and checks who sees the temporal data coverage |

## Related documentation

- [projection-and-materialized-views.md](projection-and-materialized-views.md) — projection table used for participant and allocation counts
- [indication-dashboard-performance.md](indication-dashboard-performance.md) — dashboard query optimisation (separate from data quality evaluation)
