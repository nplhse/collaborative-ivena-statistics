# Statistics in the pilot

Descriptive only, for the own hospital: coverage, encounters by arrival route and link status, MTS
categories and diagrams, process times recomputed from timestamps (median, IQR), disposition and
care level. No cross-hospital aggregates.

## PZC ↔ MTS comparisons (linkage bias)

Decided in [ADR 033](../../../docs/02-architecture/decisions/033-learning-plausibility-table.md#bias-in-pzc--mts-analyses)
and the [ADR 030 amendment](../../../docs/02-architecture/decisions/030-encounter-allocation-matching.md#amendment-matcher-120)
(#1156). Since matcher `1.2.0`, pass 2 adds a bonus when the allocation's PZC and the visit's MTS diagram are
plausible together. A link the bonus made agrees in PZC and diagram because it was chosen for that agreement, so
linked data shows more agreement between IVENA and the ED triage than the true pairs have. Pass-1 links (EMS
arrivals) never use the diagram.

**Where the flag comes from:** `encounter_match.plausibility_decisive`, written by the matcher in pass 2: the pair
would not have reached its status (automatic link ≥ 0.90, proposal ≥ 0.50) with the bonus removed from every
candidate of the allocation in that pass ([matching](matching.md)). Pass-1 pairs, pairs of matcher versions before
`1.2.0`, runs without an active snapshot and pairs created in the review are never decisive. A decision keeps the
flag: an automatic link confirmed later still carries it. `plausibility_snapshot_id` names the snapshot that scored
the pair.

**Today:** only the [Analysis Explorer](#dimensions-in-the-analysis-explorer) can compare an IVENA attribute (PZC,
indication, urgency) with the visit's MTS triage; it leaves the MTS values of links the bonus decided out. The
[hospital overview](#hospital-overview) counts MTS categories and diagrams over all visits, linked or not; the
[case card](#case-card-hospital-course) and the [match review](match-review.md#match-review) show single pairs. Nothing is excluded
from them, and their numbers do not change with #1156. The overview's IVENA link tab shows how many automatic links
the bonus decided ("of which decided by the plausibility bonus"), so the size of the affected group is visible.

**Rule for any analysis that compares PZC, indication or urgency with the MTS diagram, indicator or category on
linked data** (the indicator and category follow from the diagram, so the selection reaches them too; decided in
the review of #1156, 2026-11-14):

| Aspect | Rule |
|---|---|
| Population | Effective links (`auto_accepted`, `confirmed`) of the hospital and period. Automatic links with `plausibility_decisive` are excluded. Confirmed links stay in, whatever their flag: a person decided them (ADR 033, "manual decisions are unaffected"). |
| Separate view | Instead of leaving them out, the excluded links may be shown as a group of their own beside the rest, never added to it. |
| Count | The figure states how many links it excluded (or shows in the separate group) and their share of the effective links. |
| Numerator and denominator | Both come from the remaining links; agreement shares never use the excluded links as denominator. |
| Missing or unknown values | Pairs without PZC or without diagram get bonus 0 and are never decisive, so they are not excluded; they count as "not documented" on their side as usual. |
| Period | Unchanged: the analysis' own period rule; the flag belongs to the pair, not to a period. |
| Comparison groups | Only within one hospital, as every encounter figure in the pilot; the bonus-decided group is a comparison group only in the separate view. |

The learning job (#1155) leaves the same links out of its training data, so the table does not learn from links it
decided (ADR 033). Whether the bonus causes wrong links is judged in the
[match validation](match-review.md#match-validation) ("by plausibility snapshot").

## Dimensions in the Analysis Explorer

Implemented in #2845 (ADR 059). `EdVisitFactSources` describes the view `ed_visit_facts` with one row per ED visit. The
application joins it to the allocations through the encounter's assignment and offers the dimensions as rows, columns
and filters, only for a scope of the user's own hospitals and with `ENCOUNTER_VIEW_AGGREGATES` for this plugin at each of
them ([encounter fact sources](../../../docs/02-architecture/extension-points.md#encounter-fact-sources)).

| Dimension | Values | Missing |
|---|---|---|
| MTS category | `mts_category` of the initial triage | not documented, or the link was decided by the plausibility bonus |
| MTS presentation (diagram) | the 40 diagrams of the shipped catalog; an alias or merged code counts for its target | not documented, a diagram that is not in the list, or the link was decided by the bonus |
| Case status | `case_status` | not documented |
| Disposition | `disposition_code` | not documented |
| Care level | `disposition_care_level`; `unknown` (ward not mappable) is a value of its own | not documented, or neither admitted nor transferred |
| Admission to physician contact | minutes from `ed_admission_at` to `first_physician_at`: up to 10, 11–30, 31–60, 61–120, 121–240, over 240 | a timestamp is missing, a negative duration, or more than 1440 minutes |
| Physician contact within the MTS target time | yes: at most the target minutes from `first_assessment_contact_at` to `first_physician_at` (red 0, orange 10, yellow 30, green 90, blue 120); a contact before the assessment is also yes | category or timestamp missing, more than 1440 minutes between them in either direction, or the link was decided by the bonus |

- **Population:** the allocations of scope and period, not the visits. The numbers differ from the
  [hospital overview](#hospital-overview), which counts every stored visit, linked or not. The period is the one of the
  allocation. Allocations without a value are left out of numerator and denominator; the line "Data basis" above the
  chart gives their share.
- **Links decided by the bonus:** the three MTS dimensions are missing for automatic links with
  `plausibility_decisive` in every analysis, not only in a comparison with PZC, indication or urgency. Confirmed links
  keep their values. This differs from the rule [above](#pzc--mts-comparisons-linkage-bias) in one point: the analysis
  does not state how many links it left out for this reason, they are part of the missing values.
- **Diagram list:** the buckets are fixed in the code (`EdVisitFactSources::MTS_DIAGRAMS`). A diagram added in the back
  office is missing in the Explorer until a release of the plugin lists it, and a name changed there has no effect here.
- **Linkage:** the application adds the dimension "linked / not linked" on its own. It counts every allocation.

## Cards on the statistics overview

Implemented in #2844 (ADR 059). `EdVisitWidgets` describes the cards. The application shows them below "Patients and
care" when the scope holds only hospitals of the user and the user has `ENCOUNTER_VIEW_AGGREGATES` for this plugin at each
of them ([statistics widgets](../../../docs/02-architecture/extension-points.md#statistics-widgets)). Every count is exact.

| Card | Values | Display |
|---|---|---|
| Mean time to physician contact | arithmetic mean of the minutes from `ed_admission_at` to `first_physician_at` | KPI card |
| MTS categories | `mts_category` of the initial triage | segmented bar |
| Arrival mode | `arrival_mode`; `other` is a documented value | segmented bar |
| Top 10 indicators (MTS) | `mts_indicator` of the initial triage; an alias or merged code counts for its target | ranking |
| First physician contact to discharge | minutes from `first_physician_at` to `ed_discharge_at` by MTS category | box plot with P10, Q1, median, Q3 and P90 |

- **Population:** every stored visit of the hospitals in scope, linked to an allocation or not. The other figures of the
  overview count allocations, so the numbers differ. The three distributions have the same number of visits.
- **Period:** the time anchor of the visit (`encounter.anchor_at`), lower bound included, upper bound excluded.
- **Numerator and denominator:** a share is the visits with the value divided by all visits. "Not documented" is a row of
  its own and part of the denominator.
- **Durations:** a duration counts when both timestamps exist and it lies between 0 and 1440 minutes, as on the
  [hospital overview](#hospital-overview). The other visits are left out of the mean and the box plot. Every visit has
  the same weight, so a hospital with many visits counts more.
- **Mean and median:** the KPI card shows the mean, like the mean transport time of the overview. The hospital overview
  shows the same mean on its KPI card, and the median with IQR and number of visits in the tab "Process times".
- **Box plot:** a category with one valid duration has no box, because one value has no spread. The lines end at
  P10 and P90; the tooltip names the category and the values, also with the arrow keys. The interval exists
  only on this card, not on the hospital overview. Screen readers get the values as a table.
- **Links decided by the bonus:** they do not matter here, because the cards do not compare MTS with the allocation.
  Such visits keep their values, unlike in the [Explorer](#dimensions-in-the-analysis-explorer).
- **Hospitals without ED data:** the MTS categories and the arrival mode name the visits and how many hospitals of the
  scope they come from. The other cards do not. Without any visit in the period the card is left out.
- **Indicator names:** they come from the MTS catalog, as in the glossary: in English the English name when the catalog has
  one, else the German name. An indicator added in the back office therefore appears with its name at once. An import adds
  an unknown code as a provisional entry, whose name is the code until somebody edits it. The card shows only
  the ranked indicators, like the top lists: visits with another or no indicator have no row, but stay in the denominator.

## Hospital overview

Implemented in #1055. Statistics page `/statistics/encounter-analytics` ("Encounter data (beta)" in the
statistics sub-navigation, title "Analysis" / "Auswertung"; `EncounterAnalyticsController` of the ED visit plugin since #1300, through the extension point "Statistics pages"),
also linked from My Hospitals ("Encounter data" on each card whose hospital is in `AggregateHospitalScope`). It
uses the statistics building blocks: the scope and period picker (`Statistics:AnalysisContext`) in
`AnalysisContextScopeMode::AssignedHospital`, the statistics filter (`StatisticsFilterValueResolver`) and
period window (`StatisticsPeriodResolver`), and the statistics page layout. The picker offers exactly the
hospitals of `AggregateHospitalScope` (`EncounterAttribute::VIEW_AGGREGATES`: beta role + any encounter
grant + hospital permission `STATISTICS`; administrators every hospital with stored visits) and no "my
hospitals" aggregate; any other scope in the URL (public, state, cohort, another hospital) is redirected
to `scope=hospital&hospital=<id>` of an allowed hospital. Users without such a hospital see a notice;
without the beta role the page is forbidden. Content tabs (`?tab=`): overview (four KPI cards: visits, admitted, mean time to physician contact, mean length of stay in the ED; visits over time by arrival route;
section arrival and initial assessment: arrival route, MTS categories, top 10 presentations; section after the emergency department:
disposition, care level; last the data coverage of the period and of all stored data), process times (box plots and table), IVENA link (route × link) and distributions (full
tables). The page carries no explanatory texts; the definitions are documented here. Every figure belongs to exactly one hospital; the page never adds up
hospitals and compares with none. Reads: `EncounterOverviewQuery` (`Infrastructure/Query/`, ADR 009)
behind `EncounterOverviewReaderInterface`; shares and ordering: `EncounterOverviewFactory`.
Statistics depends on these Encounter application contracts (documented partnership,
[bounded-contexts.md](../../../docs/02-architecture/bounded-contexts.md)); Encounter does not depend on Statistics.

**Common rules for every figure:**

| Aspect | Rule |
|---|---|
| Population | All stored visits of the hospital (self-presenters, EMS arrivals with and without allocation, unknown route), all key generations, all imports. |
| Period | The statistics period of the picker (`period`, `year`, `quarter`, `month`): last 12 months (default, from the first day of the month eleven months before today, open end), all time, a calendar year, quarter or month ([statistics-filter-and-scope.md](../../../docs/04-features/statistics/statistics-filter-and-scope.md#periods)). Its window `[from, toExclusive)` becomes whole days (`EncounterPeriod::fromBounds()`). A visit belongs to the period by its time anchor `anchor_at` (first assessment contact, else ED admission; local wall clock as exchanged), the same day the import coverage uses: `anchor_at >= from 00:00 AND anchor_at < toExclusive`. |
| Filters | None besides hospital and period. |
| Small counts | Every count is shown exactly, with its share and in the charts; 0 is shown as a dash. The page describes only hospitals the viewer has access to (`VIEW_AGGREGATES`), so no small-cell rule applies ([own figures](../../../docs/04-features/statistics/statistics-filter-and-scope.md#own-figures-and-other-hospitals-2876), #2876). |
| Comparison groups | None. |

**Figures:**

| Figure | Numerator | Denominator (shares) | Missing or unknown values |
|---|---|---|---|
| Coverage | Visits, distinct owning imports, distinct anchor days, first and last anchor in the period; below, the same for all data | – (not suppressed: they describe the uploaded data, not patients) | – |
| Coverage per month | All stored visits per calendar month of the time anchor, from the first visit to the current month (`EncounterCoverageCalendar`), independent of the period | – | A month without visits between the first and the last visit is a possible gap, listed in the gap table. The imports store no export period, so a shorter outage is not visible, and a month with a single visit counts as covered. Months after the last visit: no data yet. |
| Arrival route × IVENA link | Visits per route (`ems`, `self`, `unknown` from `arrival_route`) and link: linked automatically (`auto_accepted`), linked after confirmation (`confirmed`), linked in total (both), not linked | Visits of the row (route), last row all visits | Route `unknown` = `arrival_mode` `other` or empty. Not linked = no effective link: no pair, only an open proposal, or a rejected pair. Automatic links count as linked; their origin is a column of its own. Column "of which decided by the plausibility bonus" (#1156): visits whose automatic link has `plausibility_decisive`, as a share of the row's automatic links (confirmed links never count); It only shows the share; the other columns are unchanged. |
| MTS categories | Visits per initial `mts_category`, in MTS order red … blue | All visits of the period | "Not documented" row for visits without category. Retriage not counted. |
| Top presentations (MTS diagrams) | The 10 most frequent initial `mts_diagram` codes (ties by code), then "other diagrams" (sum of the rest) | All visits of the period | "Not documented" row. Names from the MTS catalog (`MtsNames`); unknown codes shown as code. |
| Process times | Median, Q1 and Q3 of the valid durations (PostgreSQL `percentile_cont`, linear interpolation), counted visits | – | Per interval: "time missing" (one of the two timestamps empty), "negative" (end before start), "over 24 h" (more than `ProcessInterval::MAX_PLAUSIBLE_MINUTES` = 1440). They are excluded from median and IQR and shown as counts. No valid duration: "no valid durations"; one valid duration: its value as median, no IQR; from two on: median and IQR. The number of valid durations (n) is always shown. |
| KPIs (overview tab, four cards) | visits; admitted to this hospital (disposition `admitted`) of all visits; mean arrival → first physician and mean arrival → ED discharge, in whole minutes, from the valid durations of the process time rule | as stated | a count of 0 shows a dash instead of a share; without a valid duration the process time cards say so |
| Visits over time | visits per bucket and arrival route with the statistics time axis (`TimeSeriesGrainResolver`, `TimeSeriesAxisFiller`, [statistics-filter-and-scope.md](../../../docs/04-features/statistics/statistics-filter-and-scope.md#periods)): days for a month period, months otherwise; empty buckets as 0; the current month is not drawn until complete; open periods start at the first month with visits | – | – |
| Process time box plots | per interval and initial MTS category: P10, Q1, median, Q3, P90 of the valid durations (whiskers P10/P90, never minimum or maximum, which describe single visits) | – | every category with at least one valid duration is drawn; one duration is a flat box |
| Disposition | Visits per `disposition_code` in code order | All visits of the period | "Not documented" row. |
| Care level | Visits per `disposition_care_level` among visits with disposition `admitted` or `transferred_external` | These admissions and transfers | "Not documented" row for such visits without care level; `unknown` (ward not mappable) is a level of its own. |

**Process time intervals** (`ProcessInterval`), recomputed from the stored timestamps, never taken from the
export. All start at the ED admission (`ed_admission_at`, "Aufnahme ZNA", the documented arrival in the
emergency department); durations are whole minutes of the local wall clock (a visit spanning the switch
to or from daylight saving time is off by one hour). Valid: 0 to 1440 minutes, both inclusive.

| Interval | Start → end |
|---|---|
| Arrival → first assessment | `ed_admission_at` → `first_assessment_contact_at` |
| Arrival → first physician | `ed_admission_at` → `first_physician_at` |
| Arrival → ED discharge | `ed_admission_at` → `ed_discharge_at` (length of stay in the ED) |

Visits without ED admission (only a first assessment contact) are "time missing" in all three.

Example (tested in `EncounterOverviewQueryTest`, data in `OverviewDataFixtures`): durations from admission
to first assessment of 5, 10, 15, 20, 25 and 30 minutes give Q1 = 10 + 0.25 × 5 = 11.25, median
(15 + 20) / 2 = 17.5 and Q3 = 20 + 0.75 × 5 = 23.75; a discharge after 1560 minutes is "over 24 h",
one after exactly 1440 minutes counts. A visit at 00:00 on the first day and one at 23:59 on the last
day are in the period, visits at 23:59 the day before and 00:00 the day after are not.

Charts (`encounter-overview-chart` Stimulus controller, ApexCharts): visits over time and route × link as
stacked bars, process times as horizontal box plots; the segmented bars and distribution cards reuse
the markup of the statistics overview. Tables on the IVENA link, process times and distributions tabs
carry the exact figures.

## Case card "Hospital course"

Implemented in #1055. Card on the allocation case file (`/explore/allocation/{publicId}`), contributed
through the [allocation case file extension point](../../../docs/02-architecture/extension-points.md#allocation-case-file-sections)
(`HospitalCourseCaseSectionProvider`); Allocation does not depend on Encounter. Shown only with
`EncounterAttribute::VIEW_CASES` on the allocation's hospital (grant `VIEW_CASES` or `REVIEW` with the
beta role, or `ROLE_ADMIN`); everyone else sees the case file without it.

- Finds the allocation's encounter through its effective assignment (`encounter.allocation_id`, #1300)
  and shows the ED part when the encounter has an ED visit with an effective link (`HospitalCourseQuery`).
  Records of other schemas at the encounter are shown also without ED visit. Without encounter the card
  says that no visit is linked; proposals belong to the match review (#1054).
The card is an excerpt that gives an impression of the ED stay (#1401); all values are on the
[visit detail page](#visit-detail-page).

- **Link:** origin "linked automatically" (nobody checked it) or "linked after confirmation", the
  agreement badge (see below), the time difference between matching anchor and expected IVENA arrival, and
  **Open visit** as the main action.
- **Triage and disposition**, side by side: initial MTS category with diagram and indicator; disposition with
  admitting department and care level.
- **Process times:** the three intervals of the overview for this visit; a value outside 0–1440 minutes
  is marked as excluded from the statistics.
- **Times:** expected IVENA arrival, ED admission, first assessment, first physician, treatment end and
  ED discharge in time order. The expected IVENA arrival comes from the allocation, not from the ED, and is
  set apart as "from IVENA" (#1277). Vitals appear here only with `vitals_reference = admission_measurement`
  and a measurement time.
- **Vitals:** only documented values, at most three per row. With `documented_initial` labelled "documented
  first value"; the note that the time of measurement is not assured is the label's tooltip.
- **Records of other schemas** (ADR 037, #1274): below the blocks, the sections that encounter schemas
  contribute for the linked encounter (`RecordSectionProviderInterface`, tag `encounter.record_section`,
  [extension point](../../../docs/02-architecture/extension-points.md#encounter-record-sections)). The card has
  checked `VIEW_CASES` before; each schema adds one query at most.

The blocks shared with the visit detail page (triage, vitals, disposition, agreement badge) are Twig macros in
`@EdVisit/visit/_course_macros.html.twig`.

**Agreement badge** (`AgreementBadgeExtension`): the colour follows `ed_visit.matching` and
`ed_visit.validation.score_bands`. By default red below the proposal threshold (0.50), orange up to the next
band bound (0.70), yellow up to the auto-accept threshold (0.90), green from there. It is display only: the score is
a ranking, not a probability (ADR 030), and a confirmed link can have a low score.

## Visit detail page

Implemented in #1178. `/explore/ed-visits/visit/{visitUid}` (`ShowVisitController`) shows one ED visit
whether or not it is linked with an allocation, so visits without IVENA allocation (self-referrals,
transfers) can be opened too. Access: `VIEW_CASES` on the visit's hospital (403 otherwise; unknown visit 404).
Reached from the [visit list](#visit-list), the case card ("Open visit") and the visit column of the review
list of unlinked visits; the breadcrumb and "Back to list" open the visit list of the visit's month.

- Built from the visit alone (`HospitalCourseFactory::forEncounter()`); the case card uses the same
  factory with its link. All clinical times and process times come from the visit; process times start at
  the ED admission and stay empty without it. The page title uses the ED admission, else the first
  assessment, and says so.
- With an effective link, the allocation's arrival time appears only as the **expected IVENA arrival**:
  set apart in the timeline (never part of a process time). The card "IVENA allocation" shows the link origin,
  agreement, indication and urgency; users who may open the allocation (`AllocationVoter::VIEW`) also see
  department and speciality, transport, requested resources, the features that apply, a documented infection
  and the link to its case file.
- Link state of the visit: **linked** (effective link), **proposal pending** (no effective link, at least
  one `proposed` pair; only with `REVIEW`, listing each proposal with a link to its review page) or
  **not linked** (everything else, including visits with only rejected pairs and, without `REVIEW`, visits
  with open proposals). Nothing is decided on this page.
- Sections (#1401): overview (ED admission, age, gender, arrival route and mode, referral, case status, work
  accident, isolation), triage, process times with the timeline, vitals, disposition, further clinical data
  of other schemas ([record sections](../../../docs/02-architecture/extension-points.md)) and the IVENA allocation.
  Badges in the page header jump to the sections; each card names its source (ED data or IVENA).
- A section without any value is hidden and its header badge is greyed out; the overview and the allocation
  always stay. Single missing values inside a shown section render as a dash. Without ED admission no
  interval can be computed, and the process times section says so above the documented times.

## Explore allocation list

Filter "Linked encounter" (DE "Verknüpfter Behandlungsfall") in the drawer section "Encounter data" (DE "Behandlungsdaten") and column "Encounter" (#1203), see [explore-allocation-list.md](../../../docs/04-features/allocation/explore-allocation-list.md#filters-and-columns-of-other-contexts). The column shows a badge linking to the visit page. The ED visit adds the picker columns "Triage category" (DE "Triage-Kategorie"), "MTS diagram" and "MTS indicator", loaded after the page ([encounter list columns](../../../docs/02-architecture/extension-points.md#encounter-list-columns)). All only for hospitals with `VIEW_CASES`, checked per row and per encounter.

## Visit list

Implemented in #1178. All ED visits of one hospital in a period, with or without IVENA allocation, in Explore
under "Cases" ("ED visits", beta badge; `EncounterNavigationProvider` shows it to the beta role, the pages check
the grants). The Explore start page shows a tile in its "Cases" group for the beta role as well, contributed through
the [Explore overview extension point](../../../docs/02-architecture/extension-points.md#explore-overview-tiles)
(`EncounterExploreEntryProvider`, #1274); the tiles of further encounter schemas follow it, forwarded by the core
(`SchemaExploreEntryForwarder`, so they stay without the plugin).

- `/explore/ed-visits` (`ListVisitHospitalsController`) lists the hospitals whose visits the user may see
  (`VisitListHospitals`: grant action `VIEW_CASES`, also set by `REVIEW`; every hospital with visits for
  `ROLE_ADMIN`); with exactly one it redirects to its list. There is no list across hospitals (ADR 028).
- `/explore/ed-visits/{publicId}` (`ListVisitsController`) needs `VIEW_CASES` on the hospital (403 otherwise).
  The header switches between the user's hospitals.
- **Period:** like the match review (`from`/`to`, default the month of the latest visit), by the matching
  anchor (ED admission, else first assessment).
- **Rows:** exactly one per visit (`VisitListQuery`): the effective link is joined (at most one per visit), open
  proposals are only tested with `EXISTS`. The hospital is part of the query.
- **Columns** (DataTable with column choice, order and page size stored per user under `explore.ed_visits`):
  ED admission (the link to the detail page; marked when the first assessment stands in), age and gender, arrival
  route with mode, MTS category and diagram, disposition, IVENA link; optional referral, case status and
  admitting department. No action column. Sorting by time or age, newest first.
- **IVENA link** (`VisitLinkState`): *linked* (with a link to the allocation's case file), *proposal pending*
  (only with `REVIEW`) or *not linked*, as on the [visit detail page](#visit-detail-page).
- **Filters:** arrival route, IVENA link (*proposal pending* only with `REVIEW`; otherwise ignored), MTS
  category, MTS diagram (codes occurring in the hospital's visits) and disposition.
- **Import** (`importId`, #1413): the visits of one import of the hospital, whatever their date; the period does
  not apply while the filter is set. Reached from the import detail page; an import of another hospital is not
  found (404).
- Also reached from My Hospitals ("ED visits" on the cards of the hospitals with `VIEW_CASES`).
- No export, no editing, no decisions.
