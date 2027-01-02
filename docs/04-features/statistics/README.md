# Statistics

**Audience:** Developers extending analytics, dashboards, and the Analysis Explorer.

## Submodule overview

| Submodule | Route / area | Description |
|-----------|--------------|-------------|
| Projection & MVs | (background) | Denormalized `allocation_stats_projection` and materialized views |
| Top Lists | `/statistics/top-lists` | Catalog of ranked tables; detail routes under `/statistics/top-lists/{report}` (ranking depth Top 10–100 or All, page size 25/50/100, optional Scope/Period comparison, CSV export of the current ranking or merged comparison). Comparison mode is one card: A/B selection, side-by-side tables, shared pagination, swap of the two sides, and continue with A or B as the regular Top List. Catalogue list/detail pages for indications, departments, specialities, assignments, occasions, infections, and secondary transports link here; rows link to Explore show pages and to Insights. Secondary diagnoses share the indication catalogue. No top list exists for groups, hospitals, states, dispatch areas, or glossary terms. |
| Insights | `/statistics/insights` | Dimension analysis: overview, searchable directories, and detail/compare dashboards for indications (including groups), specialities, assignment, departments, occasions, infections, and secondary transports. Legacy Indication Insights URLs redirect here. |
| Reports | `/statistics/reports` | Report catalog; detail routes under `/statistics/reports/{type}` (Monthly Report including a compact Notzuweisungen summary, Transport Time Profile) |
| AnalysisExplorer | `/statistics/explorer` | Interactive saved-view analytics |
| Benchmarking | `/statistics/benchmarking` | Hospital comparison |
| DataQuality | Dashboard badges | Traffic-light data quality indicator |
| CaseFlow | `/statistics/case-flow` | Regional flow metrics and maps |
| ClosedDepartmentAssignments | `/statistics/closed-department-assignments` | Notzuweisungen / forced allocations (one lazy rankings frame for the six cards; KPI + grouping-sets slice on first paint) |
| ClosureAnalytics | `/statistics/closure-analytics` | Hospital-local source groups, clusters and single intervals, speciality volume series, estimated observation coverage, overlap-aware actual closure time, timeline drilldown, and weekday/time heatmap |
| Encounter analytics (beta) | `/statistics/encounter-analytics` | Descriptive encounter data of one hospital (ED visits, IVENA link, MTS triage, process times, disposition); page and figures from the ED visit plugin ([Statistics pages](../../02-architecture/extension-points.md#statistics-pages)), see [encounter README](https://github.com/nplhse/cois-ed-visit/blob/main/docs/hospital-overview.md) |
| HospitalPopulation | `/statistics/hospital-population/{section}` | Hospital population: Participation, Coverage, Beds, Allocations |
| Isochrone origin heatmap | Overview / Insights / closed-department analysis (hospital scope) | Lazy travel-time isochrone map |

## Documents

| Document | Description |
|----------|-------------|
| [projection-and-materialized-views.md](projection-and-materialized-views.md) | Projection table, MV refresh, test handling |
| [statistics-filter-and-scope.md](statistics-filter-and-scope.md) | Filter scopes and comparison resolution |
| [correctness-checklist.md](correctness-checklist.md) | Same numbers across surfaces: matrix, named exceptions, checklist for new surfaces |
| [data-quality-indicator.md](data-quality-indicator.md) | Traffic-light badge dimensions |
| [analysis-explorer.md](analysis-explorer.md) | Explorer V2 architecture and schema |
| [analysis-explorer-library-standards.md](analysis-explorer-library-standards.md) | Product standards and dashboard alignment |
| [insights.md](insights.md) | Dimension Insights (directories, detail, compare, search) |
| [indication-dashboard-performance.md](indication-dashboard-performance.md) | Insight detail SQL optimisation notes |
| [overview-dashboard-performance.md](overview-dashboard-performance.md) | Overview default scope and profiler hotspots |
| [case-flow.md](case-flow.md) | Geographic / case flow analysis |
| [closed-department-assignments.md](closed-department-assignments.md) | Notzuweisungen / forced allocations |
| [closure-analytics.md](closure-analytics.md) | Interval-based closure analytics |
| [closure-architecture.md](closure-architecture.md) | Source rows, analysis intervals, events, and the volume projection |
| [hospital-population.md](hospital-population.md) | Hospital population dashboard (Participation / Coverage / Beds / Allocations) |
| [directional-indicators.md](directional-indicators.md) | Shared delta colour (assessment), sign, and unit; compare tiles |
| [ranking-table.md](ranking-table.md) | Ranking table separate from DataTable |
| [isochrone-origin-heatmap.md](isochrone-origin-heatmap.md) | Hospital-scope travel-time isochrone heatmap |

## Reading order (statistics feature work)

1. [../../02-architecture/data-flow.md](../../02-architecture/data-flow.md)
2. [projection-and-materialized-views.md](projection-and-materialized-views.md)
3. [statistics-filter-and-scope.md](statistics-filter-and-scope.md)
4. [../../03-development/testing.md](../../03-development/testing.md)
5. Feature-specific guide for your area of work

Other role-based paths: [../../README.md#reading-paths](../../README.md#reading-paths)
