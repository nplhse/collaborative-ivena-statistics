# ED visit plugin: documentation

**Audience:** Developers and domain experts working on the ED visit plugin (`ed_visit` with the Manchester Triage
System).

The encounter core of the application (treatment case, keys, grants, import shell, assignment conflicts, data
preparation tool) is described in the [encounter docs of the application](../../../docs/04-features/encounter/README.md).
These pages describe what only the plugin does (ADR 057, "Docs").

| Page | Content |
|---|---|
| [exchange-format.md](exchange-format.md) | Exchange format `ed_visit` v1, visit fingerprint, ORBIS MTS profile |
| [matching.md](matching.md) | Matching of visits with IVENA allocations, carry-over on reprocess |
| [plausibility.md](plausibility.md) | PZC × MTS plausibility table and learning job |
| [match-review.md](match-review.md) | Match review and match validation |
| [statistics-and-pages.md](statistics-and-pages.md) | Encounter analytics, hospital overview, case card, visit pages |
| [mts-glossary.md](mts-glossary.md) | MTS glossary in the help |
| [curation-package.md](curation-package.md) | Curation package for the MTS catalog and the plausibility rules |
| [governance.md](governance.md) | Material for the pilot hospital |
| [data-preparation.md](data-preparation.md) | What the plugin contributes to the data preparation tool: MTS catalog endpoint, local map format, ORBIS MTS value mapping |
| [personal-data.md](personal-data.md) | Tables of the plugin that refer to an account, and their treatment on account removal |
| [development.md](development.md) | Synthetic data, its generator, fixture purge |
| [decisions/](decisions/README.md) | Decisions that only concern the plugin |

Decisions: the ADRs of the application ([030](../../../docs/02-architecture/decisions/030-encounter-allocation-matching.md),
[032](../../../docs/02-architecture/decisions/032-mts-catalog-as-maintained-data.md),
[033](../../../docs/02-architecture/decisions/033-learning-plausibility-table.md),
[037](../../../docs/02-architecture/decisions/037-encounter-case-hub-and-schema-plugins.md),
[050](../../../docs/02-architecture/decisions/050-carry-over-of-match-decisions-on-reprocess.md),
[057](../../../docs/02-architecture/decisions/057-plugins-as-separate-packages.md)).
