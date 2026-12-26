# Statistics filter and scope

Most statistics pages share a common filter model resolved by `StatisticsFilterFactory` and `ComparisonScopeResolver`.

## Filter scopes

`StatisticsFilterScope` values:

| Scope | Meaning |
|-------|---------|
| `public` | All allocations (unscoped aggregation; anonymous or fallback). UI label: *All allocations* / *Alle Zuweisungen*. |
| `my_hospitals` | Hospitals the current user can access |
| `hospital` | Allocations **to** a single hospital (`scope=hospital:ID` → `hospital_id = ID`) |
| `hospital_cohort` | Cohort of hospitals |
| `state` | Federal state via hospital attribution (see note below) |
| `dispatch_area` | Allocations **originating from** a dispatch area (`scope=dispatch_area:ID` → `dispatch_area_id = ID`) |

Hospital and dispatch area are orthogonal: destination hospital ≠ origin dispatch area. A hospital can receive cases from multiple Leitstellen; dispatch-area scope always filters projection rows by origin `dispatch_area_id`, never by expanding a 1:1 hospital portfolio.

**Exception:** Geographic / Case Flow analysis treats dispatch-area scope as related assignments (origin in the Leitstelle **or** hospital in the Leitstelle). See [case-flow.md](case-flow.md). Do not copy that into `StatisticsScopeResolver`.

### State scope note

`state` currently expands to hospital IDs via `mv_projection_hospital_dimensions` (`MIN(state_id)` per hospital), then applies `hospital_id IN (...)`. Whether state should mean allocation origin (`state_id` on the projection) like dispatch area is an open follow-up for most statistics pages; do not assume the same semantics as `dispatch_area`.

**Exception:** Geographic / Case Flow analysis (`CaseFlowSqlFilter`) interprets `state` as origin `allocation_stats_projection.state_id` and does not apply the destination hospital-ID expansion. That exception is local to this analysis and must not be copied into `StatisticsScopeResolver`.

## Periods

`StatisticsFilterPeriod`: `last_12_months`, `all`, `year`, `quarter`, `month`.

- `last_12_months`: rolling window from the first day of the month eleven months before the current one (`StatisticsPeriod::overviewPeriodStart()`), no upper bound. Example: on 2026-11-11 it starts at 2025-12-01 00:00.
- `all`: whole history, no lower and no upper bound (`all_time` until v0.3, see below).

### Identifiers `all` and `all_time` (#1017, #1035)

Up to v0.3 the identifier `all` meant the rolling 12-month window, which contradicted its name, and the whole history was `all_time`.

- **v0.3:** `all` was renamed to `last_12_months` (#1017); old `period=all` links were redirected to `last_12_months`, and migration `Version20261111214028` rewrote saved explorer views.
- **v0.4-beta:** `all` is the whole history (the value of `StatisticsFilterPeriod::AllTime`, #1035). Old links with `period=all` therefore show the whole history instead of the last 12 months. Saved explorer views that stored `all_time` were rewritten to `all` by migration `Version20261127070034`.
- **Transition until v1.0:** `LegacyAllTimePeriodRedirectSubscriber` redirects GET requests to statistics pages (controllers of the Statistics context and pages under `/statistics/`) with `period=all_time` or `comparison_period=all_time` to the same URL with `all` (301), so old bookmarks, e-mail links and links in CMS content show the same numbers. `all_time` is not an enum value; inside the application it is never produced.

Period is only the query window (`[from, toExclusive)` via `StatisticsPeriodResolver`). Time-series charts use a separate bucket size from `TimeSeriesGrainResolver` (`year`/`quarter`/`last_12_months`/`all` → month, `month` → day) and `TimeSeriesAxisFiller`:

- Monthly series omit the in-progress calendar month, even if it already has rows.
- Daily series (month period) include today and leave later days off the axis; past days without cases stay `0`.
- KPIs and totals still count the selected period, including the current month.

Tests: `tests/Statistics/Unit/Application/TimeSeries/TimeSeriesGrainResolverTest.php`, `TimeSeriesAxisFillerTest.php`.

## Default scope (no `scope` query parameter)

`StatisticsFilterInputFactory` chooses the initial scope:

- Administrators (`ROLE_ADMIN`) → `public` (system-wide overview; avoids a large `hospital_id IN (...)` for all hospitals)
- Participants with hospital access → `my_hospitals`
- Everyone else / anonymous → `public`

Admins can still select `my_hospitals` explicitly via `?scope=my_hospitals`.

## Default period (no `period` query parameter)

`StatisticsFilterInputFactory` defaults to `last_12_months` (rolling 12 months from `StatisticsPeriod::overviewPeriodStart()`). Explicit `?period=all` is the full-history window. Invalid period strings fall back to `last_12_months` in `StatisticsFilterFactory::parsePeriod()`.

Overview (`GET /statistics/`) is the exception: `OverviewDefaultPeriodResolver` uses `last_12_months` only when at least 7 months in that window have data; otherwise it keeps `all`. When the resolver chooses `last_12_months` and the URL has no `period`, `DashboardController` redirects to `?period=last_12_months`. When it keeps `all`, the page URL stays without `period`, but the lazy frames of the page (self-benchmark, top reports, capacity and closures, data quality drawer, isochrone origin map) get `period=all`, so they count the same window as the page (#1785).

## Resolution and fallbacks

`StatisticsFilterFactory` normalizes URL input and applies access rules:

- Anonymous users → `public`
- Missing hospital ID → `my_hospitals`
- No access to the hospital → `my_hospitals`, or `public` without any accessible hospital
- Cohort with fewer than 3 hospitals → `public`
- Unknown state/dispatch area, or one with fewer than 3 hospitals → `public`

These fallbacks redirect silently (#1796): no notice tells the viewer that a state, dispatch area or cohort exists but
is too small. `StatisticsFilter::$notice` still records the reason for tests and code, it is not shown.

Access means the permission in `StatisticsFilter::$hospitalPermission`: `HospitalPermission::Statistics` by default,
`HospitalPermission::Benchmarking` on the benchmarking page (#3029). The filter carries it, so `my_hospitals` resolves to
the hospitals with that permission everywhere the filter is read (`StatisticsScopeResolver`, data quality, headings). The
same user can therefore see fewer cases for "My hospitals" on the benchmarking page than on the overview.

The minimum of 3 hospitals is `ScopePrivacyPolicy::MIN_HOSPITALS`. With two hospitals, a participant who knows the figures of their own hospital could subtract them from the scope total and get those of the other one (#934). The scope choices in the filter only offer states, dispatch areas and cohorts that reach the minimum, and Case Flow uses the same minimum for destination pools.

Dispatch-area eligibility uses distinct hospitals that appear with that origin `dispatch_area_id` (count MV). Filtering then uses `dispatch_area_id = :id` on `allocation_stats_projection` via `StatisticsScopeCriteria.dispatchAreaId`. Case Flow reads a dispatch area
differently (related assignments and catchment, see [case-flow.md](case-flow.md#dispatch-area-population-this-page-only)),
so it checks its own populations again (#2516, below).

### Invalid filter values (#1796)

An invalid or unknown filter value in a statistics request is treated as an accident: it is dropped silently and the
page shows its default for that filter. There is no error message, no "unsupported" state and nothing in the response
that tells a caller which values exist.

- Text and enum values fall back to their defaults (`period`, `scope`, `cohort`, drawer filters, `comparison_*`, report
  type, Insights compare selection, isochrone `dimension`).
- Contradicting drawer values: a concrete `infection` wins over the infectious flag. `StatisticsDrawerFilterFactory`
  derives the presence from `infection` when it is set, `StatisticsDrawerFilter::toQueryParams()` drops the flag, and
  `ProjectionDrawerFilterApplier` / `ProjectionDrawerFilterSql` ignore `isInfectious` next to an `infection`, so the
  cases with that infection are counted instead of none (#2043).
- Drawer characteristics (`requiresResus`, `requiresCathlab`, `isVentilated`, `isShock`, `isCPR`, `isPregnant`,
  `isWorkAccident`, `isInfectious`, `departmentWasClosed`, list `StatisticsQueryKeys::DRAWER_FLAGS`) have three
  states (#2822): no value is all cases, `1` or `true` is only cases with the characteristic, `0` or `false` only
  cases without it (`StatisticsQueryValue::optionalFlag()`). Any other value sets no filter. The statistics drawer
  shows each characteristic as a select (all cases, yes, no), as do the allocation list and the MCI case list.
  The "no" view has the same population as every filtered result (scope, period, drawer) and passes the comparison
  rule and the small-cell rule like any other.
- Ids and other numbers above zero (main filter, drawer, map) are read with `StatisticsQueryValue::positiveInt()` or
  `parsePositiveInt()`: up to nine digits, nothing else. `1.5`, `12abc` and numbers beyond the integer range of the
  database are invalid (#2699). A year also has to be below 9999. An unknown `gender` code sets no filter.
- The other rules are in `StatisticsQueryValue` as well: `text()` (valid UTF-8 without a NUL byte), `parseDate()`
  (`Y-m-d`, not the year 0000), `oneOf()` and `intOneOf()` (allowed values, otherwise the default) and
  `sortDirection()`. All statistics pages read their values with them (#2699).
- A link of the Explorer assistant (`guide`) with an invalid goal, axis, grain, metric or data source opens the standard
  analysis, because the page would otherwise show another analysis than the link means. An invalid filter in such a link
  only sets no restriction.
- An invalid `comparison_state` or `comparison_dispatch_area` counts as missing: the comparison then uses the default
  cohort.
- The statistics drawer shows a value that sets no filter as empty and does not count it
  (`StatisticsDrawerFilterFactory::acceptsValue()`).
- Numbers and yes/no flags are read with `StatisticsQueryValue` (`page`, `limit`, `comparison_year|month|quarter`,
  `closedCount`, `assignmentLimit`, `usePageScope`); an invalid number counts as missing, never as "400 Bad Request".
- A value Symfony cannot read as text, such as `?period[]=x`, would end in "400 Bad Request". On statistics pages
  `InvalidQueryValueRedirectSubscriber` sends the request again without its non-text values instead.
- Analysis Explorer: the standard analysis for a `guide` link that cannot be opened appears without a notice.
  Validation notices of the edit form name no submitted value ("This breakdown is not available for this analysis.").
- Not filter values, and therefore not covered: an unknown or inaccessible entity (event, profile, saved view, Insights
  subject) or an unknown path segment answers 404 or 403 as before.
- Named exceptions: the CSV export of the Analysis Explorer answers a tampered `appliedConfigState` with 422 and a
  generic text, because a download cannot show a default; saved views whose stored configuration is broken or belongs
  to another data source keep their notice, because it concerns the viewer's stored data, not a request value.

### Own figures and other hospitals (#2876)

Inside the application, figures of the viewer's own hospitals are shown exactly. Small-cell and comparison rules
protect other hospitals. Patient-level small-cell rules apply only to output that leaves the access model (exports,
publications, external evaluations).

Own hospitals are hospitals for which the viewer has the Statistics permission, which implies View
([permission-model.md](../../02-architecture/permission-model.md)), or, for encounter data, an encounter grant (ADR
028). The rules below and the catalog rule (ADR 012) therefore apply to results with foreign hospitals. Pages that
describe only own hospitals, such as the ED visit page and the MTS glossary of the ED visit plugin, show every count.

### Comparison rule after all filters (#1857)

The scope minimum above is counted over all time without filters. Each cross-hospital result is checked again
**after all filters and the period** (`ComparisonPrivacyGate`, rule in `ComparisonPrivacyRule`, input from
`CasesPerHospitalQuery` on `allocation_stats_projection` with the page's scope, period, drawer and, for Insights,
the subject's population). For a viewer who is not an administrator, a result is shown when:

1. it contains only the viewer's own hospitals (hospitals with the Statistics permission), which have no minimum; or
2. at least 3 hospitals contribute cases (`MIN_HOSPITALS`), at least 2 of them foreign (`MIN_FOREIGN_HOSPITALS`), and
   after removing the viewer's own hospitals the largest remaining hospital holds at most 85 % of the remaining cases
   (`MAX_FOREIGN_HOSPITAL_SHARE`).

Otherwise the page renders the placeholder state (`comparisonWithheld`, [twig-components.md](../../03-development/twig-components.md#placeholder)):
layout and titles stay, figures, chart payloads and lazy frames are not rendered. The rule does not change
populations, numerators or denominators, only whether a result is shown. Administrators are exempt.

**Remainder check (ADR 058, #2815).** For a result in a narrower scope than all assignments (a state, a dispatch area,
a cohort, a single hospital or a set of hospitals), `ComparisonPrivacyGate` also checks the remainder "all assignments
minus the scope" with the same rule, so that subtracting two shown results cannot disclose a population the rule would
not show. `CasesPerHospitalQuery::fetchWithAllAssignments()` reads the cases per hospital in the scope and in all
assignments in one statement, with the same period, drawer, population and required column; the rule is applied in
PHP. An empty remainder passes. A hospital with more cases in the scope than in all assignments withholds the result
and logs a warning. A result to which only own hospitals contribute is shown as before. A result withheld by the
remainder check looks the same as one withheld by the rule. On today's data the check withholds no additional result.
The Analysis Explorer applies the same check for the allocations data source in its own gate (#2836, see
[analysis-explorer.md](analysis-explorer.md#comparison-rule-1859)). Case Flow uses its own check and does not apply it.

Pages that apply it:

- Overview (and its self-benchmark, top-reports and capacity frames), Insights dashboards, the monthly report and the transport
  time profile. The widgets of plugins on the overview are left out when the rule fails, and while the filter drawer is
  active ([Statistics widgets](../../02-architecture/extension-points.md#statistics-widgets)).
- Insights compare and Benchmarking: each side is checked with its own scope, period, drawer (#1041) and population;
  if one side fails, the whole comparison is withheld.
- The data-quality drawer: total allocations and mean per hospital, checked on the drawer's counts per hospital
  (scope, period and indication); a failing result shows "—" for both (#2795).
- Insights lists (overview cards and the value list of a dimension): each list is checked like a top list, on the
  cases with a value in the dimension's column after scope, period and drawer (`InsightValueDirectoryService::isWithheld()`).
  A withheld list renders a placeholder; the overview shows one notice for all its lists.
- Top lists, also in comparison mode (each side): the check uses the list's scope, period and drawer. Lists over a
  joined entity (infections, secondary diagnoses, secondary transports) only count cases where that entity is set, so
  the check counts the same cases (`TopListDefinitionInterface::requiredProjectionColumn()`). The CSV export of a
  withheld list keeps its header and carries one notice row instead of figures; the page hides the export action.
- Closed-department assignments and their frames: both the assignments to closed departments and all assignments in
  scope (shares, closed versus regular) must pass (`ClosedDepartmentComparisonCheck`), both after the drawer filter.
  Frames called directly return an empty frame.
- Case Flow in every scope (#2516, #2529, `CaseFlowComparisonCheck`, input from `CaseFlowCasesPerHospitalQuery` with
  the Case Flow conditions): the population the page shows must pass after period and drawer filter. In state scope
  that is the cases originating in the state; in dispatch-area scope both populations of the page, the related
  assignments and the catchment (hospitals located in the dispatch area), must pass. The dispatch-area choice list
  counts the hospitals that received cases from the dispatch area, which can be more than the catchment holds. A
  single own hospital and my hospitals contain only own hospitals and always pass, as on the other pages. A withheld
  page shows the notice without figures, map or lazy frames; the segment-profile frame called directly returns an
  empty frame. There is no **Widen selection** link. The public baseline behind two insights is
  checked separately (#2541): when it fails, both insights are left out without a notice.
- The Analysis Explorer, its saved and public views and its CSV export (#1859): every result is checked on its own
  population after scope, period, analysis filters and the reference comparison (`ExplorerComparisonGate`, see
  [analysis-explorer.md](analysis-explorer.md#comparison-rule-1859)). The hospitals data source counts each hospital
  once; with allocation figures it counts only hospitals with allocations in the period, each with its allocations as
  cases (#2821). A withheld result shows the empty state `withheld`; the CSV keeps its header and carries one notice row.

**Scope choices (#1857, step 3).** For a viewer who is not an administrator, a state, dispatch area or cohort is only
blocked, in the choice lists and from the URL, when its cases of the last 12 months
(`StatisticsPeriod::overviewPeriodStart()`) fail the same rule for this viewer; a scope without cases in that window is
not blocked, its older periods are checked per result (`ScopeChoiceEligibility`, input from `ScopeCasesPerHospitalQuery`: one grouped
query per level, run only for the level a request needs and kept for the request). The all-time minimum of three
hospitals above still applies on top. A scope from the URL that is not offered falls back to all hospitals with the
same silent fallback as above. The choice lists of all forms (page menus,
comparison dialogs, benchmarking, Analysis Explorer) come from `StatisticsFilterFormChoiceProvider` and follow
automatically. Scopes dominated by one hospital drop out on purpose: their results would mostly reflect that hospital
and allow conclusions about its figures.

The notice of a withheld result offers two actions. **Widen selection** links to the smallest wider choice that
passes the rule (`ComparisonWideningLadder`, link from `ComparisonWidenUrlBuilder`): the period widens month →
quarter → year → all time (the last 12 months → all time), the scope hospital or dispatch area → its state → all
hospitals (state, cohort and own hospitals → all hospitals). Candidates are tried by the number of steps, the period
first on a tie; drawer filters and the population stay. The monthly report widens only the scope, because it is bound
to its month. Comparison pages and top lists in comparison mode do not offer it, because two selections cannot be
widened as one. When no candidate passes (for example because of drawer filters), the action is not shown. **Adjust
filters** opens the filter drawer on pages that have one.

### Small cells (#1858)

A result that passes the comparison rule can still contain single cells that are too small. For a viewer who is not
an administrator, each cell (one count of a list, table or distribution) is checked on its own
(`CellSuppression`, viewer side `CellSuppressionViewer`, constants in `ScopePrivacyPolicy`):

- fewer than 3 contributing hospitals, or fewer than 2 foreign ones: the cell shows "< 3 hospitals"
  (`MIN_HOSPITALS_PER_CELL`); this reason wins over the next one;
- fewer than 10 cases: the cell shows "< 10" (`MIN_CASES_PER_CELL`, also used by Case Flow);
- cells that contain only the viewer's own hospitals, and empty cells, are always shown.

Medians, quartiles, minimum and maximum of values per hospital (allocations per hospital, median transport time per hospital) also need
at least 10 hospitals with allocations in the period behind the cell (`MIN_HOSPITALS_FOR_LOCATION_MEASURES`, #2821):
with fewer, they point to single hospitals. Below the minimum the cell shows "< 10 hospitals" for these values. Bed
counts are master data and are not affected: their minimum and maximum need only the 3 hospitals of the cell.

The Analysis Explorer shows minimum and maximum exactly and to every viewer, also on public pages (#3198). This has an
accepted risk: the largest hospital of a group can sometimes be guessed from its beds, level of care and location, and
the maximum is then its value. The result never names the hospital, and guests cannot open the list of hospitals.
Whoever publishes a view decides with care what it shows.

Shares, deltas and share bars of a hidden cell are hidden too; ranks stay. When the cells of a list add up to its
total (the list shows every value, also when it fills the limit exactly: lists fetch one row more than the limit and
show at most the limit), the hidden cells together are the total minus the shown cells. So they are checked together
by the same rule, with their cases added up and their hospitals united (#2517); while they fail it, the smallest shown
cell with foreign hospitals is hidden as well and shows "hidden" (secondary suppression). A single hidden cell always
gets such a complement, because subtraction would recover it. Totals stay exact. A table with hidden cells explains
the texts below it; the CSV export
writes the same texts. Populations, numerators, denominators and totals do not change, only how small cells are shown.

Queries deliver the hospitals behind each cell, so the query results stay independent of the viewer. They group by
hospital first and aggregate the ids without `DISTINCT` (`HospitalIdList`), or read them in a second query for the
ranked values only (`EntityHospitalIds`): a `DISTINCT` aggregate sorts every row and costs seconds on the whole
projection. A cell with cases but no known hospitals is hidden (fail closed).

`CellSuppressionLabel` returns the text of a hidden cell ("< 10", "< 3 hospitals", "hidden"). Tables and lists pass this text
to `Statistics:HiddenValue` ([`HiddenValue.php`](../../../src/Statistics/UI/Twig/Components/HiddenValue.php)), which shows a
symbol with the reason as tooltip (#3329). Tiles, chart tooltips, CSV exports and printed pages show the text.

Pages that apply it so far:

- Top lists (table, comparison mode, CSV export) and the top-list cards of the overview.
- The value lists of Insights and the lists of its overview (#3288): the values of a dimension are one partition,
  indication groups overlap and are single cells. The rule is applied to the complete list before search, sorting and
  paging, so a search shows the same cells as the whole list. Ranks and the order by frequency stay.
  **Limit (#3324):** the total of an indication group and the counts of its indications are checked separately. A signed-in
  user can sometimes work out a hidden count from them: a group with 25 cases and two indications, one with 20 cases and
  one hidden, gives 5. This is accepted. To close it, group totals would have to be hidden as well, together with all
  breakdowns on the group page that add up to them. This would affect many groups, because rare indications are common,
  and groups that share indications would still leave a gap.
- Overview and Insights dashboards: case count, gender and urgency segments, resources and clinical features (each a
  single cell, they overlap), transport type, transport time and age groups (partitions), the time series (a
  partition: hidden points are gaps, and a moving-average window with a hidden point has no value, see
  [Time series data levels](#time-series-data-levels-2997)), the weekday heatmaps (a
  partition: hidden cells are grey and named in the legend, a cell with 0 cases keeps its own light colour, the
  tooltip shows the text, the colour scale ignores hidden cells) and the
  indication sidebar of the overview. Chart payloads carry `null` instead of the count and the text in a parallel
  `suppressedLabels` list. The page explains the texts once below its content (`stats_cells_suppressed()`).
  A chart that shows nothing but hidden values and zeros is replaced by a placeholder with the text "All values
  hidden", the reason and buttons to reset active filters or to change the period or scope (#2996, #3090,
  `stats_all_values_hidden()`). The same applies to the charts of Benchmarking and Insights compare
  when neither side shows a value, and to a heatmap when neither of its two views does. A chart with zeros only is drawn.
  The monthly report, the transport time profile, the closed-department assignments and the allocations of the hospital
  population do the same (#3090). A card with several views is replaced only when no view has a value to show.
  The median age and the mean transport time of the Insights dashboard follow the case count: a hidden count hides
  them as well (#2790). The overview shows neither (#2961).
- Insights highlights compare a subject count with a baseline count (scope minus subject); a highlight is left out
  when either cell is hidden, because the shown rates would give the count away.
- The overview age-group card always draws the page counts, which carry the rule; it no longer runs the
  generic analysis.

- Benchmarking, Insights compare and the self-benchmark frame of the overview (`BenchmarkCellSuppressor`, applied to
  the finished report, side by side): the case count of each side, the KPI tiles (total and cases per day, the rates
  of physician, resuscitation room, cath lab, 80+, night and weekend as single cells; the median age and the mean and
  median transport time follow the case count of their side, and so do the insights built from them, #2790; they
  are also judged by their values, see [Means, medians and their values](#means-medians-and-their-values)),
  distributions and heatmaps as partitions of each side (shares, not counts, are shown, but a share and the
  shown total give the count away), the indication mix (single cells, the list is cut by thresholds), resources and
  clinical features (single cells). Differences, ratios and the heatmap delta of a hidden cell are left out, and so
  are insights that compare it. The hospitals of each side are read only for restricted viewers
  (`DualSideHospitals`).

- The indication group member list: the members add up to the group total, so they are one partition; the compare
  presets "largest" and "smallest member" skip hidden members, which would otherwise be ranked.
- The monthly report: allocation count, gender and urgency (partitions), the physician and resuscitation-bay rates
  (single cells), the mean transport time and its change (they follow the allocation count of their month, #2790,
  and need enough values, see [Means, medians and their values](#means-medians-and-their-values)),
  the top 5 lists (a partition when they list every value), the daily chart (a partition, hidden
  days are gaps), the closed-department section (a hidden count hides its share, its change and the number of
  departments; its urgency segments are a partition) and the insights. A change against the previous month or the
  same month a year ago (relative change, percentage points) is left out when either month's cell is hidden. The
  sparkline of the allocation tile cannot show a gap, so it is left out when one of its months is hidden.

- The transport time profile: the case counts of the buckets are one partition, and a hidden bucket hides its
  whole column, because its rows would add up to the hidden count; gender, urgency and transport mode are partitions
  per bucket; the rates and the top 5 rankings are single cells (a hidden ranking keeps its entity and hides its
  share). The overall share of a row is hidden when the group has too few cases or hospitals in all buckets together,
  and when it would give a hidden cell of the row away; in the three partitions a second overall share is then hidden
  as well. A row without its overall share shows no deviation from it and no heat colour (#3202). Charts leave hidden
  buckets out. In the gender and urgency charts a hidden share is a gap named in the
  tooltip, and the other groups of the bucket keep their share, so the bar ends below 100 % (#3186). Insights skip
  hidden cells and need every bucket for an overall rate. The former "small sample" marking stays for cells that are
  shown.
- The closed-department assignments page and its frames: the closed count (a hidden count hides its share and the
  number of departments), the time series and the weekday heatmap (partitions of the closed count), the rankings
  (single cells; the full list of a named card is a partition) and the details closed versus regular (gender and
  urgency are partitions of each side, resources and clinical features single cells; the difference is left out when
  either side is hidden). The transport-time buckets of the closed and of all assignments are partitions of their
  side (#2966); a hidden closed count hides every closed bucket, and a hidden bucket has no bar, its tooltip shows the
  text. The hospitals come from `ClosedDepartmentMetricsQuery::hospitalsByCell()` and
  `ClosedDepartmentSliceQuery::closedHospitalsByCell()`, read only for restricted viewers.
- The Analysis Explorer and its CSV export (#1859, `ExplorerCellSuppressor`): the result's cells and the row, column
  and grand totals; a matrix hides complements per row and per column until stable; clinical resources and features
  are single cells. Rates with a numerator < 10 are hidden on their own. The hospitals data source and per-hospital box
  plots apply only the hospital rule; per-hospital allocation profiles and minimum and maximum of the allocations need
  10 hospitals (#2821, #3198), and the total hides its minimum and maximum when a row hides its own. See
  [analysis-explorer.md](analysis-explorer.md#small-cells-1859).
- Hospital Population, Allocations tab (#2519, `AllocationBasisSummaryCalculator`): the groups by size, tier and
  location (bar charts) and the cells of the cross tables location × tier and size × tier count allocations of whole
  hospitals over all time, so only the hospital rule applies, as for the hospitals data source of the Analysis
  Explorer. The groups of a dimension with the total, and every row and every column of a cross table with the group
  it adds up to, are partitions (`CellSuppression::partitions()`, repeated until stable). A hidden group or cell shows
  the text instead of its total, share, hospital count, mean and median; there is no "other" bucket. The median per
  hospital of a group with fewer than 10 hospitals is left out (#2821); the page does not show it today. Chart payloads
  carry `null` and the text in `suppressedLabels`. The Participation, Coverage and Beds tabs count hospitals and their
  master data, not allocations, and are not affected.

- The Case Flow segment profile (#2516): the segment total is a single cell (a hidden total shows the suppressed
  state); urgency, gender and age groups are partitions of the segment side and of the reference side; resources and
  clinical features are single cells (a case can have several). A hidden cell hides its share, its bar and the delta.
  The hospitals come from `GeographicSegmentDistributionQuery::hospitalsByCell()`, read only for restricted viewers.

- Case Flow destination pins (#2516): a pin names one hospital, so its count and share are shown only for the
  viewer's own hospitals and to administrators; other pins keep name and location and are drawn for every
  participating hospital that can be a destination in the scope, independent of period, drawer filter and cases,
  ordered by name.

The isochrone origin map needs no rule: it is shown in hospital scope only, which restricted viewers can only choose
for their own hospitals.

The overview metrics are read grouped by hospital and added up, so the hospitals behind them come at no extra scan;
the Insights metrics read them in two extra grouped scans (scope and subject) for restricted viewers only; the
Insights baseline hospitals are those whose scope count exceeds their subject count.

The Analysis Explorer's reference hospital comparison (#1346) applies the same minimum to the hospitals that remain after the references: hospitals in scope − references ≥ 3, for every scope kind including "all" and "my hospitals" (which have no minimum of their own), and after period and filters at least 3 hospitals with cases among "other hospitals" (#1859). For non-admins the viewer's other own hospitals are left out of the comparison entirely. See [analysis-explorer.md](analysis-explorer.md#reference-hospital-comparison-1346).

### Time series data levels (#2997)

The time series of the overview, of the Insights dashboard and of the closed-department assignments mark each point
as complete, partial or missing (`TimeSeriesDataLevels`, `TimeSeriesDataLevelMap`). A hospital takes part in a point
between its first and its last day with data. Its days in the point count as delivered when an import covers them.
IVENA files carry no export period, so the period is derived from the first and the last record; as for the day gaps
of My Hospitals (#1092), a gap between two imports counts only when the hospital would normally have recorded at
least 5 allocations in it (`DataStatusFindingRules::DAY_GAP_MIN_EXPECTED_RECORDS`), and a shorter gap is bridged.

- **Missing:** no hospital of the scope delivered for the point. The point has no value and the line has a gap, also
  for a count of zero; the tooltip says "Keine Daten".
- **Partial:** some hospitals delivered only part of the point. The value stays, the point gets a hollow marker and
  the tooltip adds "unvollständig". Only viewers who may see per-hospital detail get this level: admins, and users
  whose scope holds only their own hospitals. For everyone else a partial point counts as complete, and the chart
  carries no note about it, because a note on every chart distracts and the month or hospital must not be shown.
- **Complete:** every hospital that takes part delivered the whole point.

**Case count (#2996):** the central case count of the overview, of the Insights dashboard and of both sides in benchmarking
and Insights compare gets the mark "unvollständig" by the same rule (`TimeSeriesDataLevels::isIncomplete()`): at least
one hospital of the scope lacks imported days of the period between its first and its last day with data. Days after the
last delivery do not count, because the last 12 months would then almost always be marked. The Analysis Explorer shows the
mark at its data basis (#3123). When the overview, an Insights dashboard or the Analysis Explorer has no case, the empty
state names the missing imports in a sentence instead. Only the viewers named under "Partial" see the mark; in a comparison each side is judged on its own scope.

The moving average uses a fixed window: three months for a month series, seven days for a day series, named in the
label. A window with a point without value (missing or hidden by the small-cell rule) has no average; a window with a
partial point is marked incomplete in the tooltip. Lines are drawn straight, so a smoothed curve does not suggest
values between the points.

## Entries with the same count (#3191)

Ranked lists sort by the count. Entries with the same count are in the order of their name, then of their ID, and the
entry without a value ("Unknown") is last among them. So the same filters always show the same entries, also where a
limit cuts between entries with the same count. They still get different ranks. The queries sort by name with the
collation of the database. Pools and transport time buckets of Case Flow have no name in the query and use their key.
The top 5 rankings of the transport time profile use the ID (`TransportTimeProfileSliceQuery`).

## Comparison scope

`ComparisonScopeResolver` builds a secondary filter for benchmarking and Top Lists comparison views. It derives a default cohort from the primary scope's dominant location/tier via `AllocationStatsProjectionScopeQuery`. When several combinations have the same number of cases, the one with the lowest location code and then the lowest tier code is used (urban, mixed, rural; basic, extended, full; #3191). Without any cases it is "urban basic". Both are independent of the order in lists, which runs from rural to urban (#3228).

Insights Compare does **not** use that default cohort. Side A uses the header/primary filter (`scope`, `period`, …). Side B uses existing `comparison_*` query keys when present and otherwise copies the primary filter. After the compare dialog is applied, `comparison_*` is stored explicitly.

The benchmarking page requires `HospitalPermission::Benchmarking` for a single hospital and for "My hospitals", on both
sides, in the selection form and when the page is opened by its address (#3029). Top Lists comparison, Insights Compare
and the overview self-benchmark require `HospitalPermission::Statistics`.

### Overview comparison period (#1071)

The overview self-benchmark frame (`GET /statistics/overview/self-benchmark`: KPI tiles and the insights card)
compares the scope with itself in the previous period of the same length.
`OverviewComparisonPeriodResolver` sets both sides; scope and drawer filters are the same on both.

| Period | Primary | Comparison |
|---|---|---|
| `last_12_months` | rolling window until now | the 12 months before, same span (start one year earlier) |
| `year` / `quarter` / `month`, complete | the whole period | the whole previous year / quarter / month |
| `year` / `quarter` / `month`, running | from the start until now | the same span from the start of the previous period, e.g. 1–13 November against 1–13 October; never past the start of the primary period |
| `all` | the whole history | none: the tiles show only the value, the insights card stays hidden |

The comparison period must pass the [comparison rule](#comparison-rule-after-all-filters-1857) itself (#3292). When it fails, the frame
shows only the values of the selected period, as for `all`, and the caption says that too few hospitals contribute.

**Missing data (#3297):** when data is missing in the comparison period, the frame and the tiles of the forced allocations
also show only the values of the selected period, and the insights card stays hidden (`OverviewComparisonCoverage`).

| Scope | Data is missing when |
|---|---|
| one hospital, "My hospitals" | a hospital with data in one of the two periods has not delivered every day of the comparison period, also when it joined later. Short gaps do not count, by the rule of the [time series](#time-series-data-levels-2997) |
| all other scopes | no hospital of the scope delivered in one of the months. New hospitals can therefore still raise the numbers |

Only administrators and viewers whose scope contains only their own hospitals read that data is missing. Others read
that there is no comparison. Missing data in the selected period does not remove the comparison.

Cases per day divide by the days of each side, so a running period is not diluted by the days still to come.
The insights card needs at least 100 allocations in the period **and** in the comparison period; the general
benchmark minimum of 500 comparison cases does not apply here. The tiles keep their own minimum of 20 cases for
ratios. A caption under the tiles names the comparison period.

## Means, medians and their values

A mean, median or percentile rests on the cases that have a value for its field, not on all cases of its cell (#2869,
the rule of ADR 059). A cell of 50 cases of which only 4 have a valid transport time gives a mean of 4 values, which
can describe a single hospital.

- **Values:** a case has an age when `age IS NOT NULL`, and a valid transport time when it arrived at or after it
  was created (`StatisticsTransportTimeSql::validCondition()`, see [Transport time](#transport-time-1787)). The
  queries count these cases (`age_valid`, `transport_valid`) and, for restricted viewers, the hospitals behind them.
- **Rule:** for restricted viewers the statistic is shown only when its case count passes the cell rule and its
  values pass it as well: at least 10 values from at least 3 hospitals with values, 2 of them foreign. Values only
  from the viewer's own hospitals pass. Administrators and viewers who see every cell see every statistic.
- **Text:** a statistic hidden by its values shows "< 10 values" or "< 3 hospitals with values", not the case text,
  because the case count next to it can be shown. A statistic of a hidden case count shows the case text.
- **n:** a shown mean or median gives the number of its values ("from 37 values"), except on KPI cards, which
  show only the mean ([design guidelines](../../03-development/design-guidelines.md#figures-and-charts)). Insights built
  from a mean or median are left out when its values are hidden on either side.
- **Distribution cards (#2996):** the age and transport-time cards of the overview name the number of values behind
  their bars, and the transport-type cards of the overview and the Insights dashboard name the cases with a transport
  type ("Angabe bei n Fällen"), because their shares refer to all cases. As soon as one bar of the card is hidden, the
  number is left out, on the age and transport-time cards of the Insights dashboard as well.
- **Where:** Benchmarking, Insights compare and the self-benchmark frame of the overview; the mean transport time of
  the monthly report and its change (both months need enough values); the median age and the mean transport time of
  the indication dashboard and its age and transport-time insights (subject and baseline need enough values); the
  mean transport time of Case Flow and its transport-time insight, read per hospital with the Case Flow conditions
  (`CaseFlowCasesPerHospitalQuery` with `validTransportOnly`), and the median transport time of the Case Flow segment
  profile (cell `segment.transport_valid`); the mean transport time of the closed-department assignments (summary)
  and the means of both sides in the details, where a hidden side count keeps its own text and the difference needs
  both means. In the Analysis Explorer the only means and medians are box plots: the transport-time box plot is
  judged on its valid transport times since #2862 and its table and export give the number of values (`Count`);
  profiles of one value per hospital follow the hospital rule. Its table metrics for means, medians and
  percentiles are catalogued but not enabled ([analysis-explorer.md](analysis-explorer.md#metric-model-phase-7)).

## Transport time (#1787)

A transport time is the duration from `created_at` to `arrival_at`. It is **valid** when both timestamps exist and the
arrival is not before the creation; 0 minutes is valid. A negative duration counts as missing everywhere:

- Mean, median and percentiles (Overview, Benchmarking, Case Flow, Insights compare, indication dashboard, Closed
  Departments, Analysis Explorer metrics) use `StatisticsTransportTimeSql`, which returns `NULL` for invalid
  durations, so the aggregates leave them out.
- The projection column `allocation_stats_projection.transport_time_minutes` (rounded minutes) is `NULL` for the same
  rows, also when the negative duration would round to 0. Time buckets, isochrone bands and Case Flow geographic
  segments count these rows as `unknown`.

Case counts are not affected: an allocation without a valid transport time still counts as a case. Allocations
whose arrival lies before the allocation time (entered in IVENA after the patient arrived) are imported with both
times as recorded since #1980, so they are such cases: they count in every case number, but not in the transport time.

## Age group filter

The filter drawer and the Analysis Explorer share one age-group filter: URL key `age_group`
(`StatisticsDrawerFilter::ageGroup`), Explorer field `filterAgeGroup` (saved views store it in
`configJson.query.filters[]` with `dimensionKey: age_group`). Values and SQL conditions live in
`StatisticsAgeGroupFilter`; the choice list comes from `AnalysisFilterChoiceProvider::ageGroupChoices()`.

| Value | UI label (EN / DE) | Condition |
|-------|--------------------|-----------|
| *(empty)* | All / Alle | No age restriction; cases without age are counted |
| `under_18` | Children & adolescents (under 18) / Kinder & Jugendliche (unter 18) | `age IS NOT NULL AND age < 18` |
| `adults` | Adults (18 and over) / Erwachsene (ab 18) | `age IS NOT NULL AND age >= 18` |
| `over_65` | Seniors (65 and over) / Senior:innen (ab 65) | `age >= 65` |
| `over_80` | Oldest old (80 and over) / Hochbetagte (ab 80) | `age >= 80` |

The filter offers named groups only (#1799). The age buckets `0_17`, `18_29` … `90_99` of
`StatisticsAgeGroupBucketSql` are the Explorer `age_group` dimension (rows, columns) and the age distributions
on other pages, not filter values; until v0.4-beta the filter offered them too.

The adult threshold is 18 (#181): a patient aged 18 counts as an adult. The age buckets follow it: the
Explorer `age_group` dimension and the age distributions of Benchmarking, Insights, Overview and Case Flow all use
`StatisticsAgeGroupBucketSql` (`0_17`, `18_29`, `30_39`, …), so 18-year-olds are in `18_29` everywhere (#1040).

**Pre-#1040 keys.** Until #1040 the Explorer used `0_18` and `19_29`; migration `Version20261113144614`
rewrote saved views. Since v0.4-beta (#1125) these keys are no longer mapped and behave like any
unknown age-group value.

**Unknown values.** Only the values in the table above are age groups
(`StatisticsAgeGroupFilter::isKnown()`). Every other value, including the age buckets, the pre-#1040 keys and
the Explorer's `unknown` bucket, sets no age restriction on every surface (#1724): the drawer drops it, so the filter is
not active; the Explorer drops it from URLs, saved views and the assistant; and the Explorer queries treat a
stored unknown value as no condition. Until v0.4-beta the Explorer compared the bucket key instead and
showed no cases.

**Missing age.** Cases without a recorded age cannot be assigned to an age group, so every
age-group value excludes them, from numerator and denominator alike. They only count when no age
group is selected. There is no "unknown" option. The drawer and the Explorer show this as a hint
under the age-group field. Today the import rejects rows without an age (`AllocationRowDTO`, range
0–99), but `allocation_stats_projection.age` is nullable, so the rule is part of the filter
definition and covered by tests.

**Age distributions (#1795).** The same rule holds for every age-group distribution: the Overview
(age chart), the indication dashboard, Benchmarking and Insights compare (per
side), Case Flow geographic segments (segment and reference) and the Analysis Explorer. Cases
without an age are left out of numerator and denominator alike, so the shares are shares of the
cases with an age and add up to 100 %. No distribution shows an "unknown" bucket. The median age
ignores them as well.

**Where it applies.** Every query on Top Lists (including CSV export; the comparison side gets the
same filter), Case Flow (the public baseline used for insights stays unfiltered) and the Analysis
Explorer (including export; dropped when `age_group` is a row or column axis) and the monthly report
(see below), the Overview, Benchmarking, Insights and Closed department assignments (see below).

**Monthly report.** Every drawer filter, not only `age_group`, applies to every number of the report
(#1039): the allocation count, the shares, the urgency and gender distributions, the mean transport time,
the top lists, the closed department summary, the daily chart, the sparkline of the allocation tile (#1239) and the
self-benchmark behind the insights
(both sides of `BenchmarkReportService::buildForOverview`), for the reporting month and for the previous
month and the same month a year ago. Numerator and denominator are both filtered, so the shares of a top
list refer to the filtered count. Only the rejection rate insight (hospital scope, `kpi_daily`) stays
unfiltered: it counts rejected import rows, which never become allocations and have no urgency, age or other
drawer field. While a drawer filter is active, the insight carries a short note that it applies to all
imported rows (`HospitalInsight::$note`). The links to the Overview, Benchmarking and Closed department assignments
keep scope, period and the drawer filter (`StatisticsDrawerFilter::toQueryParams()`), because those pages apply it
too.

**Overview.** Since #1041 the Overview has the filter drawer, and every drawer filter applies to every number on
it: the summary tiles, the distributions, the charts (time series, heatmaps, transport), the resources and clinical
features, the top indications, the top-reports frame, both sides of the
self-benchmark frame and the isochrone origin map. Numerator and denominator are both filtered, so shares refer to
the filtered count. The comparison rule (#1857) is checked on the filtered cases: a filter that leaves too few
hospitals withholds the figures. The age-group card normally runs the Explorer analysis; the Explorer cannot express
every drawer filter, so while a filter is active the card draws the Overview's own age-group counts instead (same
buckets, same population as the tiles), and its link still opens the Explorer with scope and period. The map
endpoint applies the drawer keys of its URL.

**Benchmarking.** Since #1041 Benchmarking has the filter drawer, and it applies to both sides alike (there is no
separate filter per side): the case counts in the selection card, the KPI tiles with their medians and ratios, all
distributions, the heatmaps, the indication mix and the insights (`BenchmarkAggregationProvider::aggregate()`).
Numerator and denominator are both filtered. The minimum case counts (100 on side A, 500 on side B, 20 for ratios)
are checked on the filtered counts, so a narrow filter shows the low-data notice sooner. The selection dialog keeps
the drawer keys when the sides change. The comparison rule (#1857) checks each side on the filtered cases.

**Insights.** Since #1041 every Insights page has the filter drawer: the overview, the value list of a dimension, the
dashboard of one value and the comparison of two values.

- Dashboard: the drawer narrows the subject and the baseline (the other cases of the scope) alike, so every share,
  ratio, median and automatic insight compares filtered cases with filtered cases. Group member rows and the isochrone
  map with its origin layer are filtered too.
- Compare: one drawer filter for both sides.
- Lists: counts, shares and the frequency order refer to the filtered cases; the share's denominator is the filtered
  count of cases with a value in the dimension (indication groups: all filtered cases).
- A page about one value of a dimension does not offer the drawer field of that dimension
  (`InsightDimensionKey::coveredDrawerKeys()`): specialities hide *Speciality*, departments hide *Department*,
  infections hide *Infection*. The same applies to the value list of that dimension and, in Compare, to both
  subjects. Such a key in the URL sets no filter and is not counted. The overview shows several dimensions and hides
  nothing.

**Closed department assignments.** Since #1041 the page has the filter drawer, and every drawer filter applies to
every number on it: the KPI tiles, the time series and heatmap, the ranking cards, the dispatch area card, the closed
versus regular details and the isochrone origin map. The filter narrows the assignments to closed departments and
all assignments in scope alike, so shares (closed of all) refer to filtered cases on both sides. The page does not
offer *Department was closed* (`ClosedDepartmentAssignmentsCriteriaFactory::HIDDEN_DRAWER_KEYS`): it shows closed
assignments by definition, and the key in the URL sets no filter. The links to the allocation list in Explore keep
scope, period and *Department was closed* only, because the list does not offer every drawer field.

## Sidebar links

Links in the statistics sidebar carry the scope and the period of the current page with their dependent
parameters (`scope`, `hospital`, `cohort`, `state`, `dispatch_area`, `period`, `year`, `quarter`, `month`).
Comparison parameters and all other filters are not carried; the target view validates the values and
falls back to its defaults (see above). Between the parts of Closures, which share one filter drawer, the
whole filter state except comparison parameters and the page number stays
([ADR 035](../../02-architecture/decisions/035-navigation-tree-and-contextual-sidebar.md)).

## Entry points

- `StatisticsFilterValueResolver` — controller argument resolver
- `StatisticsDrawerFilterValueResolver` — controller argument resolver for pages that offer the whole drawer; a page that
  hides drawer fields calls `StatisticsDrawerFilterFactory::fromRequest()` with their keys
- `ClosureAnalyticsFilterValueResolver` — controller argument resolver for the filter drawer of Closures
- `TopListsRequestModelValueResolver` — controller argument resolver for limit, page, page size and comparison of a top
  list
- `GeographicSegmentSelectionValueResolver` — controller argument resolver for the open segment on the case flow page
- `BenchmarkingFilterValueResolver` — the same for the benchmarking page, with the benchmarking permission
- Analysis Explorer
- Case Flow dashboard

## Scope choice performance

`StatisticsFilterFormChoiceProvider` builds primary/detail dropdowns for scope forms (Explorer edit drawer, benchmarking sides, statistics filter UI):

- Eligible state/dispatch-area IDs resolve to labels via repository `findNamesByIds` (one query per entity type, not N×`findById`).
- Eligible rows, cohort choices, and hospital detail choices are memoized on the provider instance for the request lifetime so repeated form rebuilds (e.g. LiveComponent `refreshEditForm`) reuse the same lists.
- Hospital summaries remain uncached across HTTP requests (user- and permission-specific).

## Code locations

- `src/Statistics/UI/Http/Controller/StatisticsFilterInputFactory.php` (default scope and period)
- `src/Statistics/UI/Application/StatisticsFilterFormChoiceProvider.php` (scope/period choice lists)
- `src/Statistics/Application/StatisticsFilterFactory.php`
- `src/Statistics/Application/StatisticsScopeResolver.php`
- `src/Statistics/Application/DTO/StatisticsScopeCriteria.php`
- `src/Statistics/Application/ComparisonScopeResolver.php`
- `src/Statistics/Application/CellSuppression/` (small cells, #1858)
- `src/Statistics/Application/DTO/StatisticsFilterScope.php`

## Related

- [correctness-checklist.md](correctness-checklist.md)
- [permission-model.md](../../02-architecture/permission-model.md)
- [projection-and-materialized-views.md](projection-and-materialized-views.md)
- [overview-dashboard-performance.md](overview-dashboard-performance.md)
- [analysis-explorer.md](analysis-explorer.md)
