# Messenger monitoring

How to see whether background processing works: the admin Messenger page, the run log of scheduler jobs, the health checks and the retention of the monitoring data ([ADR 019](../02-architecture/decisions/019-messenger-monitoring.md)).

Related: [messenger-workers.md](messenger-workers.md), [health-check.md](health-check.md), [observability-sentry.md](observability-sentry.md#background-job-runs), [../02-architecture/messenger-and-scheduler.md](../02-architecture/messenger-and-scheduler.md)

## Three levels

| Level | Question | Where to look |
|-------|----------|---------------|
| Messenger | Is message handling working? (all messages, counted per hour) | **Admin → System → Monitoring → Messenger** (`/admin/operations/messenger`) |
| Job | Did the job run, how long, with what result? | **Admin → System → Monitoring → Job runs** (`/admin/job-run`) |
| Domain | What happened to the import, the notification, the reminder? | Import list, notification deliveries, **Monthly reminders** |

Sentry stays the place for exceptions and traces. No level stores message payloads.

## Messenger page

Choose 24 hours (default), 7 days or 30 days. The queues always show their current state, or "Unknown" when they cannot be read ([other transports](../02-architecture/messenger-and-scheduler.md#other-transports)).

- **KPIs:**
  - handled messages, and how many only after a retry
  - failed for good, with the success rate `handled / (handled + failed)`
  - retries, with the retry rate `retried / attempts`
  - average and longest duration, and the highest peak memory
  - messages pending now, and those waiting for a retry
  - last activity, and the size of the failure queue (links to **Failed messages**)
- **History:** handled, retried and failed messages as bars; average duration and the queue backlog as lines. One point per hour, per day for 30 days. Gaps in the backlog line mean no queue sample was taken: the scheduler or the worker did not run, or the queues cannot be read.
- **Transports:** per transport, pending messages, messages waiting for a retry, the oldest pending message and the counters of the period. `scheduler_default` has no queue ("No queue to measure"); whether its jobs run shows in the job runs.
- **Message types:** attempts, success and retry rate, duration, highest peak memory and last activity per message class.
- **Recent failures:** failed attempts grouped by message type and exception class: how many were retried, how many given up. Details are in Sentry and, for messages given up, in the failure queue.

### What is counted

- Every handling attempt of a worker counts once: `WorkerMessageReceivedEvent` to `WorkerMessageHandledEvent` or `WorkerMessageFailedEvent`.
- A failure that Messenger retries counts as a **retry**, not as failed. **Failed** means no retry follows: the message went to the failure queue or was dropped.
- Messages handled synchronously (`sync://`; in `dev` mail and notification delivery) are not counted.
- **Peak memory** (`memory_peak_bytes_max`, in bytes): the highest peak memory of the worker process during one handling attempt, from `WorkerMessageReceivedEvent` to the handled or failed event (#2702). The subscriber resets the PHP peak (`memory_reset_peak_usage()`) when the worker receives the message and reads `memory_get_peak_usage(true)` when the attempt ends. A row keeps the highest value of its attempts; the daily roll-up keeps the highest value of the day. Rows written before #2702 have `0`, and the page shows "–" for them. For scheduler jobs `JobRunMiddleware` resets the peak again right before the handler, so `job_run.peak_memory_bytes` covers the handler only. For these jobs the value in `messenger_metric` also starts at that reset: it includes the handler, but not the short time between the received event and the middleware.
- **Tables:**
  - `messenger_metric`: one row per hour, message class and transport
  - `messenger_failure`: one row per failed attempt, with the exception class but without the message
  - `messenger_queue_sample`: the hourly backlog sample
- A failed write is logged as `messenger_metric.record_failed` and never fails or retries the message.

## Following one run by its correlation id

One background run often has several steps: the import, then the statistics projection, cache warming and notifications. All Messenger messages of one run share a **correlation id** (#2701), so the steps can be found together in the logs and in Sentry.

- **Where the id comes from:** `messenger.identity_stamps: true` in `config/packages/messenger.yaml`. Symfony's `FlowContextMiddleware` gives every message a `MessageIdStamp` (a UUID v7). A message dispatched outside of message handling, for example by an upload, a console command or the scheduler, starts a flow: its `CorrelationStamp` is its own message id. A message dispatched while a worker handles another message inherits the `CorrelationStamp` of that message and gets a `CausationStamp` with that message's id.
- **Batches:** the console requeue (`app:import:requeue-all`) and the bulk reprocessing in the import list give all messages of one batch the correlation id `import-batch-<id>`, where `<id>` is the `import_batch_run.id`. The single "Reprocess import" action and `app:import:start` start a flow of their own.
- **Logs:** while a worker handles a message, [`MessengerCorrelationContext`](../../src/Shared/Infrastructure/Monitoring/Messenger/MessengerCorrelationContext.php) adds `correlation_id` to the `extra` of every log record. In the JSON logs on stderr it is `"extra":{"correlation_id":"…"}`; in Sentry logs it is the attribute `correlation_id`.
- **Sentry:** the same class sets the scope tag `messenger.correlation_id` while the message is handled. Error events of the worker carry it, and so do the job transactions that end while the message is handled (`import_run`, the closure rebuild and the allocation projection rebuild). `SentryJobRunFilter` keeps both keys for every job, in addition to the job's own allowlist. Search for `messenger.correlation_id:import-batch-12` or for the UUID.
- **Job runs:** a `job_run` row started while a worker handles a message keeps that message's correlation id in `job_run.correlation_id`. This covers the scheduler jobs recorded by `JobRunMiddleware` and the jobs with their own telemetry (imports, closure rebuild, allocation projection rebuild). To get from a Sentry tag to all job runs of the flow, filter **Admin → System → Monitoring → Job runs** by the correlation id (exact match); the detail page of a run shows it. Runs started outside of a worker (console commands, synchronous handling) and rows from before #2701 have none. The column is deleted with its row under the job run retention.
- **Failure queue:** a message in the failure queue keeps its stamps, and `php bin/console messenger:failed:show <id> -vv` shows them. A message retried from there keeps its correlation id.

Limits:

- **Merged work:** a message that stands for several triggers carries the id of the first trigger only. Example: the closure rebuild coalesces the requests of several imports into one `RebuildClosureVolumeProjection` run.
- **Only in the worker:** log lines of the web request or the console command that dispatches a message have no `correlation_id`. Messages that a web request or a console command handles synchronously (`sync://`, in `dev` mail and notification delivery) are not tagged either.
- **Messages queued before the deploy** have no correlation id; the worker gives them a new one when it receives them.

Besides `job_run.correlation_id`, nothing new is stored in the database. The ids also travel inside the queued messages (`messenger_messages`) and the failure queue, like the other stamps. The correlation id is a random value or the batch run id; it holds no hospital ids and no message content.

## Scheduler jobs in the run log

Every scheduler job writes a `job_run` row, with the trigger `scheduler`. Jobs with their own telemetry (imports, projection rebuilds, closure rebuild) are described in [observability-sentry.md](observability-sentry.md#background-job-runs). All other scheduler jobs are recorded by `JobRunMiddleware`, once, in the worker that handles them: a job with a Messenger route runs on that transport, not in the scheduler worker (#2578).

| Job | Message | Schedule | `overdue_after_minutes` | Counters (`metrics`) |
|-----|---------|----------|-------------------------|----------------------|
| `kpi_daily` | `GenerateDailyKpisMessage` | every 6 h | 420 | `days_processed`, `days_with_data`, `rows` |
| `monthly_reminder` | `SendMonthlySubmissionRemindersMessage` | daily 08:00 | 1500 | `hospitals`, `queued`, `skipped`, `skipped_<reason>` |
| `analytics_aggregation` | `AggregateDailyAnalyticsMessage` | daily 02:15 | 1500 | `days_processed`, `raw_requests`, `aggregate_rows`, `raw_rows_deleted`, `months_counted` (#2695; `raw_events` only in runs before #989) |
| `notification_cleanup` | `CleanUpNotificationsMessage` | daily 02:45 | 1500 | `deleted_notifications`, `deleted_deduplication_keys`, `corrected_recipients` |
| `notification_reconcile` | `ReconcileNotificationsMessage` | hourly :17 | 120 | `published`, `deliveries_resumed` |
| `storage_measurement` | `MeasureStorageMessage` | daily 03:30 | 1500 | `level`, `failures` |
| `feedback_quarantine_summary` | `SendFeedbackQuarantineSummaryMessage` | Mondays 08:00 | 10140 | `reported`; `skip_reason: nothing_to_report` without new quarantined feedback |
| `feedback_quarantine_purge` | `PurgeQuarantinedFeedbackMessage` | daily 04:10 | 1500 | `deleted` |
| `research_data_request_deadlines` | `EvaluateDataRequestDeadlinesMessage` | every 15 min | 60 | `rounds_closed`, `revisions_expired`, `skipped`, `reminders_due`; `skip_reason: nothing_due` ([data extract requests](../04-features/research/README.md#voting-rounds)) |
| `research_export_cleanup` | `CleanUpDataExportsMessage` | daily 04:50 | 1500 | `releases_expired`, `exports_expired`, `files_removed`; `skip_reason: nothing_due` ([data extract requests](../04-features/research/README.md#release-and-export-run)) |
| `messenger_queue_sample` | `SampleMessengerQueuesMessage` | hourly :05 | 120 | `pending`, `waiting`, `failed`, `oldest_pending_age_seconds` |
| `audit_connection_data_retention` | `EraseExpiredAuditConnectionDataMessage` | daily 04:35 | 1500 | `entries_cleared`, `retention_days` ([audit log](audit-log.md#access-and-sensitive-data)) |
| `monitoring_retention` | `CleanUpMonitoringMessage` | daily 03:50 | 1500 | `folded_daily_rows`, `deleted_hourly_rows`, `deleted_failures`, `deleted_queue_samples`, `deleted_job_runs` |
| `encounter_source_file_retention` | `DeleteExpiredEncounterSourceFilesMessage` | daily 03:10 | 1500 | `deleted_files`, `missing_files`, `failed_deletions`, `retention_days` ([encounter README](../04-features/encounter/README.md#upload-file-retention)) |
| `encounter_cleanup` | `CleanUpEncountersMessage` | daily 03:30 | 1500 | `hospitals`, `removed`, `removed_with_assignment`, `skipped_hospitals` ([encounter README](../04-features/encounter/README.md#import)) |
| `import_cycle_check` | `CheckImportCyclesMessage` | daily 06:15 | 1500 | `hospitals_checked`, `hospitals_overdue` ([upload cycle check](../04-features/import/import-pipeline.md#upload-cycle-check)) |
| `import_raw_data_retention` | `DeleteExpiredImportRawDataMessage` | daily 04:45 | 1500 | `imports`, `files_deleted`, `reject_rows_deleted`, `retention_period`; `skip_reason` (`disabled`, `nothing_due`) ([raw data retention](import-raw-data-retention.md)) |
| `import_pending_upload_purge` | `PurgePendingImportUploadsMessage` | hourly :25 | 120 | `deleted_files` ([import pipeline](../04-features/import/import-pipeline.md#background-upload)) |
| `media_integrity_check` | `CheckMediaIntegrityMessage` | daily 05:10 | 1500 | `skip_reason` (`maintenance_running`), `files`, `hashed`, `missing`, `damaged`, `orphans_deleted`, `orphans_kept`, `leftovers_deleted`, `unexpected` ([media storage](../04-features/content/media-storage.md)) |
| `reaction_cleanup` | `CleanUpReactionsMessage` | daily 05:40 | 1500 | `reactions_deleted` ([reactions](../04-features/content/reactions.md#cleanup)) |
| `referring_term_cleanup` | `DeleteUnusedReferringTermsMessage` | daily 05:50 | 1500 | `terms_deleted` ([free-text extraction](../04-features/allocation/free-text-extraction.md#cleanup-of-referring-terms)) |
| `page_statistics_refresh` | `RefreshPageStatisticsMessage` | Saturdays 05:15 | 10140 | `views`, `results_shown`, `results_hidden`, `failures` ([statistics on pages](../04-features/content/page-translations.md#statistics-on-pages)) |
| `login_failure_aggregation` | `AggregateLoginFailuresMessage` | daily 02:25 | 1500 | `days_processed`, `failures`, `flagged_days`, `events_deleted`, `daily_rows_deleted` ([failed sign-in counters](../04-features/user/authentication.md#failed-sign-in-counters)) |
| `statistics_cache_refresh` | `RefreshStatisticsCaches` | first day of the month 01:20 | 44760 | none; the run only queues the warming ([result cache](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)) |
| `statistics_mv_consistency` | `CheckOverviewMaterializedViews` | daily 04:20 | 1500 | `views_drifted` ([daily consistency check](../04-features/statistics/projection-and-materialized-views.md#daily-consistency-check)) |

Times are Europe/Berlin.

- **`skipped`:** the job ran but had nothing to do. `skip_reason: already_running` means another run held the lock. For `monthly_reminder`, `skip_reason: not_due` means it was not the first working day; this row appears every day and proves that scheduler and worker run.
- **`closure_rebuild`:** it runs hourly but writes a row only when there is work, so it has no `overdue_after_minutes`.
- **Stuck rows:** a row that stays `running` belongs to a worker that died. The health check looks at finished runs only, so the job shows up as overdue.

Last run of every scheduler job:

```sql
SELECT DISTINCT ON (job) job, status, finished_at, duration_ms, metrics
FROM job_run
WHERE finished_at IS NOT NULL
ORDER BY job, finished_at DESC;
```

## Health checks

Four checks add to Application Health ([health-check.md](health-check.md#messenger-and-scheduler-checks)): `messenger_backlog`, `messenger_stalled`, `messenger_retries` and `scheduled_jobs`. None is public, but each counts towards the status of `/health`. The admin dashboard shows them with their severity and links them here or to the job runs.

Beside the storage card, the dashboard has a compact Messenger card. Its status is the worst of the four Messenger checks (`messenger_failed`, `messenger_backlog`, `messenger_stalled`, `messenger_retries`) from the same report as the health banner, so the two never disagree. It also shows the messages ready to be handled per queue (`high`, `low`, `mail`; same numbers as the transport table on this page), the failure queue with a link to it, and when the oldest ready message was created. It links to this page (#1322).

## Retention

The daily job `monitoring_retention` keeps the tables bounded:

| Data | Kept |
|------|------|
| Hourly rows of `messenger_metric` | 90 days, then folded into daily rows (whole UTC days), which are kept |
| `messenger_failure` | 30 days |
| `messenger_queue_sample` | 90 days |
| `job_run`, `succeeded` or `skipped` without an exceeded threshold | 180 days |
| every other `job_run` row | 730 days |

## Configuration

`config/packages/app.yaml`:

```yaml
app:
    job_runs:
        kpi_daily:
            overdue_after_minutes: 420   # expected interval of a scheduler job
    job_runs_retention:
        routine_days: 180
        other_days: 730
    messenger_monitoring:
        retention:
            hourly_days: 90        # at least 31: the 30-day view reads hourly rows
            failure_days: 30
            queue_sample_days: 90  # at least 31
        health:
            backlog_warning_minutes: 30
            backlog_critical_minutes: 120
            stalled_after_minutes: 15
            retry_rate_warning_percent: 10
            retry_min_attempts: 20
```

The values shown are the defaults.

## Runbooks

### `messenger_stalled` or `messenger_backlog`

1. Check the worker:
   ```bash
   systemctl --user status messenger
   journalctl --user -u messenger -n 200
   ```
2. Restart it if it is not running or keeps crashing on start (see [messenger-workers.md](messenger-workers.md)):
   ```bash
   systemctl --user restart messenger
   ```
3. Watch the queue drain on the Messenger page (pending, last activity) or with `php bin/console messenger:stats`.
4. If the worker runs but one queue stays behind, look at the oldest message's type on the page and at its runs in the job run list. A single long job (for example a large import) delays everything behind it on the same queue.

### `messenger_retries`

Open **Recent failures** on the Messenger page: the exception class shows the cause. Temporary causes (database deadlocks, SMTP rate limits) usually resolve themselves. Repeating exceptions of one message type need a fix; the Sentry issue holds the details.

### `scheduled_jobs`

- **Overdue:** check that the worker consumes `scheduler_default` (it is part of the systemd unit). Then look at the job's last runs in the job run list (filter by job). Once the worker runs again, each job catches up once on its last missed run. Cache clears and deploys keep this, because the scheduler checkpoint is in the database ([scheduler state](../02-architecture/messenger-and-scheduler.md#scheduler-state)).
- **Last run failed:** open the run's detail page. The error class and message are stored locally; the Sentry issue has the trace. The job runs again at its next schedule; a successful run clears the state.
