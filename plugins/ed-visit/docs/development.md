# Development

## Synthetic data

Implemented in #1052: development, tests and the demo use generated encounters of synthetic
allocations with known true links, never real data. The generator creates linked visits with time
and age noise, self-presenters, EMS arrivals without allocation, repeat visits under one case number,
visits without ED admission time and late assessments; it writes them straight into the database
(fixture group `encounters`, part of `dev`; the demo user `foo` gets the beta role and an encounter
grant with `UPLOAD`, `REVIEW` and `VIEW_CASES` for its hospital) or as canonical `ed_visit` files with a test key file,
overlapping exports and a truth file (`app:generate:encounter-files`). Details:
[synthetic-data-generator.md](../../../docs/03-development/synthetic-data-generator.md#encounter-data).

The contract between the tool and the import is tested end to end in the ED visit plugin:
`ed-visit-exchange-fixture.test.js` runs the tool core on the synthetic ORBIS-like sample and keeps its output in
`plugins/ed-visit/tests/JavaScript/DataPrep/fixtures/orbis-mts-sample.ed_visit.csv`; `DataPrepToolOutputImportTest`
imports that file and expects no file or row rejects. The core tests the same contract with the test schema
`test_visit` (`ShippedDataPrepToolTest`).
