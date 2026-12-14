# Import reject analysis

The `app:import:analyze-rejects` command reads all stored `ImportReject` entries from the database in a memory-efficient way, groups them by field, rejected value, and error reason, and exports a report to plan transformers and normalizers.

## Usage

```bash
php bin/console app:import:analyze-rejects
php bin/console app:import:analyze-rejects --format=md --output=var/export/import-reject-analysis.md
php bin/console app:import:analyze-rejects --min-count=10 --include-examples
php bin/console app:import:analyze-rejects --format=json --limit=50
```

## Options

| Option | Description | Default |
|--------|-------------|---------|
| `--format` | `csv`, `md`, or `json` | `csv` |
| `--output` | Output file | `var/export/import-reject-analysis.csv` (default output extension follows `--format`: `.md` or `.json`) |
| `--min-count` | Only groups with at least N occurrences | `1` |
| `--limit` | After sorting, keep only top N groups | unlimited |
| `--include-examples` | Include `example_raw_row` as JSON in output | off |

## Output (CSV)

Columns: `count`, `field`, `rejected_value`, `reason`, `example_file`, `example_line`, `suggested_transformer_hint`, `example_raw_row`.

- Each message in `messages[]` creates its own group (one CSV row can produce multiple groups).
- `example_file` uses `Import.filePath`, otherwise `Import.name`.
- `example_raw_row` is only populated with `--include-examples` (max 2000 characters).

The Markdown output (`--format=md`) is a readable summary table with `Count`, `Field`, `Rejected value`, `Reason` and
`Example` (file and line, as far as known). It leaves out the transformer hint and the raw row; use CSV or JSON for
those.

## Notes

- Does not repair data, write stammdaten, or re-run imports — analysis and export only.
- For a report of the catalog values these rejects miss, see [reference-catalog.md](reference-catalog.md).
- For rejection reasons of recent imports in the admin area (per period, new reasons, reprocess all affected imports), see [import-quality-page.md](import-quality-page.md).
- With very large reject volumes, only the aggregated group list is kept in memory; rejects are streamed.
