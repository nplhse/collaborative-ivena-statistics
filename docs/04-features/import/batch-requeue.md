# Batch import requeue

Re-dispatch allocation import jobs for all existing imports (or a filtered subset)
via Symfony Messenger. The command only queues jobs; actual CSV processing happens
asynchronously in `ImportAllocationsMessageHandler` (or synchronously in `test` env).

Each dispatch uses the import creator (`Import.createdBy`) as the audit user and registers a new [import run](import-runs.md). An unfinished earlier run of the same import becomes `superseded`.
An operator runs these commands, so their runs need no import permission; the creator only has to exist (#2545, [import-runs.md](import-runs.md#who-may-process-a-run)).
`app:import:requeue-all` dispatches allocation jobs only. A closure import in that batch is marked dispatch-failed. Requeue it with `app:import:start`.

## Prerequisites

- In production: Messenger worker consuming `async_priority_high`

## Commands

### Single import

```bash
php bin/console app:import:start 42
```

`app:import:start` loads the import and dispatches the workflow for its type (`Allocation` or `Closure`).

Both commands accept `--notify-user=<user id>`. The user is stored as the run initiator; without the option, the run has no initiator. A value that is no ID, or an ID without user, exits with `2`.

Exit codes: `0` = dispatched, `1` = import/creator not found, missing type, or dispatch error, `2` = invalid arguments.

### Batch requeue

Without `--apply` the command only lists the imports it would dispatch (no DB checkpoints, no messages).
Imports that would fail before reading a row are listed as `would_skip: <reason code>`: no hospital (`missing_hospital`), no or an invalid file path (`missing_file_path`, `invalid_file_path`) or a missing source file (`file_not_found`). With `--apply` they are not queued: their batch item gets the status `skipped` with the reason, the import keeps its status, and the summary counts them under *Skipped*. A skipped item does not change the exit code.

```bash
php bin/console app:import:requeue-all
php bin/console app:import:requeue-all --apply
```

Filtered runs (`--import` is repeatable and also takes a comma-separated list):

```bash
php bin/console app:import:requeue-all --from-id=10 --limit=5 --apply
php bin/console app:import:requeue-all --import=42 --apply
php bin/console app:import:requeue-all --import=42,43,44 --apply
```

Resume after interruption (OOM, SIGTERM, server restart):

```bash
php bin/console app:import:requeue-all --resume --apply
php bin/console app:import:requeue-all --run-id=3 --apply
```

### Exit codes (`app:import:requeue-all`)

| Code | Meaning |
|------|---------|
| `0` | All planned imports dispatched |
| `1` | At least one dispatch failed; run finished cleanly |
| `2` | Critical: signal interrupt, max retries exceeded, invalid options |

### Automatic restart loop

Use the wrapper script to retry on exit `1` until all imports are queued. It runs the command with `--resume --apply`.
Exit `2` stops the loop (e.g. permanent dispatch failure or max retries):

```bash
export MAX_RETRIES_PER_IMPORT=3
./bin/requeue-all-until-done
```

## Checkpoints

Progress is stored in `import_batch_run` and `import_batch_run_item`:

- Before each dispatch: item status `running` (persisted)
- After success: `queued`, set in the same transaction that registers the item's run (`import_run_id`)
- On dispatch error: `dispatch_failed` (batch continues)
- On SIGINT/SIGTERM the batch stops after the current item and becomes `interrupted`; `--resume` continues with the next import. (Items of earlier batches may still carry the item status `interrupted`.)
- When the item's run ends: `completed`, `partial` or `failed`, mirroring the run. Only the run an item references updates it.
- When a newer run is registered for the import before this item's run finished: `superseded`

Item status `queued` means the message was handed to Messenger, not that the CSV import finished.

## Completion and summary

When every item is dispatched, the batch gets the status `finished` and `dispatch_closed_at`. Processing goes on in the worker. As soon as no item is `pending`, `running`, `queued` or `interrupted` any more, the batch gets `processing_finished_at` and the user given with `--notify-user` (or the user who started a [bulk reprocess](bulk-actions.md)) receives one summary: `import.batch_finished` when nothing failed, otherwise `import.batch_failed` (high priority). It counts completed, partial, failed (including `dispatch_failed` and `skipped`) and superseded items and links to the import list filtered to the batch (`/import?batch=<id>`); the admin area still shows the batch under *Import batch runs*. Runs of a batch send no notification of their own.

- The check locks the batch row and runs in the transaction that ends an item's run (or registers a newer run for its import), and once more when the dispatch phase closes. The summary is published in that transaction (ADR 016).
- Batches that are `interrupted` or `failed` (max retries) do not close their dispatch phase and get no summary until a resumed run finishes them.
- The hourly notification reconciliation completes batches that were closed but never completed and publishes lost summaries of the last 24 hours again.
- Batches finished before this feature were marked as processed by the migration; nobody gets a summary for them.

Bulk reprocess batches from the import list (`options.source = ui`) close their dispatch phase right away and are never continued by `--resume`.

## Reimport cleanup

When an import is processed again (`runCount > 0`), or a run is redelivered after a retryable error, `ImportAllocationsMessageHandler` deletes all data from the previous attempt before reading the CSV again:

- `allocation_stats_projection` rows for that import
- `import_reject` rows and the reject CSV file on disk
- `allocation` and `mci_case` rows for that import
- `assessment` records that were linked to those allocations (IDs collected before allocations are removed)
- rows other contexts stored for the import (`ImportDataRemoverInterface`, for example the encounters it created
  and the encounter links of its allocations), after the rerun participants (`ImportRerunParticipantInterface`)
  kept what they restore after the run

> **Hospitals with encounter data:** before the previous run's data is removed, the
> [rerun participants](../../02-architecture/extension-points.md#import-rerun-participants) keep what they need. The
> ED visit plugin keeps the manual IVENA link decisions (confirmed, rejected) and the match validation items of the
> import's allocations and restores them after the next successful run for the new allocation with the same key
> (hospital, IVENA case id hash, event data); the matcher recreates the automatic links
> ([ADR 050](../../02-architecture/decisions/050-carry-over-of-match-decisions-on-reprocess.md),
> [encounter README](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching-runs.md#carry-over-on-reprocess)). Decisions of allocations whose key changed
> are dropped; the import page shows how many were restored, dropped or ambiguous to people who may review the
> hospital's matches. Deleting an import still removes everything.

The `import` record and source CSV file are kept; only import-scoped result data is removed. Shared reference data (specialities, departments, indication catalog entries, etc.) is not deleted.

## Related

- Handler: `src/Import/Application/MessageHandler/ImportAllocationsMessageHandler.php`
- Messenger routing: `config/packages/messenger.yaml`
