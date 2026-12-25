# Overview dashboard performance

Notes from profiling for [issue #408](https://github.com/nplhse/collaborative-ivena-statistics/issues/408).

## Admin default scope (Aug 2026)

Administrators previously defaulted to `my_hospitals`, which resolves to **all** hospital IDs and applies `hospital_id IN (...)` across overview metrics, slice, and self-benchmark — same population as `public`, but a worse filter for the planner.

`StatisticsFilterInputFactory` now defaults admins to `public`. Participants with hospital access still default to `my_hospitals`. Explicit `?scope=my_hospitals` remains available for admins.

## Profiler snapshots

### Single hospital (earlier)

Request: `GET /statistics/?hospital=40&period=last_12_months&scope=hospital`

| Metric | Value |
|--------|-------|
| Database queries | 52 |
| Query time | ~1032 ms |

Dominant: Self-benchmark ~570 ms, metrics ~354 ms, slice ~38 ms.

### Public `period=last_12_months` (after admin default)

Request: `GET /statistics/?period=last_12_months`

| Metric | Value |
|--------|-------|
| Database queries | 50 |
| Query time | **~5347 ms** |

Dominant:

| Approx. time | Source |
|--------------|--------|
| ~3425 ms | Self-benchmark distributions (`WHERE (period OR 1=1)` full scan + large `UNION ALL`) |
| ~1671 ms | Self-benchmark core metrics (same tautological union where) |
| ~127 ms | `OverviewSliceQuery` |

Self-benchmark compares `period=last_12_months` (primary) to `all` (comparison). Public + `all` → comparison predicate `1 = 1`.
Since #1071 the comparison is the previous period of the same length (for `last_12_months` the 12 months before), so the comparison side is bounded; `all` compares the period with itself and shows no comparison.

## Mitigation (Aug 2026)

1. **Lazy Turbo-Frame** `GET /statistics/overview/self-benchmark` — KPI grid + hospital insights load after first paint (same pattern as Top Reports).
2. **Sync path** only runs metrics + slice (plus `transport_type` buckets in `OverviewSliceQuery`; charts no longer need `BenchmarkReport`). The isochrone origin heatmap is a separate lazy Turbo-Frame (`GET /statistics/widgets/isochrone-origin-map`) and is not part of the sync query budget.
3. **Slim overview aggregation** `BenchmarkAggregationProvider::aggregateForOverview` — reduced core counters + `indication` distribution only (full provider unchanged for `/statistics/benchmarking`).

Sync query budget: `tests/Statistics/Functional/Controller/OverviewDashboardQueryCountTest.php` (max 38 queries, including the short key lookups of the result cache (#3205) and the header notification badge lookup from ADR 016; asserts no self-benchmark SQL on sync).

## Capacity and closures (#3199, Dec 2026)

Forced allocations and closures load in their own lazy frame (`GET /statistics/overview/capacity`) and use the caches of
their analysis pages. Measured on a development server with synthetic data (50,224 projection rows, 1,533 closures),
three requests each, compared with the top-reports frame:

| Scope and period | Capacity, empty cache | Capacity, cached | Top reports, empty cache |
|---|---|---|---|
| one hospital, last 12 months | 119–149 ms | 89–91 ms | 102–119 ms |
| my hospitals, all time | 168–176 ms | 91–100 ms | 130–135 ms |
| public, last 12 months (with comparison) | 134–137 ms | 85–89 ms | 125–128 ms |
| public, all time | 127–130 ms | 84–85 ms | 128–136 ms |

The frame was not measured on production data.

## Small cells (#1858, Nov 2026)

The small-cell rule needs the hospitals behind each count. Measured locally on the production mirror (about 2.3 million
projection rows, all hospitals, all time, best of three):

- `GetOverviewDashboardMetricsQuery` reads its counts grouped by hospital and adds them up in PHP; median age and mean
  transport time have their own scan. Together about as fast as the single-row query before (1.65 s), for every
  viewer, with the hospitals included.
- `OverviewSliceQuery` reads the hospitals only for restricted viewers (`withHospitals`): each group is formed per
  hospital first (`SliceBranchSql`); 2.6 s instead of 2.3 s. Administrators keep the old query.
- `OverviewTopEntitiesBatchQuery` also groups per hospital first (2.7 s, before #1858 2.8 s). A `DISTINCT` aggregate
  of the ids instead sorts every row and took 8.4 s; avoid it on the projection.

## Follow-up ideas

- Further tune metrics percentiles / indexes on `allocation_stats_projection` for public scopes
- Optional: period-bounded baseline for aggregate public (product change) to avoid comparison `1 = 1`
