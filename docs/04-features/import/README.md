# Import

**Audience:** Developers working on CSV ingestion and import operations.

| Document | Description |
|----------|-------------|
| [import-pipeline.md](import-pipeline.md) | Async upload → worker → projection rebuild (incl. [upload validation](import-pipeline.md#upload-validation)) |
| [import-runs.md](import-runs.md) | Durable runs: lifecycle, superseded runs, error classification, `--notify-user` |
| [closure-import.md](closure-import.md) | IVENA closure-list import |
| [format-profile.md](format-profile.md) | Format profile of each source file (encoding, line endings, quoting, …), admin detail page, variant report |
| [data-coverage.md](data-coverage.md) | Covered days and potential gaps on the import detail page, backfill command |
| [batch-requeue.md](batch-requeue.md) | Sequential reimport with checkpoints |
| [bulk-actions.md](bulk-actions.md) | Select imports on the list to reprocess them as one batch or delete them in the background |
| [reject-analysis.md](reject-analysis.md) | Aggregate and export rejects |
| [import-quality-page.md](import-quality-page.md) | Admin page: rejection reasons per period, new reasons, affected imports, reprocess all (#2113) |
| [reference-catalog.md](reference-catalog.md) | Export, additive import, restore, development reset, runbooks, report from rejects (ADR 020) |
| [reference-catalog-format.md](reference-catalog-format.md) | JSON package: sections, fields, identity, validation rules |
| [reference-catalog-inventory.md](reference-catalog-inventory.md) | Reference types, field classification, dependent tables, geography (ADR 020) |
| [repair-indication-corruption.md](repair-indication-corruption.md) | Issue 521: what broke, why STEMIs vanished from stats, production runbook (merge vs UI-match + backfill) |
| [repair-lost-line-breaks.md](repair-lost-line-breaks.md) | #1006: restore line breaks in remarks and notes stored before the #1003 reader fix |

**Reading order:** import-pipeline → import-runs → batch-requeue (when needed) → reject-analysis (for diagnostics) → [reference-catalog.md](reference-catalog.md) (stammdaten gaps) → repair-indication-corruption (ops repair only, including production STEMI verification)
