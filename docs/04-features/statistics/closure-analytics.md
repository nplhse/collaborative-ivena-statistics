# Closure Analytics

Closure Analytics evaluates imported `closure_interval` rows. It is separate from
[closed-department assignments](closed-department-assignments.md), which continues to
use the IVENA allocation snapshot `department_was_closed`.

Access to the navigation entry and every `/statistics/closure-analytics` endpoint
requires `ROLE_PARTICIPANT`, like the other participant pages. Closure Analytics left the
beta in #1350; the former opt-in role `ROLE_CLOSURE_BETA` no longer exists. Administrators
inherit `ROLE_PARTICIPANT` and may evaluate every hospital.

Hospital access is enforced in `ClosureAnalyticsHospitalScope` through the existing
`HospitalPermission::Statistics` grants (`HospitalAccessInterface::accessibleHospitalIds()`).
Every closure query — overview, indicators, charts, timeline, events, detail frame,
interval, group and CSV export — receives that id list and never a public scope.
Direct interval ids, numeric event ids, `closureHospitals[]`, and scope
parameters for state, cohort, dispatch area or a foreign hospital are checked on the
same list. A mixed selection keeps only the caller's hospitals. An empty selection
or a user without a statistics grant yields no rows and does not fall back to public
data. The period does not change the hospital list. Linked allocation jumps keep the
existing Explore permissions.

The analysis-context picker uses `AnalysisContextScopeMode::AssignedHospitals` only
when `ClosurePageVariablesFactory` asks for it. It is a single dropdown: participants
see “My hospitals” plus each granted hospital, administrators see “All hospitals”
plus every hospital. Other statistics pages keep the shared scope picker. Closure
analytics is not part of the Analysis Explorer.

## Data and event model

Definitions, the three levels, and the rebuild path are in
[closure-architecture.md](closure-architecture.md).

An imported row stays in `closure_interval`. Matching rows become one analysis
interval; their care levels are a set. Remarks stay on the source row. Only
completed and partial imports are analysed. A non-empty IVENA group id becomes
one `source_group` event per hospital. Two or more ungrouped intervals with the
same hospital and the exact same start and end become a `cluster`. Everything
else is a `single`. The event id is numeric and stays when the same grouping
key is rebuilt. A volume rebuild does not change it. Divergent times or
features stay separate intervals. `other` stays `other` until the volume
evaluation opens SK1–SK3.

## Metrics

- **Individual closures** counts canonical rows overlapping the period.
- **Groups/events** counts hospital-local IVENA groups, coincident ungrouped
  clusters and remaining individual events.
- **Summed duration** adds the clipped duration of every individual closure and
  therefore counts parallel closures repeatedly.
- **Actual closure time** is the union of matching intervals. Five parallel
  two-hour closures are ten summed hours but two actual hours.
- **Exactly one / multiple** first unites all children of each hospital-local
  group or analytical cluster and then partitions actual closure time by the
  number of active events. Children of the same cluster count as one event.

Group and dimension durations are unions of their matching children. Duration
shares may overlap. The reason and urgency cards instead divide each category's
canonical individual-closure count by the total individual-closure count in the
selected analysis context. Because every closure has exactly one value in each of
these dimensions, each card's percentages sum to 100%. The event-type card in the
overview right column divides groups, clusters and individual closures by the
distinct event count, always listing all three types (including zeros) so a
five-child group still counts as one group.

## Period and scope

Periods are half-open ranges `[from, toExclusive)`. An interval is included when
`starts_at < toExclusive AND ends_at > from`. Its duration is clipped to both the
selected period and, in the time series, each individual time bucket.

The source files do not declare their export period. For orientation only, the
application derives a span from the earliest start to the latest end per import
and unites overlapping spans. This span is not a reliable denominator: an export
containing one two-hour closure would otherwise appear as 100% closed. The UI
therefore shows absolute closure durations, explicitly marks the closure share as
unavailable, and never treats time outside the derived spans as open.

Hospital, My Hospitals and an explicit subset of the caller's hospitals are the only
scopes. State, hospital cohort, dispatch area and public scope are rewritten to that
hospital selection; they are not queried. Dispatch-area scope describes the origin
of allocations and is not a closure portfolio. With one granted hospital the URL is
`scope=hospital`. With several, `scope=my_hospitals` is exactly those hospitals, and
`closureHospitals[]` can narrow them. An empty `closureHospitalsSubmitted` selection
stays empty.

For multiple hospitals, times are calculated per hospital and then summed. The
result is cumulative **hospital closure time**, not wall-clock time in which any
hospital happened to be closed. The derived import spans follow the same
hospital-time aggregation but are shown only as orientation.

One or more hospitals, departments, specialities, care levels, reasons, and event
types (group, cluster, or individual closure) can be selected in the page's filter
drawer independently of the shared statistics scope and period controls. The
hospital filter is offered only when more than one hospital has closures in the
current scope and period. Optional from/to calendar dates further restrict the
selected period when filled; they stay empty by default so applying other
filters does not set a date range. The end date is inclusive. Hospital and My Hospitals scopes additionally offer local
`closure_unit` values. In My Hospitals scope, each value is qualified by its
hospital so identical local labels are not applied across hospitals. These
contextual filters apply to metrics, events, development, heatmap and timeline.
Children from the same group or cluster remain one concurrent event after
filtering. Import spans are derived from all rows in the hospital scope and are
intentionally not shortened to the selected dimensions.

The development chart and heatmap show absolute, united closure duration. Their
cells and buckets are not percentages and have no inferred open-time denominator.
The development chart shows the same series as the tile on the
[statistics overview](#closures-on-the-statistics-overview) (`ClosureDevelopmentSeries`):
one point per month without the running month, or one point per day through today
when the period is one month. A month without a closure has the value zero. A month
without closure data has no value, so the line has a gap, and a month that one of
several hospitals lacks is marked as incomplete. The hospital filter also limits the
hospitals this rule looks at. The key figures include the running month. Without a
completed month with data, a sentence replaces the chart. Hours on the chart are
whole numbers.

### Timeline

The timeline uses the period selected on the page, with the same limits as the
overview. It starts with a table of the months: closure duration (union per
hospital) and number of events. The whole period has one row per year; every
other period has one row in chronological order. A month outside the period stays
empty. The current month is included and has a dashed outline. A selected single
month starts in the month view.

| View | Opened from | Time axis |
|---|---|---|
| Month | a month of the table | calendar weeks and days |
| Week | a calendar week | days |
| Day | a day of the month or the week | hours |
| Year (optional) | the year in the table or in the breadcrumb | quarters and months |
| Quarter (optional) | a quarter of the year, or the breadcrumb | months and calendar weeks |

All of these views have the same layout: one line per hospital, department and
urgency, and one bar per closure. Intervals of the same event in one line that
touch or overlap form one bar. A bar opens the detail page of the event or the
closure. Its label has the type and the real start and end, also when the closure
begins before the view or ends after it. Views are limited to the selected period.

The total above the table or the lines counts each event once. An event that
reaches into two months counts in both months, but once in the year and in the
total, so the months can add up to more than the total.

Year, quarter and month use one colour. The week and the day show groups (striped),
clusters and individual closures in the colours of the event table. An empty month
or line does not prove that the department was open.

Below the timeline, the data coverage of the overview is shown for the selected
period: only the months of the period, and only the days of a gap inside the period.
It does not follow the drill-down. It exists for a single hospital; with several
hospitals in the scope, a sentence says so.

Hospital-local `closure_unit` labels are grouped by hospital id and label. Identical
labels from different hospitals are not merged. The overview lists them in a
paginated table with hospital, unit name, share, event count, and actual
duration (`Dauer`). The unit name wraps inside its cell and does not repeat the
hospital. Page sizes are 25, 50, and 100, defaulting to 25 rows sorted by
duration descending. The table uses `unitsSort`, `unitsOrder`, `unitsLimit`,
`unitsPage`, `unitsColumns`, and `unitsColumnOrder`, so its state stays
independent of the event table. Visible columns, their order, the page size,
and the sort chosen in the sort menu are stored per user under
`statistics.closure_analytics.units`. A link can still override that layout for
one request; saving the layout removes those parameters so the stored choice
applies again. The unit name stays visible. It opens the closure-unit profile
for that hospital and label. The profile keeps the scope, period, and the
remaining contextual filters, and its timeline action applies the same unit.

Stored timestamps are Europe/Berlin wall-clock values. Temporal analytics converts
them to an absolute timeline before calculating elapsed durations, so daylight
saving changes produce 23- or 25-hour days.

Allocations are counted from the same population as on every other statistics
surface: rows of `allocation_stats_projection` (#1790). The profile phases read
it directly. The other queries read `allocation` for its public ID and names, restricted to rows in the projection
(`ClosureAllocationPopulationSql`). After deduplication both tables hold the same
rows; the restriction matters while the projection of a new import is still
being built. Closure bounds are absolute instants; they are converted to
Europe/Berlin wall-clock time before they are compared with the allocation
`created_at`, which is stored as wall-clock time.

The overlap queries use the existing period and hospital-period indexes. A local
`EXPLAIN (ANALYZE, BUFFERS)` run of the all-time event sweep over 10,218 raw rows
completed in about 77 ms; no additional materialized view or index was justified.

## Event table

The Events tab uses the shared `DataTable` and keeps groups, analytical clusters
and individual closures in one list. The event column only shows the type badge.
Group and cluster rows move the compact child preview into the department
column. The flyover lists each contained closure with the department name as
the title, the Berlin time span as smaller muted text underneath with a clock
icon, and the urgency badge on its own last line. Care levels in the
table show the code of the urgency (`SK1` to `SK3`, in English `SC1` to `SC3`)
with the name as tooltip; filters and the closure details show the name after the code. Event type badges stay in a blue/violet
family. Closure reasons use quiet gray badge fills, not just gray text. Local closure units stay
uncolored for now. Optional speciality,
urgency, reason and local closure-unit columns stack multiple values behind a
flyover instead of repeating every badge inline.

The table can be switched to an individual-closure view. That view paginates and
sorts canonical intervals directly and therefore shows one unambiguous
speciality, department, urgency, reason and local closure unit per row. Its event
badge still links each interval to its IVENA group or analytical cluster. The
The compact view switch lives in the table header and is transient: it preserves
scope, period and Closure filters. The buttons show short labels (`Cluster` /
`Single`) and keep the longer explanation on hover: grouped/clustered events
versus showing events individually.

The default event-table order is start, end, hospital, event, speciality,
departments, count, urgency, sum, duration, reason, and local closure units.
Start, event, and duration stay required; the other dimensions can be hidden
from the column picker. Short headers (`Count`, `Sum`, `Duration`, `Reason`)
are table-only; KPI and filter copy keep the longer names.

The table uses shareable GET state. `page`, `limit`, `sortBy`, `orderBy`,
`columns`, and `columnOrder` are carried alongside scope, period, and Closure
filters. Page sizes are 25, 50, and 100. The header uses compact outlined button
groups: the view switch with short labels, then sort plus columns, and a
separate whole-table reset, all in the same compact label style. The sort
flyover is a small form for column, direction, and page size.

Authenticated users can save visible columns, the complete left-to-right order,
and page size under the stable preference key
`statistics.closure_analytics.events`. Hidden columns keep their configured
position. Explicit presentation parameters in a shared URL override the stored
defaults for that request. Row sorting and all analysis state remain transient.
Reset deletes only this table preference and does not change the
selected scope, period, or Closure filters.

Sorting happens in PostgreSQL before pagination. Public sort keys are mapped to
fixed SQL expressions and the direction is restricted to `asc` or `desc`; invalid
values fall back to start time descending. Column keys are likewise validated
against the declared table configuration. No request value is interpolated as an
arbitrary SQL identifier.

The events table can export the current view as CSV (`/statistics/closure-analytics/export.csv`).
The file uses the same scope, period, Closure filters, event/interval view, sort
allowlist, and resolved visible columns (including left-to-right order) as the
HTML table. Pagination is ignored: the stream contains every matching row, not
only the current page. Cell values are semantic (translated labels, Berlin
datetimes, humanized durations), not HTML. Presentation preferences still apply
when the URL does not override columns.

## Event and interval detail

Group, cluster and individual-closure detail pages follow the Explore entity-show
layout: avatar and `h1`, a muted meta line, back to the events list, an 8/4 card
grid, and an Actions sidebar. The meta line links the hospital name to its
Explore profile, then shows the Europe/Berlin start and end, the actual event
duration, the event-type badge, and the numeric event id. The side card keeps
the affected specialities, departments and care levels, the member count, the
source-group id, and the summed duration only when it differs from the actual
duration. Count and both durations stay in the KPI card below the allocations
action.

The event page has two in-page tabs, `tab=overview` (default) and `tab=course`.
Overview shows the day timeline and the member table. Assignments that arrived
while a department was closed (any SK / urgency) are listed on the course tab in
the **Währenddessen** phase table, not in a separate sidebar card. The sidebar
action is still the date-wide `createdFrom` / `createdUntil` jump to Explore and
can use `my_hospitals`.

Course volume defaults to the **closed-department** projection
(`volumeSeries=department`, also the default). On the observed-vs-expected
assignments card, a scope switch reloads charts, KPIs, and windows for
`volumeSeries=speciality` (affected specialities of the event). While
department scope is active, the lower **course against the reference** chart
adds a dashed speciality ratio line only (no extra lines on the assignment
chart). Interval detail stays on department scope without that card switch. Optional
background bars for SK1–SK3, resuscitation room and cath lab are toggled in the chart
area and do not change the main series. A compact breakdown table lists observed
assignment counts for all categories in the three ±6 hour windows. Below that,
a Turbo Frame (`stats-closure-event-assignments`) holds the phase bar, local list
filters, and the paginated table. Phase buttons use short labels (`Davor`,
`Währenddessen`, `Danach`); the exact half-open window is shown separately. List
filters use the query key `assignmentList` and reset pagination. The global
`volumeGroup` selector is removed from charts; main lines always use
`ClosureVolumeStratum::All`.

The course header switch `volumeSeries=department|speciality` drives the charts,
the sidebar observed-count table, and the assignment list together: **closed
departments** (`department`) vs **affected specialities** (`speciality`), with
the same semantics as the volume projection. Row counts are not required to
match the decimal **observed** cells in the volume window table, which come
from the hourly projection.

Assignment rows in the course table are enriched with context: whether the
department belongs to the event, and whether a matching analysis interval
(hospital, department, care level / SK rule, half-open `[start, end)`) was
active at `created_at`. Badges distinguish affected departments, other
departments in the speciality (speciality population only), and rows closed at
assignment time. The interval
detail list under the day timeline uses the same SK-aware overlap join on the
analysis interval id. Allocation detail links use `data-turbo-frame="_top"`.
Allocation detail links still require `ROLE_PARTICIPANT`.

### Reading the course charts

A closure lasts at most 24 hours. The course charts focus on its edges: six
hours outside the closure (`ClosureVolumeReferenceConfig::CONTEXT_HOURS`) and
three hours inside it after the start and before the end
(`INNER_FOCUS_HOURS`). On the event and interval course, a closure longer than
six hours keeps its first and last three hours; `ClosureVolumeChartFocus` hides
every hourly bucket that lies completely between them, and
`ClosureVolumeChartFactory` puts one gap point in their place (`gapIndex`,
`hiddenHours`). The line, bar and speciality reference series are filtered the
same way, so their points stay aligned. The gap is drawn as a grey slot with a dashed border
labelled “n h ausgeblendet”, and a note above the charts says that the key
figures and the window table still count the whole closure. A running closure
ends at “now” for this purpose and shows “läuft noch” instead of “Ende”.

All course charts use a slot axis instead of categories: slot *i* covers
`[i, i + 1)` and its value sits in the middle, so markers can sit exactly on
the boundaries between hours. The axis labels name boundaries (clock times on
the event and interval course, `−1 h`, `0 h`, … on profile courses). The line
for the start is the left edge of the first closed hour, the line for the end
the right edge of the last closed hour; on a profile course both sit on 0 h, and
the blue band ends or starts exactly there. On narrow charts only every n-th
boundary is labelled, but the axis ends, start and end always are.

Both course charts on the event and interval pages use the same markers: a blue
band for this event’s closure, labelled lines for “Beginn” and “Ende”, grey
dashed bands for other closures. The upper chart shows observed and expected
assignments per hour; the lower one shows observed ÷ expected × 100 for the same
hour, with a labelled 100 % line that always stays inside the axis. Each chart
has a question as subtitle and a collapsed “So liest du das Diagramm” help that
explains one point, observed, expected (reference weeks, minimum slots) and the
denominator. The wording avoids “Rate”; the unit is “Zuweisungen je Stunde”.

Profile course charts use the same window: −6 h … +2 h around the start and
−3 h … +5 h around the end (`ClosureProfileCourseQuery::courseOffsets()`). The line at
0 h is labelled “Beginn” or “Ende”, the x-axis says “Stunden relativ zum Beginn”
or “… Ende”, and the values are means in assignments per hour, every event
weighted the same. A median of sparse counts is 0 in most hours and hid the
volume (#1020). The phase breakdown below keeps its ±6 hour windows.

Profile course charts mark closure relative to hour 0 (start- or end-aligned)
with a share of contributing events still in closure per hour bucket. Optional
background bars (SK1–SK3, resuscitation room, cath lab) use the same toggles as event
volume charts. Profile pages expose `assignmentPhaseBreakdown`: per-event totals
and means across the profile’s events in ±6 hour windows and the same
speciality/department population as the course analysis. For a constellation
that is the affected specialities, the “Fachrichtung (Diagramm-Logik)” population
of the event page, so a profile with one event shows the event page's numbers.
Allocation times and event bounds are both Berlin wall-clock values and are
compared as they are (#1020). Summed totals may count an allocation more than
once when event windows overlap; the UI states that explicitly.

An event is **evaluable** for the phase breakdown when the allocation imports of
its hospital cover the whole window from 6 hours before its start to 6 hours
after its end (`ClosureCoverage`, the same export periods as for the volume
reference, #1842). A covered event without allocations counts as 0 / 0 / 0 and
lowers the mean per event; an event whose window is not covered is left out as
missing data. While a hospital has no derived export period, a zero cannot be
told from a missing import, so an event then needs at least one allocation in its
window.

“Ganze Schließung” shows two deviations: the mean rate per hour with every event
weighted the same, and the deduplicated total volume, in which long closures
weigh more. They can have opposite signs; the page says so when they do.

The timeline uses the Europe/Berlin calendar day, midnight to midnight, so a
two-hour closure sits on a 24-hour axis. Closures that cross midnight are split
across consecutive days. The current event’s segments use a contour and a
stripe, the label “Aktuell”, and `aria-current`. Neighbouring context stays
faded. The track shares the 64rem minimum width of the day header. Each time the
page is opened, the timeline scrolls sideways once, so that the first current
segment starts 16 px after the sticky label. When the overview tab is hidden at
first, this happens when the tab is shown. The timeline then stays where the
reader scrolls it. “Zum Ereignis” repeats the positioning. The date of each day
and the department names stay at the left edge while the timeline scrolls.
Opening the course tab resizes the charts, because ApexCharts otherwise measures
a hidden pane as width 0.

Interval detail still lists allocations whose `created_at` falls inside that
interval’s department window.

Automated checks cover the hospital link, the side card without the event
window, both tabs, the half-open population query
(including a department that is not closed, excluding it from the closed
population, no duplicate when several members match, and a page of 10), and the
current-segment markup plus the jump button. The running page at
`https://127.0.0.1:8000` redirects this browser to `/login`, so scroll position,
chart width after the tab change, a narrow viewport, and dark mode were not
observed in the live UI.

## Clinic profiles

Hospital, speciality and department names in the three breakdown cards open the
matching profile, as does each local closure unit in the overview table. The
**Constellations** tab (last tab) lists non-redundant **constellations**
in a paginated data table with search (`profileQ`), sort, and column preferences.
Each row shows speciality and department facets (badge stacks like the events
list), SK and reason badges, a link to the constellation profile, and a composition
dropdown with every member combination. The event list is opened from the
profile detail, not from this table. A constellation row
is omitted when, in the selected period, every event
with that signature uses exactly one closure unit and every homogeneous event on
that unit carries only that signature (strict bidirectional match with the
closure-unit profile). Statistics stay on the unit profile; the constellation
route remains available by URL.

A row that belongs to one hospital opens that hospital's profile. A speciality or
department that spans several hospitals in the current scope opens the same
profile across that scope. The event page links the constellation only when it
is not redundant to the event's local closure unit; speciality links are unchanged.

Both profile pages use the event-detail header: hospital link, profile name,
and KPI cards. The composition is a second in-page tab, `tab=composition`,
rendered as a data table. Each row is one combination of speciality, department,
care level and reason, plus the department provenance. A department that appears
only in assignments is a row without care level or reason. The period picker and
the closure date filter are the same controls as the rest of closure statistics.
Access stays `ROLE_PARTICIPANT` and the hospital scope.

KPIs are the event count, how many of those events have at least one volume
piece of quality `reliable` or `limited` with positive evaluable seconds, the
equal-weighted duration (union per event, then median, interquartile range and
mean; under five events the individual values), care levels as “events that
contain this level”, and the weekday and start hour in the closure heatmap.

The data stock uses the same year heatmap as catalog coverage on a department
page. Each cell is one year and shows how many profile events overlap it.
Years inside the row without events stay empty. Years after the current year
are future cells. The period above the grid is the first and last closure of
the profile in the selected range.

The timeline and the event list receive `closureProfile` together with the
period. Event rows still open the event detail. The course charts read the
volume projection; opening a profile does not rebuild it. Below four
contributing events the course card shows an empty state that asks to widen
the period, choose another care level, or loosen the filters. The
whole-closure block still shows the count. When enough events contribute, it
shows the equal-weighted rate and, separately, the deduplicated total volume,
labelled as a deviation from the reference.

The key, the department provenance, the populations, the two time axes, the
equal event weight, the quality rule, and the limit that no hospital structure
is stored are described in
[closure-architecture.md](closure-architecture.md).

## Duration and time burden

A dedicated tab, `/statistics/closure-analytics/duration`, shows event durations,
department concurrency, phases and gaps. It reuses the same clipped
`valid_closures` and `observed_segments` as the rest of Closure Analytics,
loaded once, and the same analysis context and hospital scope. The overview
KPI row shows actual closure time, the deviation of observed and expected
assignments, and the share of expected hospital volume. The duration tab
counts distinct departments.

An event keeps its `event_key`. Its duration is the union of its clipped child
intervals, so department or reason joins do not multiply the count or the
duration. A department observation still drives concurrency: one union per
`(event_key, department)`. A speciality observation is one union per
`(event_key, speciality)`, so several departments of the same speciality do
not multiply that speciality’s duration. A reason observation is one union per
`(event_key, reason)`. An event with
several reasons appears once in each of those groups; the group counts must not
be added. A null reason is labelled “Ohne Angabe” / “No reason given”.
`not_specified` stays the explicit “k. A.” category.

Quartiles use the same linear interpolation as
`DescriptiveStatisticsCalculator` (Hyndman–Fan type 7, equivalent to
`percentile_cont`). Box whiskers follow the 1.5-IQR rule and stop at the
outermost values inside the fences; points outside the fences are outliers.
Fewer than five observations are drawn as individual values. The chart keeps
the ten specialities or reasons with the most events. Ties break by name, then
id. The selected rows are then ordered by median duration. Displayed durations
round exact epoch seconds to minutes with the existing formatter. Shares and
the 100% check use the unrounded seconds.

Phases are merged per hospital on the half-open timeline: the next interval
joins the phase when its start is less than or equal to the current end.
Hospitals are never merged. A pause is only the gap between two phases of the
same hospital, and only when that whole gap lies inside estimated import
coverage. Open time at the edges of the window counts toward “no department
closed” and is not a pause. With fewer than two phases in a hospital, that
hospital contributes no pause. If no pause remains, the UI says “Not
computable”. A department filter builds phases only from the selected
departments, still separately per hospital. The timeline drilldown does not
repeat these figures.

Evaluable time is the sum of `observed_segments`, already cut to the analysis
period and, in this section only, to the current Europe/Berlin wall clock.
Future time is not part of the denominator. Unobserved gaps between imports are
excluded rather than treated as open. Inside a span, absence of a matching
closure counts as no department closed. That span is still only the earliest
start and latest end per import.
Department and other context filters do not shorten the span; they choose which
closures count. Department concurrency is a sweep of distinct departments per
hospital. The three shares — none, exactly one, several — add up to the
evaluable hospital time. “Per 24 h” multiplies a share by 24 hours and is a
normalised average, not a claim about each calendar day.

## Loading of the overview

The overview page renders only the controls (filters, scope, tabs, period); every block with a closure calculation
loads in its own lazy frame (`LazyFrame`, #1012), each with its own route in `ClosureAnalyticsController`:

| Frame | Route | Content |
|---|---|---|
| `stats-closure-duration` | `app_stats_closure_analytics_overview_duration` | Actual closure duration |
| `stats-closure-volume-burden` | `app_stats_closure_analytics_volume_burden` | Volume deviation and share (see below) |
| `stats-closure-analysis` | `app_stats_closure_analytics_overview_analysis` | Development chart, heatmap, breakdowns, closure units, empty state |
| `stats-closure-data-coverage` | `app_stats_closure_analytics_overview_coverage` | [Data coverage](#data-coverage-of-the-imports); only with one hospital in scope |

Every frame route takes the query of the page and runs the same scope redirect, filter and criteria as the page, so
it applies the same hospital access. Links inside the frames leave the frame (`target="_top"`) and lead to the page.
A failing block shows a notice in its place; the rest of the page stays. The filter drawer of all closure tabs still
reads closure events for its choices on the page itself.

The three key figures tell missing data from a period without a closure (`_data_state.html.twig`). When no closure
import of the selected hospitals reaches into the period (`ClosureMonthCoverage::reachesInto()`), all three show "–"
(not available). When an import does, but no closure matches, the duration is "0 min", and the deviation and the share are
"n/a" (not applicable). A period with closures always shows its duration, also when the imports have no export period.

The analysis frame and the duration frame keep their results per criteria in the pool
`cache.statistics.closure_volume` (`ClosureOverviewCache`, #2589), next to the volume burden below: the analysis frame
runs the base CTEs of `ClosureTemporalSql` about ten times, which took several seconds per request. The key also holds
the current month, because the development chart runs until it. Like the burden, the entries are cleared by every
closure rebuild and every removal of hospital data, otherwise they live 90 days (#3205), and the warming after a rebuild
fills them for the same criteria as the burden. The key also holds the write version of `hospital`, `department` and
`speciality`, so a renamed entry shows at once.

`ClosureTemporalQuery` runs its queries over the base CTEs with `SET LOCAL jit = off` in a short read transaction
(#2589). The planner overestimated the base by far (the lateral join over `closure_analysis_source`), so PostgreSQL
compiled every query with JIT: on a copy of the production data about 0.65 s of compilation for a query that runs
about 1 s, and twice the time for a scope of all hospitals.
The queries of the closure profiles do the same through `WithoutJitTrait` (#3517). The bars of all courses of a profile
come from one query per direction (`ClosureProfileCourseQuery::courseBarSeries()`), grouped by speciality.
A profile page resolves its closures once (`ClosureProfileQuery::eventIds()`) and passes the ids to the course and phase
queries, as one array for `= ANY(:profile_event_ids)`. PostgreSQL then knows the events when it plans the query. With a
subquery over the base it read every hour of the hospital. The allocations before, during and after the closures come
from `allocation_stats_projection`, which has an index on hospital and creation time.

The base CTEs do not join `closure_analysis_source` (#2740). Only the interval detail shows the latest recorded and
changed time of an interval's sources, so `ClosureIntervalDetailQuery` reads them for its one interval. On a copy of
the production data this makes every query over the base about 45 % faster.

### Data coverage of the imports

With one hospital in scope, the overview shows for allocations and closures which months the completed imports cover, in
the [shared display](../../03-development/design-guidelines.md#data-coverage-of-a-period), with a table of the gaps
(`ClosureImportCoverage`). Only the export periods of the imports count:

- A month is covered when the imports cover every day of it, also when it has no records.
- A gap of at most three days at a month start is bridged ([closure-architecture.md](closure-architecture.md), #1019).
- The grid runs from the first covered month to the current month, independent of the period of the page.

The period of a closure file runs from its first to its last closure. In a hospital with few closures, a month can
therefore be "partly covered" although its file is complete.

Two other displays have their own rule, so the same month can look different there:

- *My hospitals* also needs allocations in the month, and it bridges no gap
  ([my-hospitals.md](../allocation/my-hospitals.md#monthly-coverage)).
- The [statistics overview](#closures-on-the-statistics-overview) counts a month as soon as a closure import reaches into
  it.

## Closures on the statistics overview

The section "Capacity and closures" of the overview (`GET /statistics/overview/capacity`, #3199) shows forced
allocations and, for the viewer's own hospitals, closures. `ClosureOverviewSummaryFactory` builds the closure part from
the same criteria and the same cache as this page, so the figures are equal:

| Figure | Definition |
|---|---|
| Closures | `closureCount`: closure intervals that overlap the period |
| Closed time | `closedMinutes`: time with at least one closure per hospital, cut to the period |
| Closed time over time | `closedMinutes` per month, or per day when the period is one month; without the running month |

- **Scope:** only one hospital or "my hospitals", with the access rules of this page. Closure Analytics falls back to
  the own hospitals in every other scope. The overview leaves the closures out there, because its other figures belong
  to the wider scope.
- **Filter drawer:** a closure has no patient, so the closure part is left out while the filter drawer is active.
- **Missing data (`ClosureMonthCoverage`):** a month has data as soon as the export period of a completed or partial
  closure import reaches into it. The export period is derived from the first and the last closure of a file, so a check
  by day would find a gap in almost every month. A closure that runs into the next month therefore also covers that
  month. A month without data has no value, so the line has a gap, and the card says "Data for 8 of 12 months".
  If no import reaches into the period, the closure part is left out.
- **Several hospitals:** a month is marked as incomplete when a hospital lacks it between its own first and last month
  with data.
- An import without an export period does not count. This includes a file without a single closure, so it cannot show a
  month as "0 closures".

## Expected allocation volume

The overview KPI row shows the deviation of observed and expected assignments
during closures, and that expectation as a share of the hospital's expected
volume. It does not replace the duration tab and it does not claim lost
patients, diversion or a causal effect. Deviation is observed minus expected.
A relative deviation is omitted when the expectation is zero or missing. The
separate volume block is not shown on the overview. Both volume cards load in
the lazy Turbo Frame `stats-closure-volume-burden`
(`/statistics/closure-analytics/volume-burden`, same query as the page), so the
rest of the overview does not wait for the calculation. Until they arrive, a
skeleton of both cards shows that they are still loading. The result is cached
per criteria and stratum in the pool `cache.statistics.closure_volume`
(`ClosureVolumeBurdenCache`). Every closure analysis or volume rebuild clears the
pool, so new imports show at once; otherwise an entry lives 90 days (#3205). A
closure that is still open when the cards are calculated keeps that state until
the pool is cleared. After a manual change to the projection tables, clear it with
`php bin/console cache:pool:clear cache.statistics.closure_volume`.
On the first day of every month and after every deploy the pool is cleared and warmed again for
all hospitals with closure data (#3205).
Before the cache is asked, the frame checks with `ClosureTemporalQuery::hasClosures()`
(an `EXISTS` over the same closures as the KPI row) whether the criteria have a
closure at all; without one it shows no cards. On a cache miss
`ClosureVolumeProjectionQuery::hasRows()` checks with `EXISTS` whether the volume
projection has rows for the hospitals (#1195). Neither check is cached.

After every successful volume rebuild the cache is warmed again (#1012): the rebuild queues
`WarmClosureVolumeBurdenCache` for all hospitals with closure data (`async_priority_low`, not inside the rebuild, so
its lock and runtime stay the same). A rebuild of one hospital also clears the entries of the others, so it warms them
all (#3517). `ClosureVolumeBurdenWarmer` warms, for every user who may see one of
these hospitals (owner and grants with the Statistics permission), the default overview, "my hospitals" and
each hospital alone, and last the default overview of the administrators (all hospitals), without closure filters and
in the default period. It builds the criteria like
the frame does (scope redirect, statistics filter, closure filter), so the warmed keys are the ones the frame
asks for; users with the same scope share an entry. It stops early while a closure rebuild is pending and
after 100 distinct criteria, and logs `closure_volume_burden.warmed` with the counts, the duration and the peak
memory. For the same criteria it also warms the analysis and the duration frame (`ClosureOverviewCache`, #2589) and the closure
series of the statistics overview (#3199).
Other filter combinations stay lazy.

The share divides the summed expectation during closures by the summed expected
volume of the hospitals in scope (#1013). That denominator only counts time
with closure data: per hospital, the selected period (or, for "all time", no
lower bound) intersected with the coverage of its closure imports, cut to now.
Coverage is the same `ClosureCoverage` as for provisional events, including the
month-edge rule. While a closure import has no derived export period yet, the
span from the hospital's first closure start to its last closure end, in whole
Berlin days, stands in for it. Hospitals without closure data are left out of
the denominator rather than counted with their full volume; if no hospital in
scope has closure data, the share is not computable. The expected volume uses
the closure reference rules per calendar month: 4 weeks before the first day of
the month and 4 weeks after its last day, never later than now, with the month
itself left out. Reference days follow the allocation import coverage as above.
A month at the start of the data therefore takes its reference from the weeks
after it, and rates follow the volume over the years instead of one reference
before the period. The card's hint names the denominator as the expected volume
while closure data exists.

The primary series is the closed department (`scope = department` in
`closure_volume_hour`). The closed departments and care levels are listed in
the UI. On the event course tab, an optional speciality reference overlay uses
`scope = speciality` (broader than the closed units). The hospital series is
context and comes from the hospital volume on the same rows. There are five metrics (ADR 015): SK 1, SK 2, SK 3,
resuscitation room (`requires_resus`) and cardiac catheter (`requires_cathlab`). Care
levels emergency, inpatient and outpatient close SK 1, SK 2 and SK 3; care level
`other` is stored as `other` and closes SK1–SK3 only in this evaluation. Shock
room and cardiac catheter count allocations of every urgency and count as
closed only while SK1–SK3 are closed in the same department at the same time.
They must not be added to each other or to the urgency metrics. Metrics an
event did not close are calculated for comparison only; the event page names
both groups, and its figures count the closed SK metrics. No ABCD score and no
conspicuous-score threshold exist in the allocation model, so that view is not
offered.

The reference for a closure is symmetric (ADR 015): 4 weeks before its start
(`app.closure_volume.reference_weeks_before`) and 4 weeks after its end
(`app.closure_volume.reference_weeks_after`), of the same weekday and clock
hour. The closure itself, including gaps between its segments, is never part of
it. Only hours that lie fully inside one side of the window, inside import
coverage and outside known closures of the same population are used.
`app:statistics:rebuild-closure-volume-projection --reference-window=backward --apply`
rebuilds with all weeks before the closure, for comparisons only. A partly closed reference hour is dropped. At least 4 such
hours are required (`app.closure_volume.minimum_reference_slots`). Otherwise the
same weekday and the existing day-time bucket (night, morning, afternoon,
evening) are used, again with at least 4 hours. Below that, the expectation is
missing rather than zero. Expectation for a span is the hourly rate times the
actual epoch seconds, so a twelve-hour closure is not half of an average day.
Durations use Europe/Berlin, including 23- and 25-hour daylight-saving days.

Coverage comes from the derived export periods of the hospital's imports. A
covered day without assignments is a real zero. A gap of at most three days that
contains a month start and lies between two imports of the same type counts as
covered: these are quiet days at the edge of monthly exports (#1019). The open end
after the last import stays uncovered until the next month is imported. Only while no period is derived
does a Berlin calendar day count as covered when the hospital has at least one
row in `allocation_stats_projection` on that day; then a genuine hospital-wide
zero day cannot be distinguished from a missing import. Uncovered days are left
out of the reference and are not stored as zero observations.

An event is **provisional** while the imports do not yet cover the four weeks
after it: first assignments (`awaiting_allocations`), then closures
(`awaiting_closures`). Its results can still change with later imports. The
event list and the event page show a "provisional" badge with the reason, and
the filter drawer offers a result status filter (final, provisional). The filter
applies to the list, the KPIs, the profiles and the export; events without
volume results match neither state.

The context around an event is 6 hours before the start and 6 hours after the
end. The context, the 1, 3 and 6 hour windows and the ±6 hour assignment
windows count elapsed hours, also in the nights the clocks change
(`ClosureVolumeClock::hoursBefore()` / `hoursAfter()`, #2325): 6 hours before
05:00 CET on the last Sunday of October is 00:00 CEST, not 23:00 CEST. Overview figures are clipped to the selected period and to now. A clock
hour that the period cuts is weighted by the overlap inside that hour. Detail
figures use the full closure and the cumulative 1, 3 and 6 hour windows before
and after it, even when they extend beyond the overview period; the page says
so. Follow-up windows are omitted while a closure is still running. The projection
cuts the context into clock-hour pieces and also at the edges of the 1 and 3 hour
windows (#1018), so every window consists of whole pieces: a closure from 15:25
has a −3 h window from 12:25 that counts 12:25–13:00, not the whole hour
12:00–13:00 and not nothing. Each partial
hour counts allocations with `created_at >= start AND created_at < end`. The course
chart merges the pieces of one clock hour outside the closure back into one point. Windows
influenced by another closure of the same population, or windows that are
incomplete or not computable, stay visible and are excluded from the before/after
comparison. The chart uses consecutive hour pieces of the department series.
100 percent means the observation matches that series' own reference.

Overlapping hour pieces of the same population are united before summing. Event
totals are not the sum of child totals. Several hospitals are summed as
numerators and denominators; their percentages are not averaged.

`app:statistics:rebuild-closure-volume-projection --apply` rebuilds the analysis and
then `closure_volume_hour`. A full rebuild swaps the side tables. A hospital
rebuild replaces only that hospital in one transaction. The previous table stays
readable until commit. The projection stores no method version. Closure imports
schedule analysis asynchronously; the same run then builds volume for those
hospitals. An allocation import schedules volume only for its hospital, after
the allocation projection. Deleting closure sources schedules analysis; deleting
only allocations schedules volume. A retry cleanup does not schedule a second
rebuild. The worker memory limit stays 256 MB. The build walks one hospital in
weekly partitions and logs runtime and memory per partition.

**Storage (#3507, v0.5.1-beta).** Two tables hold the projection (`ClosureVolumeHourStorage`):

- `closure_volume_population`: one row per event and population, with the values that are equal for all its hours:
  relevance, number of closed departments and reference cutoff per metric, and the provisional reason.
- `closure_volume_population_hour`: one row per population and hour, with small counters per metric and one bit per
  metric for each flag. The duration belongs to the key, so metrics that cut an hour differently get their own row. The
  hours are deleted with their population.

`closure_volume_hour` is a view that returns one row per metric. It calculates the expected volume, the evaluable
seconds, the reference mode and the quality from the counters. The expected volume uses the floating-point formula of
the rebuild, so the values are the same as the calculated ones. Do not filter on the calculated column `quality` when
the values themselves decide: PostgreSQL has no statistics for it and then expects far too few rows.

Not stored are the scope `hospital` and metrics that an event did not close (relevance `none`), because no page reads
them. The hospital volume is still on every department and speciality row. Its expected value uses the reference window
around the closure of this population, not the window around the whole event as in the former hospital rows. On a copy
of the production data of December 2026 the projection needs 426 MB instead of 2.2 GB.

The migration and the publishing of a rebuild run as SQL inside PostgreSQL and load no rows into PHP. A full rebuild
still fills a build table with one row per metric first, so it needs several times the final space for a short time
(3.8 GB on that copy, temporary files included). A rebuild of single hospitals replaces their rows; autovacuum frees the space of the
old rows for the next rebuild. Writes go to the tables, never to the view.

The view repeats the formula of `ClosureVolumeRate`. A change of the formula therefore needs a migration that creates the
view again and a full rebuild. `ClosureVolumeHourStorageTest` fails when only one of both changes.

### Volume read performance

Department scope can return more `closure_volume_hour` rows per event than
speciality scope (one grain per closed department). Overview burden aggregates
across all filtered events. Before release, compare Symfony profiler timings for
overview burden, event course, and interval detail against the previous
speciality read path; `EXPLAIN (ANALYZE)` on `draftsForEvent` and `burdenTotals`
should use indexes on `(event_id, scope, …)`. The speciality reference on the
department course view runs a second `draftsForEvent` (speciality) only to build
the optional ratio reference line; `volumeSeries=speciality` replaces the primary
series instead of overlaying it.

Overview burden sums the filtered closure hours in one query
(`ClosureVolumeProjectionQuery::burdenTotals`, #2740), because a single hospital
already reaches more than 100,000 rows. Each population hour (hospital,
speciality, department, metric, wall-clock bucket) counts once: among its rows
that overlap the period, the one with the earliest reference cutoff. Its observed
and expected area count with the share of the bucket inside the period, measured
on the wall clock. A bucket inside the period counts in full, also the repeated
hour of the fall-back night, whose one bucket holds both passes (#2772). On a
copy of the production data this is two to three times faster than streaming the
rows to PHP and summing them there, with the same results. The hospital baseline loads hourly counts one hospital at a time, only for its
closure data ranges plus the reference weeks around their months, and walks
those hours with `ClosureVolumeClock::buckets()` instead of a list. Rates are
resolved once per calendar month and urgency.

## Allocation matching

The course-tab assignment list and the interval detail list use the care level
to SK rule of [closed at assignment](closure-architecture.md#closed-at-assignment),
limited to the intervals of the event. The Explore allocation list filters by
the same rule across all intervals (`closureAtAssignment`). The volume view above
is separate from both lists. No value is derived from `department_was_closed`,
and the dedicated Notzuweisungen statistics module is not changed.
