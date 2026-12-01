# Materialized view test support

See the full guide: [docs/04-features/statistics/projection-and-materialized-views.md](../../../docs/04-features/statistics/projection-and-materialized-views.md).

When writing tests that depend on materialized views, use the `RefreshesStatisticsMaterializedViewsTrait` trait from this directory and tag the test class with `#[Group('materialized-view')]`, so `make test SUITE=materialized-view` runs it.
