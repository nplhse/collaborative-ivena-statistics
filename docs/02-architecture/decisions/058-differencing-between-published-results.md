# ADR 058: Differencing between published results

**Status:** accepted (#2520; privacy audit done on 2026-12-20, implementation in #2815 as described, terms of use and
research extract checklist in #2816)

## Context

### Protection goal

The platform shall prevent, or make harder, the unauthorised determination of case numbers and other statistical
figures of single foreign hospitals by combining published results, as far as this is technically and organisationally
proportionate. A mathematical guarantee that no figure can ever be reconstructed is not the goal.

The comparison rule (#1857), the small-cell rule (#1858, #2517) and the remainder check of this ADR are layers of one
protection concept, together with the organisational measures below. A result passes the comparison rule when at least
3 hospitals contribute cases, at least 2 of them foreign, and no foreign hospital holds more than 85 % of the foreign
cases ([statistics-filter-and-scope.md](../../04-features/statistics/statistics-filter-and-scope.md#comparison-rule-after-all-filters-1857)).

### Threat model

Three ways can disclose the figures of a single foreign hospital:

1. **Direct publication.** A result or cell shows a figure to which too few foreign hospitals contribute. The
   comparison rule and the small-cell rule address this way.
2. **Indirect reconstruction from aggregates.** Two or more results that each pass are combined algebraically, for
   example by subtraction. The difference is the figure of a population that the platform would not show directly.
3. **Information from the release decision.** Whether a result is shown or withheld is itself an answer about the
   population. Repeated requests with slightly changed filters or periods can narrow down thresholds or the composition
   of a population.

### Scope semantics in the code

Scopes are exclusive: all assignments, own hospitals, a single hospital, a state, a dispatch area or a cohort. The
semantics differ between the general statistics and Case Flow:

- **All assignments:** every projection row of the period.
- **State:** the hospitals whose smallest origin state in the projection is the state, with all their cases
  ([state scope note](../../04-features/statistics/statistics-filter-and-scope.md#state-scope-note)). Case Flow uses the
  origin state of the case instead.
- **Dispatch area:** the cases that originate in the dispatch area. Case Flow shows two populations instead: the
  related assignments (origin in the dispatch area or hospital located in it) and the catchment (cases of the hospitals
  located in the dispatch area), each with its own comparison check.
- **Cohort:** one of at most 9 structural cohorts, the combination of location and emergency care tier with 3 values
  each. Users cannot define cohorts or change the assignment of a hospital; they can only apply the available filters
  and periods. The cohorts are disjoint.

From these semantics, the structural subset relations are: every state, dispatch area and cohort lies inside "all
assignments". A dispatch area does **not** structurally lie inside its state: a case from the dispatch area that went
to a hospital attributed to another state belongs to the dispatch area but not to the state scope. With today's data the
difference is small, but it is not guaranteed.

Scopes also overlap without being nested (state and cohort, dispatch area and cohort). The dispatch areas form a
complete partition of the cases: every projection row has a dispatch area (`dispatch_area_id` is not nullable). The
cohorts are disjoint but not complete: location and tier of a hospital are nullable, and a hospital without both
belongs to no cohort (on a local copy of the production data, one hospital with a few hundred cases). Sums and
differences of several allowed results can describe populations that no single check covers, for example all
assignments minus all offered cohorts, which contains the hidden cohorts and the hospitals without a cohort.

### Release decisions and projection states

The comparison rule is not monotone: a wider period or scope can fail where a narrower one passes, for example when one
foreign hospital dominates the wider population. The widen link (`ComparisonWidenUrlBuilder`) does not rely on monotony:
it runs the page's own check for every candidate and links the first one that passes.

Separate cached reads within one request can rest on different projection states, because the cache key follows the
projection's write counters with a delay of a few seconds. Imports are batched and rare, and a rebuild of the
projection takes time, so a request that meets such a change is unlikely. A single SQL statement avoids the problem for
the reads of one check without further mechanisms.

### Options considered

1. **Organisational measures only.** The terms of use forbid identifying hospitals by combining results, and the board
   checks research extracts for their potential for reconstruction.
2. **Remainder check for structurally enclosing scopes when a result is shown** (chosen, together with option 1).
3. **Remainder check when the scope lists are built.** A scope is hidden from the lists when its remainder fails over
   the last 12 months. Rejected: the check would not match the period and filters that a viewer then chooses, so it
   would report a safety that does not hold for other periods.
4. **Remainder checks for nested periods and case filters.** Rejected for now, see the residual risks.
5. **Noise or rounding.** Rejected: every published figure would change and lose its comparability.

## Decision

### Principle

The remainder check reduces the risk of differencing between a scope and all assignments, which anyone can reproduce
with two allowed requests. It ensures that the remainder itself passes the comparison rule; it does not prevent a
reconstruction through further combinations of allowed results. It reuses the existing gate, reader and cache. Further technical measures are added only for
weaknesses that the privacy audit shows or that are plausible in practice, not for every conceivable edge case.
Simplicity and testability of the checks are part of the protection.

### Requirements for the implementation (#2815)

1. `ComparisonPrivacyGate` checks, in addition to the result itself, the remainder against all assignments for a
   state, a dispatch area or a cohort. Dispatch area and state are not checked against each other, because the
   dispatch area is not a structural subset of the state scope.
2. One SQL statement returns, per hospital, the cases in the scope and in all assignments, with the same period, drawer
   filter, population filter, required column and counting as the result (for example with
   `COUNT(*) FILTER (WHERE …)`). It is cached as one entry of `ProjectionResultCache`. The statement only provides the
   counts; the comparison rule and the remainder are still applied in the existing PHP code. No further snapshot,
   transaction or version mechanism is added, and the published figures, which other queries read, are not
   synchronised with the check.
3. A hospital with fewer cases in all assignments than in the scope is an invalid remainder: the result is withheld
   and a warning is logged. It is not hidden by `max(0, …)`. An empty remainder passes. Read errors propagate as
   today.
4. A result withheld by the remainder check looks the same as one withheld by the comparison rule; no response names
   the check that failed. The operational metric may count the reason.
5. The own hospitals are, as today, all hospitals of the viewer with the Statistics permission, independent of the
   selection on the page, and both checks use them. An integration test covers a viewer with several own hospitals, of
   which only one is selected.
6. The widen link stays as it is: it runs the full check, including the remainder check, for every candidate.
7. Administrators stay exempt.

Case Flow has its own populations and its own check (`CaseFlowComparisonCheck`) and is not changed until it has been
assessed; the privacy audit did not examine it in a targeted way.

The Analysis Explorer has its own gate (`ExplorerComparisonGate`). It applies the same remainder check for the
allocations data source, with the same rule in PHP and both counts in one statement (#2836). The hospitals data source
counts hospitals by master data and is not checked against the remainder; the small cells are not checked either.

### Organisational measures (#2816)

- The terms of use explicitly forbid the deliberate reconstruction of figures of foreign hospitals, also by combining
  or subtracting results. A violation can lead to exclusion from the platform.
- When the board reviews a research extract, it considers its potential for reconstruction in combination with the
  applicant's earlier extracts and with the statistics regularly available on the platform.
- A complete log of all statistics requests or a full query history is not required for this.
- Organisational measures complement the technical rules; they do not replace them. They forbid misuse and lower the
  risk, but they cannot reliably prevent a technical reconstruction.

### Privacy audit

Before #2815, a separate privacy audit examined on 2026-12-20 how far figures of foreign hospitals can be reconstructed
with the actual scope structure, filters and periods, using a local copy of the database. Its answers are in
[Results of the privacy audit](#results-of-the-privacy-audit). They do not change the decision. Findings outside the
scope of this ADR are tracked separately. The results do not by themselves require further technical measures.
Further measures are considered only when new findings show a considerably higher practical relevance or a
considerably easier exploitation; scientific usability, maintainability and proportionality are weighed as well.

## Residual risks

These risks are accepted for now and documented on purpose:

- **Periods and case filters.** A difference between two periods or two case filters keeps the hospitals of the whole
  result as members, but what counts is their contribution to the difference. Such a difference can be a population to
  which only one hospital contributes cases. The privacy audit measured this for a viewer without own hospitals, with
  12 drawer and explorer filters, each on its own, over all years. Differences "without filter minus with filter"
  (mainly yes/no characteristics; in the explorer "no" is a regular choice) and "quarter or year minus its months"
  made about 2,800 withheld results exactly computable to which only one hospital contributes. Differences between
  scopes did so not once. The computed values are narrow slices (characteristic × dispatch area × month). The total of
  a hospital could never be determined this way, and without further knowledge a value cannot be attributed to a
  hospital, because the withheld notice names no reason. A remainder check also for filters and nested periods reduced
  these hits by 90 to 97 %, but withheld 7 to 20 % more results depending on the filter, and it does not cover
  combinations of several filters. The risk is accepted for these reasons, not because reconstruction were impossible.
  The drawer choice "only cases without the characteristic" (#2822) belongs to the same class and does not change this.
  The risk is assessed again when more hospitals take part or results become finer.
- **Sums of several results.** The remainder check covers one result against each enclosing scope. Sums over several
  allowed results, for example all offered cohorts or dispatch areas subtracted from all assignments, are not checked.
- **Information from the release decision.** Shown or withheld stays an observable answer. A uniform response keeps
  the reason for withholding hidden, but it does not limit the information to one bit. The widen link names the first
  candidate of the ladder that passes, and so also discloses that every earlier candidate is withheld. Repeated
  requests add further answers. The widen link stays as it is until it has been assessed.
- **Empty remainder.** A remainder of zero discloses that the enclosing scope has no cases outside the scope for the
  chosen period and filters. This limited disclosure is accepted within the protection goal.
- **Projection state between check and display.** The check reads its counts in one statement, but the published
  figures come from other queries and may rest on a slightly newer or older projection state. Because imports are
  batched and rare, this is accepted.
- **Different data states.** Results published at different times rest on different projection or import states. A
  comparison of a result before and after a late import of one hospital can isolate the imported data. Three steps
  are distinct: computing the change between two data states, recognising that the change comes from the import of a
  single hospital, and identifying that hospital. The privacy audit confirmed that the first two steps are feasible
  and that the third was practically certain before #2823. Neither the comparison rule nor the remainder check covers
  this. Since #2823, viewers without the view permission no longer see a first or last date on the hospital page, only
  the yearly heatmap (data present or not, without numbers). This makes the third step harder but does not prevent
  it: attributing an import needs further hints, such as a new year in the heatmap or breakdowns by hospital
  characteristics. A rough estimate over the 23 hospitals with data since 2025 assumed that an attacker knows the
  cohort of the importing hospital, or its cohort and size class, and guesses among the hospitals that match: the
  guess is correct in about 30 % or 43 % of cases. The share depends on the auxiliary information an attacker has and
  is not a reliable measure. Earlier data states cannot be retrieved, so nothing is possible retroactively. The
  remaining risk is consciously accepted. Deliberate reconstruction is prohibited by the terms of use and may result in
  exclusion from the platform.

## Results of the privacy audit

State of 2026-12-20, on a local copy of the production data:

- **Gain of the remainder check:** none on today's data. In no run (all period levels, with and without filters, viewers
  with 0, 1 or 3 own hospitals) did it withhold an additional result. All hospitals with data lie in one state, and
  scopes that fail are already not offered. The check remains a preventive safeguard for future data structures. It
  causes no additional suppressions on today's data, and its expected implementation and runtime costs are
  considered acceptable. If the implementation turns out to need considerable additional architectural complexity,
  the effort is weighed again against this preventive gain.
- **Dispatch area against state:** not checked, as decided. The audit confirmed that the subset relation holds only by
  the data: 1 of 22 dispatch areas does not lie completely inside its state.
- **Sums over cohorts or dispatch areas, overlaps of state and cohort, hospitals without a cohort:** a system of
  equations over all released scope totals and cohort cells per period isolated no hospital without filters. Only 8
  cells that were withheld as complements could be computed, and these cells pass the rule themselves.
- **Different data states:** feasible and larger than first assumed. For uploads since 2025 and a viewer without own
  hospitals, only one hospital imported on about 30 of 47 import days. The total for a month was released before and
  after almost always (9 % of the months were withheld), and imports almost always add new months, so the difference
  was mostly the complete monthly case count of that hospital. The attribution to a hospital is reduced by #2823; the
  rest stays a residual risk.
- **Widen link and Case Flow:** not examined in a targeted way; both stay open.

## Temporal data coverage in the data quality rating (#3004)

Approved by the maintainer on 2026-12-25. The rating gets a level for the share of days of the period for which data was
delivered. The level says that data is missing. It contains no case numbers, shares or clinical content, so it does not
touch the protection goal directly.

- **Single foreign hospital:** in a small selection, the level can show that at least one hospital has a gap, for a month
  also when. It does not name the hospital. Often several hospitals have not delivered yet.
- **Change after an import:** a level that rises shows that a gap was filled. This adds little to the residual risk
  "Different data states", because the case numbers change as well.
- **Small selections:** viewers see the level, and its effect on the overall level, only if the selection passes the
  comparison rule and the remainder check. Otherwise a note says that temporal coverage is not included. The note is the
  same with and without gaps.

The percentage and the days are visible only to administrators and to viewers whose scope contains only their own
hospitals. These rules also hold when the drawer is called directly. The remaining risk is accepted.

## Consequences

- No published number changes. Some results that are shown today may be withheld; on today's data none are.
- The read for a checked result in a state, dispatch area or cohort covers all assignments of the period instead of
  the scope only. On a local copy of the production data, a read over all assignments took about 20 to 35 ms (warm)
  for the usual periods and up to about 160 ms for all time with filters. The result is cached until the projection
  changes.
- The rules do not give complete protection. The residual risks above stay. The organisational measures forbid
  deliberate reconstruction and lower the risk, but they do not prevent it technically.
- A change of the state scope definition must keep the subset relations this ADR relies on, or revise the ADR.
