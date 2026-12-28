# Raw data retention of imports

Source files of imports and their rejected rows are raw data: they hold the IVENA free text and the case number in
clear. From v1.0 on, the terms of use keep them for at most 12 months (#1574). Processed allocations, closures
and the statistics stay until the hospital leaves ([hospital-data-removal.md](hospital-data-removal.md)).

## What the job does

The daily scheduler job `import_raw_data_retention` (04:45 Europe/Berlin, `async_priority_low`) takes every import
whose raw data is due and removes:

- the source file (`import.file_path`) and the reject file (`import.reject_file_path`); a source file that an import
  with raw data still uses stays until the last of them is removed
  ([shared source files](../04-features/import/import-pipeline.md#shared-source-files));
- the rejected rows (`import_reject`).

An import is due once its upload (`import.created_at`) lies further back than `retention_period`. Imports with a pending or running run wait for the next day; a
pass takes at most 200 imports, so a long backlog is cleared over several days.

What stays:

- the import with its name, period, row counts and runs; `import.raw_data_removed_at` records when its raw data went;
- its allocations, closures, statistics and KPIs;
- the import quality page: before the rejected rows are deleted, their classified reasons are stored with the import
  as counts (`import.reject_reason_counts`: rows per field and reason, and per value as the page shows it, free text
  masked), so the page shows the same numbers for old imports.

After the removal the source file can no longer be downloaded and the import can no longer be processed again; the
import detail page says when and why. Encounter upload files have their own 30-day deletion
([encounter README](../04-features/encounter/README.md#upload-file-retention)); their imports' rejected rows follow
this job too.

The pass records audit intent `import.raw_data.retention_deleted` with the number of imports, files and rejected
rows; the run log shows `imports`, `files_deleted`, `reject_rows_deleted` and `retention_period`, or the skip reason.

## Settings

Both live in `config/packages/app.yaml` under `app.import.raw_data_retention`:

| Setting | Default | Meaning |
|---|---|---|
| `auto_purge` | `false` | Lets the job delete. Off until v1.0; while off, the job only records `skip_reason: disabled` |
| `retention_period` | `12M` | How long raw data is kept after the upload: a number and `D` (days), `W` (weeks), `M` (months) or `Y` (years), for example `90D` or `1Y`. Another value fails when the cache is built |

Without due imports the job records `skip_reason: nothing_due`.

## Turning it on

1. With v1.0, set `app.import.raw_data_retention.auto_purge: true` and deploy; `false` turns the job off again.
   The first run removes the raw data of every import uploaded longer ago than `retention_period`.
2. Make sure the regular backup ran: removed files and rows cannot be restored from the application.
3. From then on the run at 04:45 removes what is due; follow it under the scheduler job runs
   (`import_raw_data_retention`).
