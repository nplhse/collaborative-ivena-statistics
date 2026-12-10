# Raw data retention of imports

Source files of imports and their rejected rows are raw data: they hold the IVENA free text and the case number in
clear. The terms of use keep them for at most 12 months, counted from v1.0 (#1574). Processed allocations, closures
and the statistics stay until the hospital leaves ([hospital-data-removal.md](hospital-data-removal.md)).

## What the job does

The daily scheduler job `import_raw_data_retention` (04:45 Europe/Berlin, `async_priority_low`) takes every import
whose raw data is due and removes:

- the source file (`import.file_path`) and the reject file (`import.reject_file_path`);
- the rejected rows (`import_reject`).

An import is due once the **later** of its upload (`import.created_at`) and the v1.0 release date
(`counted_from`) lies more than `months` months back. Imports with a pending or running run wait for the next day; a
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
rows; the run log shows `imports`, `files_deleted`, `reject_rows_deleted` and `retention_months`, or the skip reason.

## Switch and settings

| Setting | Default | Meaning |
|---|---|---|
| `IMPORT_RAW_DATA_RETENTION_ENABLED` | `false` | Switch of the job. Off until the release candidate; set it to `false` again to stop it at any time. While off, the job only records `skip_reason: disabled` |
| `IMPORT_RAW_DATA_RETENTION_FROM` | empty | Release date of v1.0 (`Y-m-d`). Without it nothing is removed (`skip_reason: no_start_date`) |
| `app.import.raw_data_retention.months` | `12` | Months raw data is kept (`config/packages/app.yaml`) |

Before v1.0 is 12 months old the job records `skip_reason: not_due`; without due imports, `nothing_due`.

## Turning it on

1. Set `IMPORT_RAW_DATA_RETENTION_FROM` to the v1.0 release date and `IMPORT_RAW_DATA_RETENTION_ENABLED=true`.
2. Make sure the regular backup ran: removed files and rows cannot be restored from the application.
3. The next run at 04:45 starts; follow it under the scheduler job runs (`import_raw_data_retention`).
