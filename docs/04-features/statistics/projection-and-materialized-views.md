# Statistics projection and materialized views

This document explains how allocation statistics are stored, how PostgreSQL materialized views fit into the read path, and how database resets work in the **test** environment (Zenstruck Foundry).

## Data layers

Statistics reads are built on two PostgreSQL layers:

| Layer | Relation | Role |
|-------|----------|------|
| **Projection table** | `allocation_stats_projection` | Denormalized facts per allocation (hospital, state, dispatch area, urgency, etc.). Rebuilt from imports via `AllocationStatsProjectionRebuilder`. |
| **Materialized views** | `mv_projection_*` | Pre-aggregated snapshots derived from the projection table for fast overview and scope checks. |

The projection table is the **source of truth** for analytics queries that scan raw facts. Materialized views are **caches**: they must be refreshed after the projection changes, or reads will see stale counts and hospital lists.

### Overview materialized views

Registered under group `overview` in `StatisticsMaterializedViewGroups`:

| View | Purpose |
|------|---------|
| `mv_projection_state_hospital_count` | Distinct hospital count per `state_id` |
| `mv_projection_dispatch_area_hospital_count` | Distinct hospital count per `dispatch_area_id` |
| `mv_projection_hospital_dimensions` | One row per `hospital_id` with state, dispatch area, location, and tier codes |

Doctrine maps these views to read-only entities under `App\Statistics\Infrastructure\Entity\Projection*`.

They are created by migration `Version20260519125102` (with unique indexes required for `REFRESH MATERIALIZED VIEW CONCURRENTLY` in production).

## Read path in the application

Typical flow:

1. Controllers resolve filters (`StatisticsFilterFactory`, `ComparisonScopeResolver`).
2. Scope resolution may use **materialized views** (e.g. `CountDistinctHospitalsForStateQuery`, `GetDistinctHospitalIdsByStateQuery`) to enforce rules such as “state scope requires at least three hospitals” (`ScopePrivacyPolicy::MIN_HOSPITALS`).
3. Dashboard and overview queries often read from the views for performance.
4. Deeper or legacy comparisons may still use `AllocationStatsProjectionScopeQuery`, which queries `allocation_stats_projection` directly.
   The Explorer's state and dispatch-area choices (scope choice policy `AllocationStatistics`) read the table too, so
   they are as fresh as the projection. They use a recursive skip scan over `idx_asp_state_hospital` and
   `idx_asp_dispatch_area_hospital` that visits each (scope, hospital) pair once instead of grouping every row
   (#1193); keep these indexes when changing the projection schema.

Because of this split, **the projection table and the materialized views can disagree** until a refresh runs. The application refreshes overview materialized views automatically when structural projection changes occur (see below). Routine re-imports of existing hospitals do not trigger a refresh; a daily check repairs what they leave behind (see [Daily consistency check](#daily-consistency-check)).

## Automatic materialized view refresh

Overview materialized views are refreshed automatically when the hospital structure in `allocation_stats_projection` changes:

| Trigger | Refresh? | Implementation |
|---------|----------|----------------|
| First import for a hospital (new `hospital_id` in projection) | Yes | `RebuildAllocationStatsProjectionHandler` after `rebuildForImport()` |
| Re-import of an existing hospital | No | Hospital already present in projection |
| Import deletion removing a hospital's last projection rows | Yes | `ImportRelatedDataCleanupService` after cleanup |
| Bulk rebuild (`app:statistics:rebuild-projection`) | Yes (always) | Command refreshes overview views at the end |

Detection uses `ProjectionOverviewChangeDetector` (cheap `EXISTS` queries on `allocation` / `allocation_stats_projection`).

Both automatic refreshes go through `OverviewMaterializedViews::refreshOrDefer()` (#578). When a view fails to refresh,
the import or deletion is not held up: the service logs `statistics_materialized_view.refresh_deferred` (warning)
and queues `RefreshOverviewMaterializedViews` on `async_priority_low`. That message throws while a view still fails,
so Messenger retries it and finally moves it to the `failed` transport. A projection run whose refresh was deferred
records `mv_refreshed = false`; it never reports the views as fresh.

### Daily consistency check

The scheduler job `statistics_mv_consistency` (daily 04:20 Europe/Berlin, `CheckOverviewMaterializedViews`) compares
each overview view with its own definition from `pg_matviews`, in both directions (`EXCEPT`; `MaterializedViewDriftQuery`). A view differs, for
example, after a re-import of a hospital whose tier, location, state or dispatch area changed in the meantime. The job
records `views_drifted`, logs `statistics_materialized_view.drift` (warning, view names only) and refreshes the
overview group; if that refresh fails, the run fails. The comparison costs about as much as a refresh, so it runs
once a day and not in `/health`.

Manual refresh remains available for repair:

```bash
php bin/console app:statistics:refresh-mviews --overview --apply
```

## Result cache tied to the projection

Some aggregates read many projection rows on every request and are cached until the projection changes (#1196):

| Result | Query | Pool |
|--------|-------|------|
| Overview dashboard metrics | `GetOverviewDashboardMetricsQuery` | `cache.statistics.projection_results` |
| Self benchmark of the overview (`aggregateForOverview`) | `BenchmarkAggregationProvider` | `cache.statistics.projection_results` |
| Benchmarking page (`aggregate`, #2316) | `BenchmarkAggregationProvider` | `cache.statistics.projection_results` |
| Catalog coverage (indication, group, other dimensions, hospital) | `CatalogCoverageQuery` (Allocation) | `cache.allocation.catalog_coverage` |
| Case Flow public baseline (#581) | `CaseFlowBaselineQuery` | `cache.statistics.projection_results` |
| Case Flow regional metrics, destination structure, origins, transport times and destination hospitals (#2346) | `CaseFlowRegionalMetricsQuery`, `CaseFlowDestinationStructureQuery`, `CaseFlowOriginDistributionQuery`, `CaseFlowTransportDistributionQuery`, `GeographicDestinationHospitalQuery` | `cache.statistics.projection_results` |
| Top lists per dimension, case counts, top indication groups and cases per hospital of the privacy gate (Insights overview and every other page that uses them, #2317) | `ProjectionTopEntityQuery`, `ProjectionTimeSeriesQuery::countCreatedInPeriod()`, `ProjectionTopIndicationGroupsQuery`, `CasesPerHospitalQuery` | `cache.statistics.projection_results` |
| Overview charts, top lists and top diagnoses (#3205) | `OverviewSliceQuery`, `OverviewTopEntitiesBatchQuery`, `ProjectionDiagnosisQuery` | `cache.statistics.projection_results` |
| Closed department assignments, also in the monthly report (#3205) | `ClosedDepartmentMetricsQuery`, `ClosedDepartmentSliceQuery` | `cache.statistics.projection_results` |
| Transport time profile and the cases per hospital of the data quality notice (#3205) | `TransportTimeProfileSliceQuery`, `DataQualityHospitalAllocationCountsQuery` | `cache.statistics.projection_results` |
| Data status of the hospitals behind a time series (#3205) | `ProjectionCachedHospitalDataSnapshotReader` | `cache.statistics.projection_results` |
| Cases per scope and hospital for the scope choice (`ScopeChoiceEligibility`, #581) | `ScopeCasesPerHospitalQuery` | `cache.statistics.projection_results` |

Rules:

- **Invalidation by key, not by event.** Every key contains the write version of `allocation_stats_projection`
  (`TableWriteVersion`, Shared): PostgreSQL's insert/update/delete counters of the table, committed and of the current
  transaction, its relfilenode (changes on `TRUNCATE`), the statistics reset time and the server start. Any write
  leads to new keys, whether it comes from an import, a cleanup, `app:statistics:rebuild-projection` or plain SQL, so
  a cached result never outlives the rows it was computed from. PostgreSQL may publish the counters of another
  connection's write a few seconds after its commit; for that long a page can still show the result before the write.
- **Parameters are given once.** `ProjectionResultCache::get()` takes the arguments of the computation, uses them as
  the key and passes them on: `$this->cache->get('name', $this->compute(...), [$period, $scope, $drawerFilter])`. Give
  the computation as a method, never as a closure that captures variables: a method cannot use a parameter that is
  missing in the key.
- **Other tables a query reads.** A query that also reads another table passes it to `ProjectionResultCache::get()`
  (`alsoReads`, #2346), and that table's write version becomes part of the key as well. Case Flow passes `hospital`
  (dispatch area, size, name and coordinates of the destination) and, for the origins, `dispatch_area`, so moving or
  renaming a hospital or renaming a dispatch area shows at once. The top lists pass the table of the ranked entity
  (for example `speciality`) and the indication groups pass `indication_normalized`, `indication_group` and their join
  table (#2317), so a renamed value or a changed group membership shows at once.
  Benchmarking, the self benchmark and the top diagnoses pass `indication_normalized` for the names of the indications.
  The overview top lists and the closed department rankings pass the tables of all their names, and the data status of
  the hospitals passes `import` (#3205).
- **Periods are keyed by their rows.** Statistic periods end at "now" to the second. Pass a period as
  `StatisticsPeriodBounds`, not as single dates or inside another object: the cache keys it by the `created_at` of its
  first and last projection row (two lookups on `idx_asp_created_at`), so a request a second later hits the same entry
  exactly when it selects the same rows.
- **What stays outside the cache.** Permission checks and the resolved hospital scope come before the cache and are
  part of the key. Privacy rules that depend on the viewer (`CatalogCoverageQuery::forHospital()` without View
  permission) and the current year are applied after it.
- **Warming the benchmarking page (#2327).** After every projection rebuild of an import and after
  `app:statistics:rebuild-projection`, `WarmBenchmarkingCache` (`async_priority_low`) runs `BenchmarkingCacheWarmer`.
  It builds the default view of `/statistics/benchmarking` ("my hospitals, last 12 months" against "hospital cohort,
  all time") for every user who may use the benchmarking scope, and the public default, through the same
  `BenchmarkPageReportBuilder` as the page, so the first visitor after an import finds the result. Other selections
  stay lazy. A run stops when the projection changes again (the next change queues its own run) and after 100 users.
- **Warming Case Flow (#2346).** The same two places queue `WarmCaseFlowCache` (`async_priority_low`).
  `CaseFlowCacheWarmer` builds the public view of `/statistics/case-flow` for the last 12 months and for all time
  through the page's criteria factory and dashboard service; its results do not depend on the viewer. Other scopes
  stay lazy. A write to `hospital` or `dispatch_area` also makes new Case Flow keys and is not warmed; the next
  visitor pays for it once.
- **Warming the overview, closed department assignments and transport time profile (#3205).** The same two places queue
  `WarmPublicViewsCache` (`async_priority_low`). `PublicViewsCacheWarmer` builds the public view of the three pages for
  the last 12 months and for all time through the factories of the pages, as a viewer without own hospitals. Such a
  viewer also needs the hospitals behind each cell. For the transport time profile it also reads the data status of the
  hospitals, which the temporal data coverage of the data quality rating needs (#3004). Other scopes stay lazy.
- **Warming after a deploy and at the start of a month (#3205).** The pools live in `var/cache`, which every deploy starts empty, so
  a corrected calculation shows at once. After the switch to the new release the deploy queues `RefreshStatisticsCaches`
  with `app:statistics:warm-caches --apply`, and the scheduler sends the same message on the first day of every month at 01:20,
  because the period "last 12 months" then starts one month later. Its handler queues
  `WarmBenchmarkingCache`, `WarmCaseFlowCache`, `WarmPublicViewsCache` and `WarmClosureVolumeBurdenCache`. Results that are still valid are only
  found. The closure results are cleared and computed again
  ([closure analytics](closure-analytics.md#expected-allocation-volume)). A restart of PostgreSQL also makes the results
  outdated and is not warmed; `app:statistics:warm-caches --apply` does it by hand.
- Entries of `cache.statistics.projection_results` expire after 90 days (#3205). That is longer than the usual time
  between two imports, so a result stays until the projection changes. Entries of `cache.allocation.catalog_coverage`
  expire after 24 hours. Every import makes the entries of all hospitals outdated, because the write version covers the
  whole table. Outdated entries are never read again, and the filesystem pools delete an expired entry only when it is
  read. `cache:pool:prune` runs on the first day of every month at 01:10 and deletes the expired entries of all pools.
- Raise the `KEY_VERSION` constant when the shape of a cached result changes. Manual clearing is not needed; it is possible with
  `php bin/console cache:pool:clear cache.statistics.projection_results cache.allocation.catalog_coverage`.

## Production and development operations

### Rebuild projection data

After imports or loading allocation fixtures:

```bash
php bin/console app:statistics:rebuild-projection           # preview: number of imports it would rebuild
php bin/console app:statistics:rebuild-projection --apply
```

Or rely on the async handler that calls `AllocationStatsProjectionRebuilder::rebuildForImport()` per import. When a hospital appears in the projection for the first time, the handler also refreshes overview materialized views.

Rebuilding the projection via the bulk command refreshes overview materialized views at the end. Per-import rebuilds refresh materialized views only when a new hospital enters the projection.

### Refresh materialized views (manual)

For repair or after unusual operations (e.g. direct SQL on the projection table):

```bash
# All registered groups (currently: overview)
php bin/console app:statistics:refresh-mviews --apply

# Overview group only
php bin/console app:statistics:refresh-mviews --overview --apply
```

Implementation: `MaterializedViewRefresher` (DBAL `Connection`). The console command uses **`REFRESH MATERIALIZED VIEW CONCURRENTLY`** by default (requires the unique indexes from the migration).

If views are missing after a fresh database, run Doctrine migrations first; the migration creates the views and runs an initial non-concurrent refresh.

### Install / repair views in test only

`OverviewMaterializedViewsInstaller::ensureInstalled()` recreates overview views when they are missing **only in `APP_ENV=test`**. In other environments it throws and directs you to migrations or `app:statistics:refresh-mviews --overview`.

## Why tests need special handling

### DAMA Doctrine Test Bundle (transaction rollback)

Tests use [DAMA Doctrine Test Bundle](https://github.com/dmaicher/doctrine-test-bundle) together with Foundry. Each test method runs inside a database transaction that is rolled back automatically when the test finishes. That replaces the previous per-test schema drop/recreate cycle and is the main reason the DB test suite runs much faster.

Implications for materialized views:

- **Schema reset** (drop + recreate + MV install) runs **once per PHPUnit process** when the first `#[ResetDatabase]` test class starts — not before every test method.
- **MV data** refreshed inside a test (via `RefreshesStatisticsMaterializedViewsTrait`) is rolled back with the test transaction; the view definitions persist.
- **MV refresh after projection rebuild** is required in tests that call `AllocationStatsProjectionRebuilder` directly without going through `RebuildAllocationStatsProjectionHandler`. Tests that use the handler for first-import scenarios get automatic refresh when a new hospital enters the projection.

Configuration: `config/packages/dama_doctrine_test_bundle.yaml`, PHPUnit extension in `phpunit.dist.xml`.

### Foundry `ResetDatabase` and PostgreSQL

Tests use [Zenstruck Foundry](https://github.com/zenstruck/foundry) with ORM reset mode **`migrate`** in `test` (`config/packages/zenstruck_foundry.yaml`). Without DAMA, Foundry would run before almost every test method:

```text
doctrine:database:drop --force
doctrine:database:create
doctrine:migrations:migrate
```

With DAMA enabled, Foundry's `DamaDatabaseResetter` performs that migration reset only **once per PHPUnit/ParaTest worker** at the start of the run; subsequent tests rely on transaction rollback.

Overview materialized views are created by migration `Version20260519125102`. The test-only `MaterializedViewAwareOrmResetter` calls `OverviewMaterializedViewsInstaller::ensureInstalled()` after the migrate reset as a safety net when migrations did not run the view DDL.

### Test-only reset decorator

Registered only when `APP_ENV=test` (`config/services/foundry_test.yaml`):

**`MaterializedViewAwareOrmResetter`** decorates `Zenstruck\Foundry\ORM\ResetDatabase\OrmResetter` (inner to Foundry's `DamaDatabaseResetter`, `decoration_priority: 20`) and wraps each migrate reset:

1. **Before reset** — `OverviewMaterializedViewsInstaller::resetInstallationState()` clears the in-memory “already installed” flag.

2. **Foundry reset** — inner resetter drops the database, recreates it, and runs migrations (DAMA disables static connections before this step). To drop the database, Foundry terminates every other backend, including a static connection DAMA opened for an earlier test class without `#[ResetDatabase]`.

3. **Drop stale connections** — `DamaStaticConnections::forgetAll()` clears DAMA's kept connections, so the next test opens a fresh one instead of reusing the terminated backend (#887; otherwise filtered runs fail with `terminating connection due to administrator command`). DAMA has no public API for this; the helper clears `StaticDriver::$connections` via reflection and throws if a DAMA upgrade removes that property. `tests/Shared/Integration/Doctrine/DamaStaticConnectionsTest` guards the behaviour.

4. **After reset** — `OverviewMaterializedViewsInstaller::ensureInstalled()` recreates the overview views if they are absent (normally already created by migrations).

This wiring does **not** run in `prod` or `dev`; it does not change runtime behavior outside tests.

### Refresh after test fixtures

Foundry creates allocations and rebuilds the projection in many integration tests. That updates `allocation_stats_projection` but leaves materialized views at their **previous snapshot** (often empty right after reset).

Symptoms in tests:

- `AllocationStatsProjectionScopeQuery` returns correct counts (reads the table).
- `StatisticsFilterFactory` downgrades `state` scope to `public` because `CountDistinctHospitalsForStateQuery` reads the view and sees `0` hospitals.

**Fix in tests:** refresh views after rebuilding projection data.

Use the shared trait:

```php
use App\Tests\Support\MaterializedView\RefreshesStatisticsMaterializedViewsTrait;

final class MyStatisticsTest extends KernelTestCase
{
    use RefreshesStatisticsMaterializedViewsTrait;

    public function testSomething(): void
    {
        // ... create data, rebuild projection ...
        $this->refreshStatisticsMaterializedViews();
        // ... assertions using MV-backed queries or filter factory ...
    }
}
```

The trait calls `MaterializedViewRefresher` with `concurrently: false` (plain `REFRESH MATERIALIZED VIEW`), which is appropriate for the isolated test database.

Tag every test class that refreshes or installs the overview views (through the trait, `RefreshesStatisticsFunctionalDataTrait::refreshOverviewMaterializedViews()`, `MaterializedViewRefresher` or `OverviewMaterializedViewsInstaller`) with `#[Group('materialized-view')]`. `make test SUITE=materialized-view` runs only this group, so an untagged test is left out of it. The attribute goes on the concrete test class; PHPUnit does not read it from a trait.

Alternatively:

```php
self::getContainer()
    ->get(OverviewMaterializedViewsInstaller::class)
    ->refreshIfInstalled();
```

## Component reference

| Component | Location | Notes |
|-----------|----------|--------|
| View registry | `StatisticsMaterializedViewGroups` | Groups and view names |
| Drop before reset | `StatisticsMaterializedViewDropper` | Test reset hook (DBAL) |
| Foundry decorator | `App\Tests\Support\Foundry\MaterializedViewAwareOrmResetter` | Test env only |
| DAMA connection reset | `App\Tests\Support\Foundry\DamaStaticConnections` | Called by the decorator after the reset (#887) |
| Install / refresh helper | `OverviewMaterializedViewsInstaller` | Test install + `refreshIfInstalled()` |
| Refresh service | `MaterializedViewRefresher` | Used by console command, handler, import cleanup, and test trait |
| Drift check | `MaterializedViewDriftQuery` (`MaterializedViewDriftReaderInterface`) | Compares one view with its definition; used by `OverviewMaterializedViews::driftedViews()` |
| Structural change detector | `ProjectionOverviewChangeDetector` | Decides when handler/cleanup should refresh overview MVs |
| Detector / refresher contracts | `ProjectionOverviewChangeDetectorInterface`, `MaterializedViewRefresherInterface` | Autowired into handler and import cleanup |
| Console command | `app:statistics:refresh-mviews` | Manual repair refresh |
| Projection rebuilder | `AllocationStatsProjectionRebuilder` | Does not refresh MVs by itself; use handler or bulk command |
| Test trait | `RefreshesStatisticsMaterializedViewsTrait` | `tests/Support/MaterializedView/` |
| Result cache | `ProjectionResultCache` | Aggregates cached until the projection changes (#1196) |
| Write version | `App\Shared\Infrastructure\Doctrine\TableWriteVersion` | Cache key part that changes with every write to a table |

## Related documentation

- [../../02-architecture/overview.md](../../02-architecture/overview.md) — controller and query overview
