# Repair lost line breaks (#1006)

## What broke

Before the reader fix of #1003 (released in v0.2.1-beta), `SplCsvRowReader` joined the physical lines of a quoted
CSV field without a separator: a remark `Line one⏎Line two` was stored as `Line oneLine two`. Fields with more than
21 lines were cut as well. Imports processed since that release keep the line breaks.

Affected stored text fields (`LostLineBreakField`):

| Import type | CSV column | Stored in |
|---|---|---|
| Closure | `Bemerkung` | `closure_interval.remark` |
| Closure | `Krankenhausinterne Bemerkung` | `closure_interval.internal_remark` |
| Allocation | `Freitext` | `allocation.notes` (max. 255 characters) |

No statistic, category or lookup reads these fields, so no number changes. On the production mirror (2026-11-30)
the three closure imports processed before the fix stored no multi-line remark at all, while later imports did;
`allocation.notes` held no line break in any import.

## How the repair works

`app:import:repair-lost-line-breaks` (`LostLineBreakRepairService`) re-reads the stored source file of each closure
and allocation import with the current reader. For every field value with a line break it computes the flattened
form the old reader stored (lines joined, trimmed) and replaces stored rows of **that import** holding the flattened
form with the source value. Rows that already keep their line breaks are counted as intact.

Left unchanged and reported:

- **Ambiguous:** several source values flatten to the same text (for example `a⏎b c` and `ab⏎ c`).
- **Too long:** the value no longer fits the column with its line breaks (`allocation.notes`).
- Values cut by the old 21-line limit do not match and are not counted as affected.
- Imports whose source file is missing are listed as skipped.

A reprocess (`app:import:start <id>`) restores the text as well, but also rebuilds all rows of the import; the
repair command only rewrites the text fields.

## Runbook

```bash
php bin/console app:import:repair-lost-line-breaks --dry-run
```

Check the table: import, field, source values with line breaks, intact rows, affected rows, ambiguous and too long.
Then write the affected rows, optionally per type or import:

```bash
php bin/console app:import:repair-lost-line-breaks --type=Closure
php bin/console app:import:repair-lost-line-breaks --only-import-id=1116
```

The command is idempotent: a second run finds no affected rows. Reading all allocation files takes a while; limit
it with `--type` or `--only-import-id` when needed.
