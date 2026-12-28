# Analysis Explorer V2

Interactive statistics explorer for ad-hoc allocation analyses. It replaces the former **Analytics** library under `/statistics/analytics/*` and uses its own persistence (`saved_explorer_view`) while reusing the **Generic Analysis** SQL/metric core.

## Where it appears

| Page | Route |
|---|---|
| Analysis library (sidebar entry) | `/statistics/analysis/library` |
| Analysis assistant | `/statistics/analysis/assistant` |
| Analysis Explorer (default) | `/statistics/analysis/explorer` |
| Analysis Explorer (saved view) | `/statistics/analysis/explorer/{view}` |

Legacy `/statistics/analytics/*` URLs redirect to the library or mapped explorer views.

Navigation label: `link.stats.analysis_explorer` in `translations/shared+intl-icu.{en,de}.xlf`.

## Purpose

- Explore allocation counts by scope, period, dimension, and chart type.
- Open predefined system demo views from the analysis library.
- Config is versioned JSON stored in `saved_explorer_view.config_json` for system views.
- In-memory editing is supported; changes are not persisted yet.
- Read-only: does not change projection data or legacy analysis pages.

## Saved views (phase 5A–5C)

System demo views are stored in `saved_explorer_view` (`SavedExplorerView` entity). Seed or refresh them with:

```bash
bin/console app:statistics:explorer-views:sync          # preview: counts views to create, update or skip
bin/console app:statistics:explorer-views:sync --apply
```

The seeder assigns `createdBy` of new system views to the active administrator with the lowest ID. Existing system views
keep their creator. Without an active administrator the command stops with an error.

### Access model

| View type | `isSystem` | `createdBy` | Read | Save | Save As |
|---|---|---|---|---|---|
| System view | `true` | admin | everyone | no | yes (participants) |
| User view | `false` | creator | creator, or `public` and `ROLE_PARTICIPANT` | yes (creator) | yes (participants); visibility is chosen in the dialog and defaults to private |

User views are referenced by **numeric id** in URLs (`/statistics/analysis/explorer/{id}`). System views keep legacy slugs for seeding and backward-compatible URLs.

### Favorites

Favorites are stored in `saved_explorer_view_favorite` as a per-user relation to `saved_explorer_view` (no duplicated config).

### Library sections

The analysis library **Overview** lists every analysis the viewer may open: system views, their own saved views, and — for participants — public views from other users. The active tab uses a surface background and a primary underline. A narrow filter column, laid out like the activity timeline, narrows the active tab by data source, origin, dimension, chart, grain, and username. Data source, origin, dimension, chart, and grain are dropdowns. Active filters are summarized above the results. Category filters follow the subject (allocations or hospitals), including user views via their data source. Cards are listed in a single column, 10 per page, with the same previous, numbered, and next links as the blog. The same row shows the visible range on the left, for example 11–20 of 27, and centers the page links. Library cards use the shared Card component. The title is a primary-colored link that opens the explorer and sits with the favorite control in the card header; provenance, description, and badges sit in the body. Data source sits with the dimension, grain, and chart badges; the hospitals source is labeled Krankenhäuser. Clicking any of those badges applies that filter and keeps the other active filters. **Favorites** and **My views** stay personal. Switching among Overview, Favorites, and My views clears the library filters and keeps the statistics scope and period. Save as lets the creator choose private or public, defaulting to private. Visibility of an existing view changes only in the edit dialog. The creator can delete the view, including a public one, from the edit dialog after a confirmation. The viewer's own private views appear in the overview beside public views from other participants. A private view shows a lock beside the title in the library and on the explorer page; hovering the lock explains that only its owner can see it. Public views have no visibility badge; the author line identifies who created them. Cards and the explorer page show provenance on one line (`admin · 33 minutes ago` or `From the system · 2 months ago`). The saved description sits under the explorer title and on the card.

### Saved views on public pages (#1801)

`PublicAnalysisProvider` gives a saved view as a guest may see it, for pages without sign-in
([ADR 060](../../02-architecture/decisions/060-saved-explorer-views-on-public-pages.md)).

| Item | Behaviour |
|---|---|
| Allowed views | `PublicAnalysisPolicy`: public views saved by users, data source `allocations`, scope all allocations, state, dispatch area or cohort. Not allowed: system views, filters, reference hospitals, plugin dimensions and measures, and the dimensions hospital, state and dispatch area. |
| Viewer | Always a guest without own hospitals, also for administrators. The viewer is passed to every step of the analysis; no step looks up who is signed in. |
| Nothing is replaced | The Explorer replaces what is not available, for example a scope by all allocations or an unknown period by the last 12 months. Here the analysis that ran is compared with the stored one (scope, period, axes, metrics). When they differ, the view is not shown (`NotAllowed`). |
| Stored result | Pool `cache.statistics.public_analysis`, one entry per configuration, language and application version, for 8 days. `get()` computes only when there is no entry, `refresh()` replaces it. |
| Failed computation | Not stored. A result that is already stored stays. |

`PublicAnalysisViewChoices` lists the views an editor can choose. `PublicAnalysisUsageInterface` tells the Explorer which
pages use a view, for the warnings before deleting it, making it private or saving a changed analysis. Content implements it.
The page block and the weekly refresh belong to Content
([Statistics on pages](../content/page-translations.md#statistics-on-pages)).

### System view labels (i18n)

System views store **translation keys** (not display text) in `title`, `description`, and `config_json.title`, for example `stats.analysis_explorer.system_view.allocations-over-time.title`. At display time, [`SavedExplorerViewLabelResolver`](../../../src/Statistics/AnalysisExplorer/Application/SavedExplorerViewLabelResolver.php) resolves them via the `statistics` translation domain according to the active locale. User-created views keep plain-text titles and descriptions.

Copy for system views lives in `translations/statistics+intl-icu.{en,de}.xlf`. The sync command updates analysis configuration only; wording changes are made in the XLF files.

Library standards, dashboard alignment, and phased refactor backlog: [analysis-explorer-library-standards.md](analysis-explorer-library-standards.md).

Loading flow:

```text
AnalysisExplorerController (saved view route)
  └─ SavedExplorerViewLoader (id or legacy slug)
       └─ ExplorerConfigMapper (stored scope and period; `usePageScope=1` copies the page filter once)
            └─ AnalysisExplorerShell
```

Invalid saved config falls back to the default analysis and shows `stats.analysis_explorer.saved_view.invalid_config`.
A view whose row, column or plugin measure is not available to the viewer (plugin removed, missing right, other scope)
falls back in the same way with `stats.analysis_explorer.saved_view.unavailable`. The stored configuration stays
unchanged, and the view works again when the dimension or measure is back (ADR 059, section 8).

Whenever the page shows a fallback, the view cannot be saved; "save as" creates a new view. Editing title, description
and visibility (`SavedExplorerViewService::updateDetails()`) never changes the stored analysis of a view. An
inadmissible filter is no fallback: it is left out, and saving a changed analysis stores it without the filter.

Links from statistics pages into a saved view keep the page's scope and period (#1875): every
`StatisticWidgetNavigationTarget` to `app_stats_analysis_explorer_view` gets `usePageScope=1` in
`StatisticsNavigationUrlBuilder::buildFromTarget()` (overview cards, clinical features, portal tiles, ranking tables),
as do the embedded age-group chart and the transport time report. The sidebar and the library open a saved view with
its stored filter.

## Guided assistant

The library shows an entry card above the tabs. It links to `/statistics/analysis/assistant` and keeps the current scope so a new visit can seed the form. Without a period in the address, the assistant starts at the full history. A user who can use their own hospitals, and who is not a hospital-scope admin, gets that scope when the address has no scope, the same way as the other statistics pages. The label is “Meine Krankenhäuser”. The assistant is a Symfony FormFlow. The steps are question, data, scope, structure, filters, and summary. Scope and period come after the data step and only for allocations. Hospital analyses skip that step. They also skip filters; that step stays in the list and is disabled. The session stores the draft. The data step chooses allocations or hospitals. The card header shows the current step as a title and states what that step sets. Tabler's steps component sits below the form. A completed step opens again when its point is clicked. The first step cancels the draft and returns to the library. Later steps move back and forward. The page header does not open the analysis-context dialog.

The structure step sets the row dimension in its own field. The time-series question starts with allocations grouped by year. Other questions start with an empty row. A temporal row shows its grain beside it, defaulting to year. Changing scope or period reloads only those fields. The two-characteristic question also asks for the second characteristic, with its own grain when that characteristic is temporal and the row is not. Its suggestions are allocation pairs such as weekday and hour. Hospital analyses offer hospital pairs such as location and care tier, size and care tier, location and size, and state and care tier, and a toplist offers tier, size, location, and state. Titles name hospitals instead of allocations when that source is selected. Then one chart metric that the chosen axes allow. The second characteristic is required for that question and turns the chart into a heatmap. The same row and column is rejected. `percent_of_total` is not a chart metric. An allocations time series stays a line chart. A toplist stays a bar chart limited to the top 10. Hospital analyses use a bar chart, or a heatmap for the two-characteristic question. Filters are optional. Allocation analyses group them like the explorer filter drawer: demographics, allocation, and clinical care. A filter that is already a row or column is hidden. Hospital analyses skip the filter step. The summary lists the choice like an order and can jump back to each earlier step.

`guide`, `row`, `column`, `grain`, `columnGrain`, `metric`, `dataSource`, and any set filter keys are not the wizard state. They are added only when the finished draft opens the explorer, together with the scope and period from the form.

`ExplorerAssistantConfigFactory` turns that choice into an `AnalysisViewConfig` for the chosen data source. The chosen metric is both `visualMetricKey` and the only entry in `metricKeys`. Set filters land on `AnalysisViewConfig.filters`. The same normalizer and validator as the explorer accept the result. An invalid combination is discarded.

Opening the proposal goes to the blank explorer. When `guide` is present, `AnalysisExplorerController` replaces the default start configuration. Afterwards the shell is a normal editable analysis: it can be refined, filtered, saved, and exported. There is no separate assistant store or query.

## Order of the column values

The values of the column dimension have one order in chart, legend, table and CSV, whichever rows have data. It is the
order the dimension has as rows: by key, or for a plugin dimension the order the plugin gives its values (ADR 059). The
groups of a reference comparison keep their own order: the selected hospitals, then the others.

## Data basis

A line above the chart says how many allocations the analysis evaluates, for example "Data basis: 80 of 120 allocations
(66.7%) were included in this analysis." (ADR 059, section 5).

- **Total:** the allocations of the scope and period with all active filters, also the filters by plugin dimensions.
- **Included:** the allocations with a valid value in rows and columns; for a transport-time or plugin box plot also with
  a valid measurement. Each allocation counts once. The mean, the median and the percentiles of the transport time as
  plain metrics do not reduce this number, although allocations without a valid transport time do not enter them.
- **Shown:** always, also at 100 %. The line is missing only when there is no allocation, for the hospitals data source,
  and when the privacy rules withhold it: `ExplorerDataBasisFactory` checks the total like a result of its own (comparison
  rule and remainder), and the included and the left-out allocations as cells. A hidden grand total hides the line, too.
- **Missing imports:** the mark "unvollständig" stands at the end of the line by the rule of the central case count
  ([Case count](statistics-filter-and-scope.md)). It judges the selection, not the reference of a comparison. Without a
  result, the empty state names the missing imports in a sentence. Analyses of the hospitals data source have no mark.
- The CSV and PNG exports do not contain the line.

**Empty results:** `AnalysisExecution` names the reason (`emptyReason`), and `_empty_state.html.twig` shows the text and the
button for it. It stands in the chart card; the card with the results table is left out. The reason `no_values` means that
the selection has allocations, but none with a value for the analysis (0 allocations included in the data basis). When the
privacy rules withhold the data basis, the reason stays `no_data`, so that the text does not say that allocations exist.

**Core dimensions (#2868).** An allocation without a known value on an axis is left out of the rows, of the percentages
and of the included allocations. With two axes, one unknown value is enough. The line does not say which axis it was
(ADR 059 defers a breakdown per dimension).

| Dimension | Left out as unknown |
|---|---|
| Age group | no age, or an age above 99 |
| Transport time (groups) | no transport time, or a negative one |
| Gender, occasion, indication, secondary indication, infection, transport type, hospital cohort | no value |
| A single clinical feature or resource, for example ventilation | no value; "no" is a known value |
| Clinical features, clinical resources (all in one axis) | nothing: a feature without a value counts like "no", so the line shows 100 % |
| Time, urgency, department, speciality, assignment, hospital, dispatch area, state | nothing: the projection always has a value |

For the secondary indication and the infection, no value can also mean that there is none.

## Acceptance tests of plugin dimensions

The criteria of ADR 059, section 12, for the Analysis Explorer and the tests that cover them (#2845):

| Criterion | Test |
|---|---|
| The six research questions, including the linkage coverage with its four cases | `ResearchQuestionsTest` of the ED visit plugin, ten allocations in one table |
| Missing permission | `SavedExplorerViewLoaderTest` (view), `AnalysisExplorerShellPluginFilterTest` (filter), `AnalysisExplorerExportControllerTest` (CSV) |
| Mixed scope, empty scope, grant per plugin | `EncounterPluginAggregateAccessTest`, `ExplorerPluginDimensionsTest` |
| Two plugins need both grants | `ResearchQuestionsTest` |
| Invalid saved view | `SavedExplorerViewLoaderTest` |
| Privacy suppression | `ExplorerPrivacyGuardTest`, `ExplorerComparisonGateTest`, `ExplorerDataBasisFactoryTest`, `AnalysisExplorerExportControllerTest` |
| Removed plugin and its return | `RemovedPluginSavedViewTest`, `AnalysisExplorerExportControllerTest` (CSV) |
| Plugin key of another package | `PluginStatusTest`, `RegisteredPluginRepositoryTest`, `PluginKeyCheckTest` |

## Current limitations (intentional)

- Public user views are readable by `ROLE_PARTICIPANT`. Guests do not see them. There is no organization-wide audience.
- Two data sources: `allocations` (default blank explorer) and `hospitals` (master-data snapshot). The active source is fixed per saved view via `configJson.dataSource`; hospital analyses are opened from the library or via `?dataSource=hospitals` on the blank explorer route only.
- Hospital time-series views are not a default focus; temporal axes are reserved for allocation-derived hospital metrics in system views.
- CSV/table export (Alpha): results table as CSV with raw values (server-side `StreamedResponse`) and chart as PNG (client-side via ApexCharts `dataURI`).
- No URL-encoded config sharing. The analysis assistant may open the blank explorer with start parameters `guide`, `row`, `column`, `grain`, `columnGrain`, `metric`, `dataSource`, and the allocation filter keys that were set. Those name an analysis; they are not a serialized configuration.
- No pivot feature expansion beyond the results table matrix layouts.
- Legacy `/statistics/analytics/*` URLs redirect here; old saved Generic Analysis views are not migrated.
- Charts display a single `visualMetric`; additional metrics appear in the table only.
- Chart axis titles (`xAxisLabel` / `yAxisLabel`) render inside ApexCharts; the analysis title stays in the card header and is added to PNG exports only.
- The value axis title uses the same translated metric label as the results table and the export (`stats.analysis_explorer.metric.<key>`; distribution profiles use their profile label). Every chartable metric therefore needs that key in EN and DE; `ExplorerChartMetricLabelTranslationTest` checks it.
- Axes and legend show the urgency by its code (SK1). The tooltips add the name, "SK1 (Notfallversorgung)": `tooltipLabels` in the chart spec holds the longer text by label (#3069). The tooltip of a heatmap names the row and the column.
- The tooltip of a box plot names the category and, with columns, the series, with the same longer text. It lists the five values with the labels of the results table (`boxLabels` in the chart spec) and at most one decimal (#3177).
- Default locale remains `en`; German catalog exists for explorer keys in `statistics+intl-icu.de.xlf`.

## Architecture

```text
AnalysisExplorerController
  └─ appliedConfigState (default from DefaultAnalysisViewFactoryRegistry per dataSource)
       └─ AnalysisExplorerShell (LiveComponent)
            ├─ ExplorerConfigMapper (state ↔ AnalysisViewConfig, schema v3 + hospitalPopulation)
            ├─ AnalysisViewConfigNormalizer / AnalysisViewConfigValidator
            ├─ DataSourceCapabilitiesRegistry
            │     ├─ AllocationsCapabilitiesProvider
            │     └─ HospitalsCapabilitiesProvider
            ├─ ExplorerEditFormType + ExplorerEditFormNormalizer (hospital population in drawer)
            ├─ AnalysisAxisResolver / AnalysisAxisUpgradeMapper
            ├─ AnalysisRunnerRegistry
            │     ├─ AllocationsAnalysisRunner → AllocationsCountQuery → ExplorerAllocationAnalysisExecutor
            │     └─ HospitalsAnalysisRunner → HospitalsCountQuery → ExplorerHospitalAnalysisExecutor
            ├─ ExplorerQueryMapperRegistry (allocation + hospital mappers)
            ├─ AnalysisMatrix + AnalysisTotalsCalculator
            ├─ ExplorerChartPresenter
            ├─ ExplorerAnalysisSummaryFactory
            └─ ExplorerResultsTablePresenter
```

Explorer queries reuse **Generic Analysis** aggregation via a thin bridge layer. Allocations use `GenericAllocationAnalysisQuery`; hospitals use `GenericHospitalAnalysisQuery` with `HospitalPopulationModifier` for `all` / `participating` / `compare` modes. `ExplorerQueryMapperRegistry` selects the mapper by `dataSourceKey`.

### Metric model (Phase 7)

| Category | Explorer key | GA key | Notes |
|---|---|---|---|
| Count | `allocation_count` | `count` | Primary default; charts use `visualMetric` |
| Distribution | `percent_of_total` | `percent_of_total` | Optional table column via checkbox; applies to all summable table metrics (count, sum beds, …), not avg/min/max |
| Rate | `*_rate` | same | SQL aggregate per bucket |
| Statistical | `mean_transport_time`, … | same | Registered, not enabled yet. Enabling them needs the rule of #2869: each value judged by its valid transport times and their hospitals, and the number of values shown |
| Distribution profile | `transport_time_distribution` | — | Allocations: per-allocation transport minutes, box plot |
| Distribution profile | `measure_distribution` | — | Allocations: minutes of a plugin measure per allocation, box plot; offered per measure for the user's own hospitals (ADR 059, [extension points](../../02-architecture/extension-points.md)) |

Multi-metric tables: `metricKeys[]` in config; charts use a single `visualMetric`. Boolean breakdown counts (e.g. CPR cases) use dimension + `allocation_count`, not a separate metric.

## How to add another allocations metric

1. Register in GA `MetricRegistry` (if not already present).
2. Add `AnalysisMetricKey` case and catalog entry; map via `registryKey()` (`allocation_count` → `count` only).
3. Add i18n `stats.analysis_explorer.metric.{key}` (EN + DE).
4. If primary-selectable: include in `primaryMetricChoices()`; statistical metrics stay `isEnabledInStepOne() === false`.
5. Add tests in `ExplorerMetricCatalogTest` and query/result mapper coverage.

No per-metric SQL in Explorer — the GA bridge handles execution.

### Matrix model (Phase 8)

Schema **v3** replaces implicit `dimension` + `grain` with explicit axes:

| Field | Role |
|---|---|
| `query.rows` | Primary axis (`dimension` + `grain`) — maps to GA `primaryDimensionKey` |
| `query.columns` | Optional series axis — maps to GA `seriesDimensionKey` |
| `query.metrics` / `visualMetric` | Unchanged from Phase 7 |
| `presentation.tableLayout` | `flat`, `matrix`, `matrix_metrics_as_rows` |

**v2 upgrade orientation:** legacy breakdown + temporal grain (e.g. `gender` + `month`) becomes `rows=time(month)`, `columns=gender` so “over time” views keep the same chart orientation.

**Execution:** flat result rows (`bucket` = row key, `seriesKey` = column key) plus `AnalysisMatrix` for chart/table presenters. `AnalysisTotals` holds grand/row/column sums for summable metrics.

**Titles:** `distribution` / `over time` / `by` naming via `ExplorerTitleFactory::titleForAxes()`, `ExplorerDescriptionFactory` adds the generated description. Both name the shown metric with the label of the chart and the table (`ExplorerMetricLabel`), for example "Resuscitation room rate by Speciality over time". Only an analysis of case or hospital counts, also shown as a share, speaks of allocations or hospitals (#3100).

### Natural-language analysis summary

Under the chart title, the explorer shows a short human-readable summary of the **effective** analysis configuration (what is measured, for which population, which period, how it is grouped, and important filters). It is generated by `ExplorerAnalysisSummaryFactory` from the same normalized `AnalysisViewConfig` used for the query/result, and updates on every `rerunAnalysis()` / chart-row-limit change.

| Concern | Implementation |
|---|---|
| View model | `AnalysisSummaryViewModel` + `AnalysisSummaryPart` (plain vs emphasized text) |
| Labels | `ExplorerAnalysisSummaryLabelResolver` (scope/period); filter labels via `ExplorerFilterBadgePresenter` |
| i18n | `stats.analysis_explorer.summary.*` in `statistics+intl-icu.{en,de}.xlf` — no HTML in translations |
| UI | `_chart_card.html.twig` subtitle (`data-testid="stats-analysis-explorer-summary"`); chart card has no duplicate analysis title |
| Filters | Up to 2 inline in the summary; more are abbreviated with a tooltip of the full list (no separate filter badges in the page header) |

This is separate from saved-view metadata (`savedViewDescription` / `ExplorerDescriptionFactory`), which describes the view under the page title, on the library card, and in the edit dialog. Its generated text names dimensions mid-sentence with `stats.analysis_explorer.dimension_inline.<key>` (lowercase in English, the same as the heading in German), not with the heading labels `stats.analysis_explorer.dimension.<key>` (#2154). A new dimension needs both labels in EN and DE; `ExplorerInlineDimensionLabelTranslationTest` checks the inline ones.

### Export (Alpha)

| Format | Channel | Source | Classes |
|---|---|---|---|
| CSV (table) | Server `POST /statistics/analysis/explorer/export/table.csv` | `AnalysisRunResult` via `ExplorerResultsTableExportBuilder` → `TabularExportDocument` → `CsvTabularExporter` | Raw numeric cells, UTF-8 BOM, streamed |
| PNG (chart) | Client Stimulus `generic-analysis-chart#exportPng` | `downloadChartPng()` from `assets/lib/chart-png-export.js` (off-screen ApexCharts instance + `dataURI({ scale: 2 })`), shared with the chart cards (#2356) | Same chart spec as UI; adds `result.title` and Tabler font stack for export only |

CSV export re-runs the normalizer + runner pipeline and the comparison rule (see [Comparison rule](#comparison-rule-1859)). Config is submitted via POST with CSRF as `appliedConfigState`. Scope, period, filters, axes and metrics come from that state — the same source as the chart and data table. URL query parameters are not overlaid onto the export (URL scope/period overlay applies only when loading a saved view).

When an axis or the plugin measure of the state is not available to the viewer any more (`ExplorerViewAvailability`, the same check as for saved views), there is no file. The user returns to the start of the explorer with a notice (#3271). A filter that is not available is left out, as on the page.

### Reference hospital comparison (#1346)

A viewer with `HospitalPermission::Benchmarking` can compare up to **5 reference hospitals** with **the other hospitals in the selected scope** (allocations data source only). It is a synthetic series, not a separate benchmarking system.

| Item | Behaviour |
|---|---|
| Switch | An opt-in extra in the filter drawer, as the last filter group "My hospital(s) in comparison" (singular or plural by the number of candidates; expanded only while a comparison is set), with one short help text: the switch "Compare with the other hospitals in the scope" is off unless the view has references. Switching it on reveals the candidates as checkboxes (at most the number the scope allows; further ticks are dropped). Switching it off and applying removes the references and, for the case count, the share the comparison preselected, so the previous view comes back. The section is hidden when no reference is possible (single-hospital scope, too few hospitals, no Benchmarking grant in the scope, other data sources). |
| Groups | One series per reference hospital (its name) plus "Other hospitals in scope" / "Andere Krankenhäuser im Scope" (`GenericAnalysis` dimension `reference_group`: `CASE WHEN hospital_id IN (:reference_hospitals) THEN hospital_id::text ELSE 'others' END`, ids always bound). The groups are disjoint. For non-admins the viewer's other own hospitals (Statistics permission, not chosen as references) are left out of the comparison entirely (`excludedHospitalIds`, set by `ExplorerAnalysisQueryFactory`, #1859), so "other hospitals" holds foreign hospitals only; for administrators the groups add up to the population without comparison. |
| Preconditions | Allocations source; no manual column axis (the comparison takes the series slot; the form clears and disables the column field); a scope other than a single hospital; 1–5 distinct references; Benchmarking on every reference (admins: any hospital); every reference inside the scope; hospitals in scope − references ≥ `ScopePrivacyPolicy::MIN_HOSPITALS` (3), for **every** scope kind including "all" and "my hospitals"; and after period and analysis filters "other hospitals" still holds ≥ `ScopePrivacyPolicy::MIN_HOSPITALS` hospitals with cases (#1859, via `ExplorerCasesPerHospitalQuery`). |
| Hospitals in scope | `ScopeHospitalIdsQuery`: the distinct hospitals with allocations in `allocation_stats_projection` under the analysis scope conditions, independent of the period. It decides which references can be offered; the effective comparison also needs the contributing hospitals after period and filters (see Preconditions). |
| Share within group | `percent_of_series` (count distributions only): count of the bucket in the group ÷ all counted cases of the group (after filters and the usual handling of missing values, before chart or export limits). A group without cases has no share ("–", empty CSV cell); an empty bucket in a group with cases is 0 %. "Other hospitals" is a case-weighted pool, not an average of hospital shares. Switching the comparison on preselects "show percent" if the metric is a count distribution; for averages and rates the display stays as it is. A later explicit choice is stored and kept. With the share on, the chart plots the shares. |
| Effective view | `ExplorerReferenceComparisonPolicy::effective()` decides per viewer, in `AnalysisExecution` (live explorer), `SavedExplorerViewLoader` (saved and public views) and the CSV export. If the comparison is not available, the effective view has no references, no `percent_of_series` and no group labels (the rest is normalised again, so a grouped bar chart that only fits the comparison falls back), and shows the neutral notice `stats.analysis_explorer.reference_comparison.unavailable`. There is no partial comparison. The stored configuration is not changed by opening it. The page and the CSV only ever receive the effective configuration, so an unauthorised viewer of a public view, or an anonymous viewer of a system view (the only saved views anonymous viewers can open), never gets the reference ids or names. |
| Table and CSV | Flat table with a "Group" column and the share within the group; no footer share (shares add up per group). The CSV uses the same group labels; never rows per other hospital. Without an effective comparison the group column is absent. |
| Saving | Saving stores the configuration as it is in the explorer at that moment. If the comparison was not available when the view was opened (for example a grant was withdrawn), saving stores it without the comparison. |

### Comparison rule (#1859)

Every explorer result for a non-admin viewer passes `ComparisonPrivacyRule` (#1857, definitions in
[statistics-filter-and-scope.md](statistics-filter-and-scope.md)): at least three contributing hospitals, at least two
of them foreign, and the largest foreign hospital at most 85 % of the foreign cases. A result made only of the viewer's
own hospitals is always shown. Administrators are exempt.

| Item | Behaviour |
|---|---|
| Input | `ExplorerCasesPerHospitalQuery`: the result's population after scope, period, analysis filters, the axes' missing-value handling and the reference comparison, as cases per hospital. It maps a count-only copy of the query and runs `GenericAllocationAnalysisQuery::casesPerHospital()` (same `FROM`/`WHERE` as the result, grouped by bucket, series and hospital). The comparison rule counts every allocation once per hospital (`GenericAllocationAnalysisQuery::casesByHospital()`, #2905): with clinical resources or features on an axis an allocation falls into several buckets, and the cells count its indicators. The hospitals data source counts every hospital of the population once (`GenericHospitalAnalysisQuery::casesPerHospital()`). |
| Remainder (ADR 058, #2836) | For the allocations data source and a scope narrower than all assignments, the remainder "all assignments minus the scope" must also pass the rule. `ExplorerCasesPerHospitalQuery::casesByHospitalWithAllAssignments()` reads the cases per hospital in the scope and in all assignments in one statement (`GenericAllocationAnalysisSqlBuilder::buildCasesPerHospitalWithAllAssignments()`), with the same population otherwise, including excluded hospitals and the reference parameters. The rule is applied in PHP (`ComparisonPrivacyRule::isShownWithRemainder()`), as on the other pages. An empty remainder passes; a hospital with more cases in the scope than in all assignments withholds the result and logs a warning; a result of own hospitals only is shown as before. The hospitals data source and the small cells are not checked against the remainder. |
| Where | `AnalysisExecution` (live explorer, saved and public views, embedded charts) and the CSV export, both through `ExplorerPrivacyGuard` (#2843). The rule is checked before the runner, so a withheld result is not computed. An empty result passes. A result with values but without any contributing hospital is withheld as well (fail closed, ADR 059). |
| Withheld | The page shows the empty state `withheld` with the shared texts `stats.comparison_withheld.*` (one text for every reason) instead of chart and table. The CSV keeps the header of an empty result and has one row with `stats.comparison_withheld.export_notice`, like the top lists. |

### Small cells (#1859)

Within a shown result, `ExplorerCellSuppressor` applies the small-cell rule of #1858 (definitions in
[statistics-filter-and-scope.md](statistics-filter-and-scope.md)) for non-admins, as the last step of
`ExplorerPrivacyGuard`. Administrators see every number.

| Item | Behaviour |
|---|---|
| Cells | The bucket × series combinations of the result, plus the row, column and grand totals. Cases and hospitals per cell come from `ExplorerCasesPerHospitalQuery::cells()` (same population as the result). A cell is hidden with < 10 cases or < 3 contributing hospitals (< 2 foreign); a cell of own hospitals only is shown. Reference hospitals of a comparison count as own (the viewer holds Benchmarking on them). |
| Complement | Without a column axis all buckets with the total form one partition. In a matrix every row and every column with its total, the row totals and the column totals are partitions; a partition with exactly one hidden cell, or whose hidden cells fail the rule together (cases added up, hospitals united, #2517), hides its smallest shown cell with foreign hospitals, repeated until nothing changes (`CellSuppression::partitions()`). Clinical resources and features (one case in several buckets) only hide single cells. |
| Derived metrics | Every metric of a hidden cell is hidden: shares, means, medians, percentiles. A rate is also hidden on its own when its numerator (rate × cases ÷ 100) has < 10 cases. |
| Hospitals data source | Cells count hospitals: a cell needs ≥ 3 hospitals, ≥ 2 foreign; the case minimum does not apply. Minimum and maximum of beds follow the cell. Minimum and maximum of allocations also need ≥ 10 hospitals in the cell, otherwise they show "< 10 hospitals" (#3198). The footer hides the minimum and maximum of all rows when a row hides its own, because they could be the hidden value. With allocation figures the comparison rule reads each hospital's allocations as its cases (#2821). |
| Box plots | Transport time per allocation: the cell rule on the allocations with a valid transport time, the values the box is drawn from. A plugin measure works the same way on the allocations with a valid value of the measure (`AnalysisQuery::$measureKey`). Cases and hospitals of every cell, the comparison rule and the remainder check read this population (`AnalysisQuery::$validTransportTimeOnly`, #2862); the distribution query leaves out the excluded hospitals of a reference comparison like the result. All allocation queries (result, cases per hospital, remainder, box plot) are built on one population (`AllocationPopulationSqlBuilder`). With a clinical indicator axis an allocation gives one value for every indicator it has, as it is counted once per indicator (#2913). Profiles of one value per hospital (beds, allocations per hospital, median transport time per hospital): the hospital rule; the box is shown with its exact minimum and maximum (#3198). Allocations per hospital and median transport time per hospital also need ≥ 10 hospitals in the cell (`ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES`, #2821); below it the box plot is left out and the table shows "< 10 hospitals". A row with a value but without a known cell is hidden (#3286). |
| Totals | Totals are computed before hiding and stay (the complement protects them); hidden totals show the text. |
| Display | Table and CSV show "< 10", "< 3 hospitals" or "hidden" instead of the number (`AnalysisRunResult::suppressedLabel()`), the table explains the texts below. Charts show a gap with the text in the tooltip: `suppressedLabels` per chart for one series, per series for several, per cell for the heatmap; hidden box plots are left out. |

### Values that do not exist (#2996)

A count is 0 without cases. A rate, a mean, a minimum or a maximum is not defined then, and is not 0.

| State | When | Table | Chart |
|---|---|---|---|
| Zero | the value was observed | `0`, `0 %` | drawn |
| Not applicable | no cases in this combination or in this filled month, or a share of zero | `n/a` | gap |
| Missing | cases, but no recorded value; also a total that is not computed (rates, means) | `–` | gap |
| Hidden | see [Small cells](#small-cells-1859); always comes first | its text | gap |

- `AnalysisResultRow::$metricValues` has no entry for a value that is not applicable, and `null` for a missing one.
  `AnalysisMetricKey::isAdditive()` says which metrics are 0 without cases. The table shows `ExplorerValueState`.
- Charts carry the reason in `absentLabels`, parallel to `suppressedLabels`. The heatmap draws both in grey.
- A hidden bar has a flat grey line on the zero line, always of the same size (#3311). A zero and a value that does not
  exist have no mark. A hidden part of a stacked bar has no place of its own, and a line has a gap. A note below the chart
  explains each case (`_hidden_values_legend.html.twig`), also in print and in the PNG export.
  The bar charts of the overview, Insights, Benchmarking, the closed department assignments, the hospital population and
  the monthly report use the same mark and note (#3441).
- The CSV has an empty field for both states. Before #2996 a rate of a filled month was `0` there.
- A chart that shows nothing because of hidden values is replaced by the text "All values hidden", without the image
  download and without its data in the page (`allHidden` in the chart spec). Zeros next to hidden values do not count as
  shown. A box plot is hidden when no box is left and a cell is hidden. The table stays.
- A share is left out when its denominator is hidden, because "not applicable" would say that the denominator is 0.
- On a chronological time axis, a period without any import has no value (#2997, see [Time axis](#time-axis)).

### Time axis

The time dimension has two kinds of units (`AnalysisDimensionGrain`, #2997):

| Unit | Values | Bucket |
|---|---|---|
| Chronological | `day`, `calendar_week`, `calendar_month`, `calendar_quarter`, `year` | one period with its year |
| Seasonal | `week`, `month`, `quarter` | the same period of all years, added up |

- The seasonal values are older. Stored analyses and links use them, so they keep their meaning and their numbers.
- Calendar weeks use the ISO week year. The projection stores the ISO week with the calendar year, and the
  `DimensionRegistry` derives the week year from both: 2024-12-30 is in week 1 of 2025.
- A chronological row axis shows every period (`ExplorerChronologicalAxis`). It starts with the selection, or with the
  first observed period when the selection is open, and ends with the selection or the running period.
- `ExplorerTimeAxisLevels` gives each period a data level, by the rules in
  [Time series data levels](statistics-filter-and-scope.md#time-series-data-levels-2997). A period without data has no
  value. With data and without a matching case it counts 0.
- A period is marked as incomplete when it is running or when the selection cuts it off; every viewer sees this. A period
  with a partial delivery is marked only for viewers who may see the data of every hospital of the scope.
- The mark is a hollow marker in line charts and a pale fill with an outline in bar charts, both explained by a line under
  the chart (`_incomplete_periods_legend.html.twig`), which the PNG export repeats. It is also a text in the tooltip and in
  the heatmap label, a badge in the table and a text in the CSV.
- New analyses, the assistant and the system views `allocations-over-time` and `gender-over-time` use the chronological
  month. An analysis stored without a unit still means the seasonal month.
- A seasonal axis follows the year: January to December, quarter 1 to 4, week 1 to 52 (53 when it was observed). A closed
  selection shows only the parts of the year that it contains.
- The label of a seasonal axis names the years with data, for example `Month (seasonal), 2022–2024`. It is part of the
  chart, the table and the CSV, and `AnalysisRunResult::$seasonalYears` holds it.
- A seasonal value is a sum, not a mean per year. A seasonal period is marked as incomplete when it is incomplete in one of
  the years, or when it is complete in fewer years than the other periods. Week 53 is not compared with the other weeks.
- The years come from the scope as a whole. That hospitals joined in different years is not marked.
- The levels apply to the row axis. A time dimension in the columns has its year or names its years, but has no filled
  periods and no marks.

### Chart row limit

Charts can optionally show only the **top 5** or **top 10** row buckets (primary axis). Default is **all** rows — unlike Generic Analysis, which auto-limits categorical charts to top 5.

| Area | Behaviour |
|---|---|
| Chart | Top 5 / Top 10 / All (btn-group in chart card header) |
| Table | Always full data |
| CSV export | Full table (unchanged) |
| PNG export | Uses reduced chart specs |

- Persisted in saved views as `presentation.chartRowLimit` (`5`, `10`, `all`; missing = `all`).
- URL override: `?chartTop=5|10|all` merged into initial `appliedConfigState` by `AnalysisExplorerController`.
- Live action `setChartRowLimit` rebuilds chart specs and the natural-language summary (no DB re-query).
- Control visible when row axis is non-temporal and distinct row count > 5.
- Reduction reuses `ChartPrimaryBucketLimiter` (shared with Generic Analysis). Explorer shows only the top N row buckets — no aggregated „Other“ remainder bucket (unlike Generic Analysis).

```json
{
  "schemaVersion": 4,
  "dataSource": "allocations",
  "query": {
    "scope": { "group": "public", "detail": null },
    "period": { "type": "last_12_months", "year": null, "quarter": null, "month": null },
    "metrics": ["allocation_count"],
    "visualMetric": "allocation_count",
    "rows": { "dimension": "time", "grain": "month" },
    "columns": { "dimension": "gender", "grain": "total" }
  },
  "presentation": {
    "chartType": "grouped_bar",
    "tableLayout": "matrix",
    "chartRowLimit": "all"
  },
  "title": "Allocations by gender over time"
}
```

v1–v4 configs with known fields are upgraded on load via `ExplorerConfigMapper` + `AnalysisAxisUpgradeMapper`. Unknown catalog keys fail. Serialisation always writes v5, which adds `query.referenceHospitals` (list of hospital ids, empty without comparison, #1346); a v4 state loads unchanged, without a comparison. `presentation.mode` is not part of v5.

### Hospitals data source

| Item | Value |
|---|---|
| Blank explorer URL | `?dataSource=hospitals` opens the hospitals default; saved views use `configJson.dataSource` (no in-page switcher) |
| Default view | `hospital_master_cohort` × `hospital_count`, population `participating`, bar chart |
| Available metrics | Aggregate metrics (`hospital_count`, `sum_beds`, …) plus distribution profiles (`beds_distribution`, `allocations_per_hospital_distribution`, `transport_time_per_hospital_distribution`) |
| Hospitals with allocations (#2821) | Allocation figures (`total_allocations`, `avg_allocations_per_hospital`, `min_allocations`, `max_allocations`, the two per-hospital allocation profiles) count only hospitals with allocations in the period. A query that mixes them with master-data metrics uses that population for every metric, beds and hospital count included. Master-data-only queries count every hospital of the population. This applies to administrators as well. |
| Multi-metric tables | Chart metric + optional additional table metrics in the edit drawer (aggregate metrics only; distribution profiles use fixed n/min/p25/median/p75/max columns) |
| Distribution profiles | Selecting a profile sets `chartType` to `box_plot`, runs raw-value SQL (per hospital or per allocation depending on data source), and aggregates with `DescriptiveStatisticsCalculator` per `(row bucket, series)` cell. Transport-time profiles format values in minutes. Supports an optional column axis or hospital compare mode as the series dimension; not combinable with temporal row dimensions: choosing a profile in a view with time rows switches the rows to the column dimension (the column is then empty), or to `urgency` without a column, and a notice names the new rows (`ExplorerBoxPlotRowSwitcher`, #3010). Choosing time rows in a box plot view switches the metric back to the default count. Compare mode and a manual column axis remain mutually exclusive. Choosing a column other than the participation group switches the population back to participating hospitals and disables the compare option. |
| Box plot chart type | `box_plot` — only available when `visualMetric` is a distribution profile |
| Schema field | `query.hospitalPopulation` (`all`, `participating`, `compare`) |
| System views category | `Hospitals` (seeded by `app:statistics:explorer-views:sync`) |

```json
{
  "schemaVersion": 5,
  "dataSource": "hospitals",
  "query": {
    "scope": { "group": "public", "detail": null },
    "period": { "type": "last_12_months", "year": null, "quarter": null, "month": null },
    "hospitalPopulation": "participating",
    "metrics": ["hospital_count"],
    "visualMetric": "hospital_count",
    "rows": { "dimension": "hospital_master_cohort", "grain": "total" },
    "columns": null
  },
  "presentation": {
    "chartType": "bar",
    "tableLayout": "flat",
    "chartRowLimit": "all"
  },
  "title": "Hospitals by hospital cohort"
}
```

Saved views are bound to `configJson.dataSource`. When opening a saved view without `?dataSource=` in the URL, the stored data source is used automatically. The query parameter is an explicit override only: if it conflicts with the saved view (e.g. `?dataSource=allocations` on a hospitals view), the explorer shows `stats.analysis_explorer.saved_view.data_source_mismatch` and falls back to the default for the requested source.

UI-only LiveProps on the shell: `isEditOpen`, `configWarning`, `analysisRevision`, `appliedConfigState`, `locale`. Chart/table output is request-scoped (not persisted in LiveProps).

## Config state format (schema version 5)

Legacy v1/v2 examples are upgraded on load. Current serialisation format:

Legacy flat state (`scopeGroup`, `period`, `dimensionGrain`, …) is upgraded on load via `ExplorerConfigMapper::upgradeLegacyState()`.

`ExplorerConfigMapper::buildViewConfig()` builds the system views from a filter state and view preferences. `filterToStateArray()` writes the page filter as such a state.

### Analysis filters (drawer)

Analysis filters narrow the allocation set **before** row/column grouping. They are stored in config state as `query.filters` (array of `{ dimensionKey, operator, value }`). This is separate from **scope/period** (see [statistics-filter-and-scope.md](statistics-filter-and-scope.md)).

| Dimension key | Form field | Operator | Notes |
|---|---|---|---|
| `department` | `filterDepartmentId` | `equals` | Single-select dropdown |
| `speciality` | `filterSpecialityId` | `equals` | Single-select dropdown |
| `indication` | `filterIndicationId` | `equals` | Single-select; labels show name + code |
| `secondary_indication` | `filterSecondaryIndicationId` | `equals` | Single-select dropdown |
| `indication_group` | `filterIndicationGroupId` | `equals` | Virtual filter; expanded to `indication IN (...)` at query time |
| `urgency` | `filterUrgency` | `equals` | Readable labels (emergency/inpatient/outpatient) |
| `transport_type` | `filterTransportType` | `equals` | |
| `gender` | `filterGender` | `equals` | |
| `age_group` | `filterAgeGroup` | `equals` | Aggregate buckets `under_18`, `adults` (18 and over), `over_80` plus the age buckets `0_17`, `18_29` … `90_99`; cases without age are excluded, see [Age group filter](statistics-filter-and-scope.md#age-group-filter) |
| `resus` / `cpr` / `ventilation` | boolean fields | `equals` | `0` / `1` |
| `assignment` | `filterAssignmentId` | `equals` | |
| `<plugin key>.<name>` | `pluginFilters` (dimension key to bucket key) | `equals` | Single-select per plugin dimension, one group per plugin; own hospitals only (ADR 059, [extension points](../../02-architecture/extension-points.md)) |

**Legacy saved views:** Older configs may still store `department` / `speciality` / `indication` filters with operator `in` and an array value. On load, only the first ID is applied to the dropdown.

**Axis conflict:** A filter is disabled (and removed from config) when its dimension is already used as a row or column axis. `indication_group` is also disabled when `indication` is an axis (it resolves to the same column).

**Plugin filters:** A plugin filter counts only allocations whose assigned encounter has the chosen value. `ExplorerAnalysisFilterPolicy` leaves out a filter whose dimension or bucket is not in the capabilities of the viewer and the scope, for example in a public view opened without the grant. The filter then appears neither in the drawer nor in the active filters, and page and CSV export show the unfiltered figures. No notice is shown.

**Hospitals data source:** All analysis filters are disabled; only allocation analyses support drawer filters.

**Combined filters:** Multiple filters are combined with AND logic. Selecting both specific indications and an indication group restricts to the intersection.

**Filter state is not URL input (#2047):** Analysis filters never come from URL query parameters, so the rule of [invalid filter values (#1796)](statistics-filter-and-scope.md#invalid-filter-values-1796) does not apply to them. A filter key that is neither a core filter nor of the form `<plugin key>.<name>`, or an unknown operator, makes `ExplorerAnalysisFilterMapper::fromStateArray()` throw `InvalidExplorerConfigException`, and each way into it handles that: a saved view falls back to the default analysis with the invalid-configuration notice (`SavedExplorerViewLoader`); the Live Component state `appliedConfigState` is a non-writable `#[LiveProp]` protected by the Live Component checksum; the CSV export answers 422 without naming the value (`AnalysisExplorerExportController`).

**Reference data cache:** Entity-backed dropdown choices (department, speciality, assignment, indication, indication group) are loaded through [`ExploreFilterOptionsProvider`](../allocation/explore-filter-reference-cache.md) (`cache.allocation.reference_data`, TTL 1 hour). After cache warmup, opening or refreshing the edit drawer does not re-query those tables. Manual invalidation: `bin/console cache:pool:clear cache.allocation.reference_data`.

**Scope/period choice loading:** Scope detail options (state, dispatch area, hospital under `my_hospitals`, cohorts) come from [`StatisticsFilterFormChoiceProvider`](../../../src/Statistics/UI/Application/StatisticsFilterFormChoiceProvider.php). State and dispatch-area names are batch-loaded (`findNamesByIds`); eligible rows, cohort choices, and hospital summaries are memoized for the request so LiveComponent `refreshEditForm` rebuilds do not repeat those lookups. User-specific hospital lists stay uncached across requests (permission-sensitive). See Issue [#409](https://github.com/nplhse/collaborative-ivena-statistics/issues/409).

**Classes:** `ExplorerAnalysisFilterMapper`, `ExplorerAnalysisFilterExpander`, `ExplorerAnalysisFilterPolicy`, `AnalysisFilterChoiceProvider`, `ExplorerFilterBadgePresenter`.

## Supported capabilities (allocations)

| Area | Values |
|---|---|
| Data source | `allocations` |
| Count metric | `allocation_count` (maps to GA `count`) |
| Distribution metric | `percent_of_total` (table column; requires `allocation_count`, breakdown + `total` grain) |
| Rate metrics | `prevalence_rate` (clinical indicator dimensions only), `cpr_rate`, `resus_rate`, `shock_rate`, `ventilation_rate`, `cathlab_rate`, `pregnancy_rate`, `work_accident_rate`, `with_physician_rate`, `infection_rate` |
| Statistical metrics | catalogued but disabled in Phase 7 (`mean_transport_time`, …) |
| Temporal dimension | `time`, units: see [Time axis](#time-axis) |
| Breakdown dimensions | `gender`, `urgency`, `age_group`, `department`, `hospital_cohort`, `speciality`, `occasion`, `assignment`, `indication`, `infection`, `weekday`, `hour`, `clinical_resources`, `clinical_features`, `resus`, `cathlab`, `cpr`, `ventilation`, `shock`, `workAccident`, `pregnancy`, `with_physician`, `secondary_indication`, `transport_type`, `transport_time_bucket`, `day_time_bucket`, `shift_bucket` |
| Scope-gated breakdowns | `hospital` (admins only, in every scope: it names each hospital with its figures), `state`, `dispatchArea` (visible when `GenericAnalysisDimensionPolicy` allows for user + filter scope) |
| Grains (breakdown dims) | `total` (default); `month`, `year` for multi-series over time |
| Charts | `bar`, `line`; multi-series (breakdown + month/year): `grouped_bar`, `stacked_bar`, `line` |

Multi-series: when `columns` is set (or legacy breakdown + temporal grain), the query groups by row bucket and column series.

### System demo views (14)

Six original views (`allocations-over-time`, `gender-over-time`, …) plus eight Phase 6A demos: `age-group-distribution`, `allocations-by-weekday`, `allocations-by-department`, `transport-type-distribution`, `day-time-bucket-distribution`, `shift-bucket-distribution`, `with-physician-distribution`, `secondary-indication-distribution`.

### Discovery handoff (Phase 6A)

| Source | Notes |
|---|---|
| `DimensionRegistry` | 27 existing keys + 5 new registry entries (`secondary_indication`, `transport_type`, `day_time_bucket`, `shift_bucket`, `with_physician`) — analysis-layer only, columns already in `allocation_stats_projection` |
| Excluded | `age` (numeric/histogram), standalone `year`/`month` keys (covered by `time` + grain), `with_physician_rate` (boolean `with_physician` instead) |
| Scope policy | `hospital`, `state`, `dispatchArea` filtered via `GenericAnalysisDimensionPolicy` |

## How to add another allocations dimension

1. Register the dimension in `DimensionRegistry` (if not already present) with projection column and label metadata.
2. Add an `AnalysisDimensionKey` enum case to `allocationsCatalog()` and its group to `explorerCategory()`.
3. Capabilities are derived automatically; scope-gated dims need `GenericAnalysisDimensionPolicy` rules.

The enum is the catalog of core dimension keys. Axes, capabilities and saved configurations carry the key as a string (`AnalysisAxisRef::$dimensionKey`, `DataSourceCapabilities::$dimensions`), and the capabilities give the group of each dimension in the choice lists (`DataSourceCapabilities::categoryOf()`), so keys that are not enum cases can be added later (ADR 059, #2845). Only keys that are enum cases are accepted today.
4. Add i18n key `stats.analysis_explorer.dimension.{key}` (EN + DE).
5. If a glossary page explains the values, add it to `ExplorerDimensionGlossary`. A plugin names the page in its
   `FactDimension` (`glossaryRoute`, `glossarySection`).
6. Optionally add a system demo view in `ExplorerSystemViewSeeder`.
7. Add unit tests (capabilities, query mapper, label resolver) and integration coverage.

No changes to `AllocationsCountQuery` SQL are required when the dimension is in `DimensionRegistry` — the GA bridge handles aggregation and labeling.

Grain resolution is centralized in `AnalysisAxisResolver` (per-axis defaults, capability clamping, and period-based time-grain clamp via `TimeSeriesGrainResolver`). A month period refines every coarser unit to `day`. A quarter period refines `quarter` to `month`, and `calendar_quarter` and `year` to `calendar_month`. A year period refines `year` to `calendar_month`. `all` + explicit `year` is left unchanged. The periods of an axis are described in [Time axis](#time-axis).

## How to add another data source later

1. Add `AnalysisDataSourceKey` and a `DataSourceCapabilities` provider.
2. Implement `AnalysisRunnerInterface` and register in `AnalysisRunnerRegistry`.
3. Add query class under `Infrastructure/Query/`.
4. Wire capabilities into normalizer/validator (today: allocations-only assumptions).
5. Extend `ExplorerConfigMapper` / default factory for the new `dataSource` value.

## Code map

| Layer | Path |
|---|---|
| Controllers | `AnalysisExplorerController.php`, `AnalysisExplorerLibraryController.php`, `SavedExplorerViewFavoriteController.php` |
| Saved views | `SavedExplorerView.php`, `SavedExplorerViewRepository.php`, `ExplorerSystemViewSeeder.php`, `SavedExplorerViewLoader.php`, `SavedExplorerViewService.php` |
| Favorites | `SavedExplorerViewFavorite.php`, `SavedExplorerViewFavoriteService.php` |
| LiveComponent | `src/Statistics/AnalysisExplorer/UI/LiveComponent/AnalysisExplorerShell.php` |
| Config | `src/Statistics/AnalysisExplorer/Application/ExplorerConfigMapper.php` |
| Normalizer / Validator | `AnalysisViewConfigNormalizer.php`, `AnalysisViewConfigValidator.php` |
| Axis resolver | `AnalysisAxisResolver.php`, `AnalysisAxisUpgradeMapper.php` |
| Matrix / totals | `AnalysisMatrix.php`, `AnalysisTotalsCalculator.php`, `AnalysisTotals.php` |
| Capabilities | `AllocationsCapabilitiesProvider.php`, `DataSourceCapabilities.php`, `ExplorerMetricCatalog.php`, `ExplorerMetricCapabilityPolicy.php` |
| Query bridge | `ExplorerAllocationQueryMapper.php`, `ExplorerAllocationResultMapper.php`, `ExplorerAllocationAnalysisExecutor.php`, `AnalysisDimensionLabelResolver.php`, `ExplorerMetricKeyMapper.php` |
| Runner / Query | `AllocationsAnalysisRunner.php`, `Infrastructure/Query/AllocationsCountQuery.php` (facade over executor) |
| Presenters | `ExplorerChartPresenter.php`, `ExplorerResultsTablePresenter.php` |
| Templates | `src/Statistics/UI/Twig/templates/analysis_explorer/`, `analysis_explorer_library/` |
| Scope/period form | `src/Statistics/UI/Form/StatisticsScopePeriodType.php` |
| Translations | `stats.analysis_explorer.*` in `translations/statistics+intl-icu.{en,de}.xlf` |

## Tests

| Type | Path |
|---|---|
| Unit | `tests/Statistics/Unit/AnalysisExplorer/` |
| Integration | `tests/Statistics/Integration/AnalysisExplorer/` |
| Functional | `tests/Statistics/Functional/Controller/AnalysisExplorerControllerTest.php`, `AnalysisExplorerLibraryControllerTest.php`; the `AnalysisExplorerShell` Live Component in `tests/Statistics/Functional/LiveComponent/AnalysisExplorer/` |

## Related documentation

- [projection-and-materialized-views.md](projection-and-materialized-views.md)
- [Data quality indicator](data-quality-indicator.md)
