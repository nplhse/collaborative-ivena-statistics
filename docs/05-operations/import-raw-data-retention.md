# Raw data retention of imports

Source files of imports and their rejected rows are raw data: they hold the IVENA free text and the case number in
clear. The terms of use keep them for at most 12 months, counted from v1.0 (#1574). Processed allocations, closures
and the statistics stay until the hospital leaves ([hospital-data-removal.md](hospital-data-removal.md)).

## What the job does

The daily scheduler job `import_raw_data_retention` (04:45 Europe/Berlin, `async_priority_low`) takes every import
whose raw data is due and removes:

- the source file (`import.file_path`) and the reject file (`import.reject_file_path`);
- the rejected rows (`import_reject`).

An import is due once the **later** of its upload (`import.created_at`) and the v1.0 release date (`since`) lies
more than `months` months back. Imports with a pending or running run wait for the next day; a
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

## Settings

Both live in `config/packages/app.yaml` under `app.import.raw_data_retention`:

| Setting | Default | Meaning |
|---|---|---|
| `since` | `~` (null) | Release date of v1.0 (`Y-m-d`). The period counts from it at the earliest. While it is null, the job is off and only records `skip_reason: disabled` |
| `months` | `12` | Months raw data is kept |

Before v1.0 is `months` old the job records `skip_reason: not_due`; without due imports, `nothing_due`.

## Turning it on

1. With v1.0, set `app.import.raw_data_retention.since` to its release date and deploy. Setting it back to `~` turns
   the job off again.
2. Make sure the regular backup ran: removed files and rows cannot be restored from the application.
3. From then on the run at 04:45 removes what is due; follow it under the scheduler job runs
   (`import_raw_data_retention`).
