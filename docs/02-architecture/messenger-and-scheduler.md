# Messenger and scheduler

Symfony Messenger handles async domain work. The Symfony Scheduler dispatches recurring jobs into the same worker.

Related: [../05-operations/messenger-workers.md](../05-operations/messenger-workers.md), [decisions/003-doctrine-messenger-transport.md](decisions/003-doctrine-messenger-transport.md)

## Transports

Configured in `config/packages/messenger.yaml`:

| Transport | Purpose |
|-----------|---------|
| `async_priority_high` | Import processing |
| `async_priority_low` | Statistics rebuild, My Hospitals cache warming, KPI aggregation, analytics aggregation, notification retention and reconciliation, storage measurement |
| `async_mail` | Transactional and bulk mail (rate-limited) |
| `scheduler_default` | Symfony Scheduler messages |
| `failed` | Failed message store |

Default DSN: `doctrine://default?auto_setup=0` (PostgreSQL `messenger_messages` table).

### Other transports

Doctrine is the only supported transport ([ADR 061](decisions/061-application-installations-and-plugins.md)). `MessengerQueueAccess` checks whether `MESSENGER_TRANSPORT_DSN` points to the table `messenger_messages` of the default connection. If it does not, the application cannot see waiting or running work (#3501):

- Three operations are refused: the restore of a backup, `app:reference:import --mode=replace` and `app:dev:reset-operational-data`. There is no option to skip this check.
- The health checks `messenger_backlog` and `messenger_stalled` are `degraded` with the value `unknown: the queues cannot be read`.
- The admin dashboard and the Messenger page show the queues as unknown. The hourly job `messenger_queue_sample` ends as skipped and stores no sample.
- `app:check:environment` shows a warning.

The failure queue is not affected: the transport `failed` always uses the database.

Limit: only the variable is checked. A transport that is changed directly in `config/packages/messenger.yaml` is not recognised.

## Message routing (examples)

| Message | Transport |
|---------|-----------|
| `ImportAllocationsMessage` | `async_priority_high` |
| `ImportClosuresMessage` | `async_priority_high` |
| `DeleteImportsMessage` (bulk deletion from the import list) | `async_priority_low` |
| `RebuildAllocationStatsProjection` | `async_priority_low` |
| `WarmHospitalDataSnapshot` (My Hospitals cache, one hospital; see [my-hospitals.md](../04-features/allocation/my-hospitals.md#cache)) | `async_priority_low` |
| `RefreshStatisticsCaches` (queues the four `Warm…` messages below, after a deploy and at the start of a month; see [projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)) | `async_priority_low` |
| `WarmClosureVolumeBurdenCache` (closure volume burden cache after a volume rebuild; see [closure-analytics.md](../04-features/statistics/closure-analytics.md#expected-allocation-volume)) | `async_priority_low` |
| `WarmBenchmarkingCache` (benchmarking report cache for the default view after the projection changed; see [projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)) | `async_priority_low` |
| `WarmCaseFlowCache` (Case Flow result cache for the public view after the projection changed; see [projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)) | `async_priority_low` |
| `WarmPublicViewsCache` (result cache of the public overview, closed department assignments and transport time profile after the projection changed; see [projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)) | `async_priority_low` |
| `GenerateDailyKpisMessage` | `async_priority_low` |
| `SendMonthlySubmissionRemindersMessage` | `async_priority_low` |
| `AggregateDailyAnalyticsMessage` | `async_priority_low` |
| `CleanUpNotificationsMessage` | `async_priority_low` |
| `ReconcileNotificationsMessage` | `async_priority_low` |
| `DeliverNotificationMessage` | `async_priority_low` |
| `SampleMessengerQueuesMessage`, `CleanUpMonitoringMessage` | `async_priority_low` |
| `DeleteExpiredEncounterSourceFilesMessage` | `async_priority_low` |
| `SendEmailMessage` (prod) | `async_mail` |

In `dev`, mail is synchronous. In `test`, most messages use `sync`.

## Scheduler

`DefaultScheduleProvider` (`src/Shared/Infrastructure/Scheduler/DefaultScheduleProvider.php`) collects jobs from `ScheduleContributionInterface` implementations:

| Schedule | Message |
|----------|---------|
| `0 */6 * * *` (every 6 hours) | `GenerateDailyKpisMessage` |
| `0 8 * * *` (daily 08:00 Europe/Berlin) | `SendMonthlySubmissionRemindersMessage` |
| `10 1 1 * *` (first day of the month 01:10 Europe/Berlin) | `RunCommandMessage` with `cache:pool:prune` (deletes expired cache entries, #3205) |
| `20 1 1 * *` (first day of the month 01:20 Europe/Berlin) | `RefreshStatisticsCaches` (warms the default statistics views, #3205) |
| `15 2 * * *` (daily 02:15 Europe/Berlin) | `AggregateDailyAnalyticsMessage` |
| `45 2 * * *` (daily 02:45 Europe/Berlin) | `CleanUpNotificationsMessage` |
| `17 * * * *` (hourly) | `ReconcileNotificationsMessage` |
| `30 3 * * *` (daily 03:30 Europe/Berlin) | `MeasureStorageMessage` (ADR 017) |
| `5 * * * *` (hourly) | `SampleMessengerQueuesMessage` (queue backlog sample, ADR 019) |
| `50 3 * * *` (daily 03:50 Europe/Berlin) | `CleanUpMonitoringMessage` (monitoring retention, ADR 019) |
| `10 3 * * *` (daily 03:10 Europe/Berlin) | `DeleteExpiredEncounterSourceFilesMessage` (encounter upload file retention, ADR 026) |
| `0 8 * * 1` (Mondays 08:00 Europe/Berlin) | `SendFeedbackQuarantineSummaryMessage` (weekly feedback quarantine summary) |
| `10 4 * * *` (daily 04:10 Europe/Berlin) | `PurgeQuarantinedFeedbackMessage` (feedback quarantine retention) |
| `50 5 * * *` (daily 05:50 Europe/Berlin) | `DeleteUnusedReferringTermsMessage` (open referring terms without an allocation, #3279) |
| `40 * * * *` (hourly, Europe/Berlin) | `RebuildClosureVolumeProjection` with `waitForLock: false` (closure volume rebuild, skipped while another rebuild holds the lock) |

The scheduler requires a running worker consuming `scheduler_default`. Locally: `make consume`.

Scheduled messages follow their Messenger routing (`scheduler.use_messenger_routing: true` in
`config/packages/scheduler.yaml`, #2578): the scheduler worker sends a job with a route on to that transport, in practice
`async_priority_low`, where it is handled with retries and the `failed` transport like any other message. A job without a
route (for example `SchedulerHeartbeatMessage` or `WatchHealthMessage`) is still handled in the scheduler worker. `JobRunMiddleware` records a
forwarded job once, in the worker that handles it, with the trigger `scheduler`.

### Scheduler state

The schedule is stateful: a checkpoint records the last time the scheduler ran. It is stored in the table `scheduler_state` through the cache adapter `app.scheduler.state_cache` (`config/services.yaml`, #1833), not in `var/cache`. So `cache:clear` and deploys, where each release has its own `var/cache`, keep it.

The adapter is a plain service on purpose, not a framework cache pool. That way `cache.global_clearer` and `cache:pool:clear --all` do not empty it. Its namespace is fixed (`scheduler`), while a pool namespace would contain the release path. DoctrineBundle adds the table to the schema, so `doctrine:schema:validate` knows it.

After a gap, for example a stopped worker or a deploy, `processOnlyLastMissedRun(true)` runs each job **once**, for its last missed occurrence; earlier occurrences are skipped. Without a checkpoint, for example on an empty table after the first deploy with #1833, the scheduler starts from "now" and catches up on nothing. Test: `tests/Shared/Integration/Scheduler/SchedulerCheckpointTest.php`.

Details: [../04-features/kpi/kpi-aggregation.md](../04-features/kpi/kpi-aggregation.md), [../04-features/analytics/aggregation-and-retention.md](../04-features/analytics/aggregation-and-retention.md), [../04-features/feedback/README.md](../04-features/feedback/README.md), [../04-features/statistics/closure-architecture.md](../04-features/statistics/closure-architecture.md)

## Local development

```bash
make consume
```

This runs `messenger:consume async_priority_high async_priority_low async_mail scheduler_default` with verbose output.

## Production

A systemd user service must consume all four transports (`async_priority_high`, `async_priority_low`, `async_mail`, `scheduler_default`). See [../05-operations/messenger-workers.md](../05-operations/messenger-workers.md).

Deployer restarts the worker after each deploy via `messenger:restart`.
