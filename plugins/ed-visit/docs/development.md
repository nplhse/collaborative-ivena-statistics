# Development

## Synthetic data

Implemented in #1052: development, tests and the demo use generated encounters of synthetic
allocations with known true links, never real data. The generator creates linked visits with time
and age noise, self-presenters, EMS arrivals without allocation, repeat visits under one case number,
visits without ED admission time and late assessments; it writes them straight into the database
(part of the sample data of development and demo installations) or as canonical `ed_visit` files with a test key file,
overlapping exports and a truth file (`app:generate:encounter-files`). Details:
[below](#synthetic-data-generator).

The contract between the tool and the import is tested end to end in the ED visit plugin:
`ed-visit-exchange-fixture.test.js` runs the tool core on the synthetic ORBIS-like sample and keeps its output in
`plugins/ed-visit/tests/JavaScript/DataPrep/fixtures/orbis-mts-sample.ed_visit.csv`; `DataPrepToolOutputImportTest`
imports that file and expects no file or row rejects. The core tests the same contract with the test schema
`test_visit` (`ShippedDataPrepToolTest`).

## Synthetic data generator

Synthetic ED visits for the encounter pilot (#1052, [encounter README](../../../docs/04-features/encounter/README.md)) are generated from the synthetic allocations of a hospital, so matcher tests (#1053, #1057) know the true links. `app:encounter:evaluate-matcher --truth=<truth.json>` compares a replay of the matcher with that truth ([match validation](match-review.md#match-validation)). Code: `plugins/ed-visit/src/DataFixtures/`.

`SyntheticEncounterGenerator` takes the allocations of one hospital and month (`AllocationSnapshot`: id, arrival, age, gender, urgency, emergency physician, air transport, work accident, department) and returns the visits with their truth (`SyntheticVisit`: case number, group, `ed_visit` cells, true allocation id, noise flags). Every group size is an exact rounded share (`EncounterShares`), not a random draw:

| Group or variation | Default share | 100 allocations give |
|---|---|---|
| Linked visits (true link to an allocation) | 85 % of the allocations; the rest have no visit | 85 linked, 15 allocations without visit |
| EMS arrivals without allocation | 0.15 per linked visit | 13 |
| Self-presenters | 1.5 per linked visit | 128 |
| Unknown arrival route (`other` or empty) | 0.05 per linked visit | 4 |
| Repeat visits under the case number of an earlier visit, 3–36 h later | 3 % of the visits above | 7 (237 visits) |
| Time outliers: ED admission −60 … −21 or +46 … +120 min from the IVENA arrival | 5 % of the linked visits | 4 |
| Age noise: 1–5 years off | 20 % of the linked visits | 17 |
| No ED admission time (first assessment contact only) | 5 % of all visits | 12 |
| Late assessment: first assessment contact documented only after the first export | 2 % of all visits | 5 |

- **Linked visits:** ED admission −5 … +15 min after the IVENA arrival (mostly 0 … +5), first assessment contact 1–15 min later; gender as in IVENA; arrival mode `physician_vehicle` with an emergency physician or by air, otherwise `ambulance` (a fifth of urgency 3 `patient_transport`), mapped to the arrival route as documented in [the encounter README](../../../docs/04-features/encounter/README.md#population); work accident `1` when IVENA has one; an admission goes to the allocation's department. MTS category follows the urgency.
- **Other groups** lie on random days of the month with a daily rhythm. Triage, times, disposition, care level and vitals are plausible but coarse (general knowledge, not measured); vitals are `documented_initial` as with the ORBIS profile.
- **Case numbers** are digits (`9` + `yymm` + counter) in order of admission; fingerprint and case key are computed with the hospital's synthetic key when a row is written.
- **Reproducible:** one random stream per seed, hospital and month (`encounters`, ADR 022); the order of the given allocations does not matter. No clock access.

Two output paths:

- **Database** (`SyntheticEncounterLoader::load()`, `SyntheticEncounterWriter`): one completed import of type `ENCOUNTER` per month, path `synthetic/encounters/seed-<seed>/<hospital public id>/<month>.csv` (no file; the dataset engine sees neither real nor generated allocation data in it), profile `synthetic`. Rows go through the import's row mapper and `insertIfNew()`, so they are stored as an upload would store them. The hospital's key state gets the check value of the synthetic key (`SyntheticEncounterKey`, derived from seed and hospital); a hospital with encounter data under another key, or with a key change in progress, is refused. The writer returns the encounter id with the truth of each visit.
- **Files** (`app:generate:encounter-files --hospital=<id> --month=YYYY-MM [--seed=] [--output-dir=]`, default `var/encounter-synthetic/<hospital public id>/<month>/`): the key file `encounter-key.json` for the data preparation tool, two overlapping canonical `ed_visit` exports (`SyntheticEncounterExports`: part 1 days 1–20, part 2 from day 11) and `truth.json` (case key, fingerprints, group, true allocation id and noise flags per visit, allocations without visit). Uploaded in order as "Encounter data (beta)", part 2 counts the visits of days 11–20 as known, and a late assessment on those days gets a new fingerprint and is reported as a suspected duplicate.

**Sample data of an installation:** `AddSampleVisits` listens to `SampleDataGenerated` (ADR 061), so `app:fixtures:load` adds the visits after the sample data of the application. For an existing demo, run `app:fixtures:load-plugins`; `doctrine:fixtures:load` alone loads no visits.

- **Hospitals:** the number depends on `FIXTURES_PROFILE`: one with `single` and `minimal`, two with `medium` (default of the development), three with `realistic` and `large` (default of the demo). The first is the hospital of the demo user `foo`, the others have the other sizes, the small one first. The ED statistics show one hospital at a time, so more hospitals would mainly take more time.
- **Period:** the last twelve calendar months of the event, one import per month. Earlier allocations of a longer period have no visits. The random days of the visits without allocation can lie anywhere in the first month, and a repeat visit up to 36 hours after the last day.
- **Matching:** the matcher runs for every month after the visits are written.
- **Another run** leaves out a month that exists and adds a missing one. A month is written completely or not at all. The matcher runs again for these months and keeps links and decisions.
- **Access:** `foo` gets `ROLE_ENCOUNTER_BETA` and an encounter grant with `UPLOAD`, `REVIEW` and `VIEW_CASES` for its own hospital. The other hospitals are visible to administrators.
- **Duration** (measured locally): about 20 seconds with `single` (about 10,000 visits), about 50 seconds with `minimal` or `medium` (about 21,000 visits), about 2 minutes with `realistic` (about 56,000 visits) and about 3 minutes with `large` (about 64,000 visits). A shorter period (`FIXTURES_MONTHS`) loads faster.

**Limits:** the truth of the database path lives only in the returned objects and in `truth.json`; nothing stores it in the database. The demo wizard and `app:generate:dataset` do not generate encounters, and replacing a hospital's months does not touch its encounter imports.


## Fixture purge

The ED visit plugin (`EdVisitFixturePurge`) keeps:

- the MTS catalog (`encounter_mts_*`, [ADR 032](../../../docs/02-architecture/decisions/032-mts-catalog-as-maintained-data.md));
- the curated plausibility problem areas with their PZC codes and rules (`encounter_plausibility_area`, `_area_code`, `_area_diagram`, [ADR 033](../../../docs/02-architecture/decisions/033-learning-plausibility-table.md), #1219).

Plausibility snapshots and their cells are derived from the areas and from the purged data, so they are purged: the active, retired and learned snapshots are gone. After the purge, the plugin rebuilds one seed draft from the kept areas (`PlausibilityCuration::rebuildSeedDraft()`), in the same transaction as the purge and the fixtures. The draft is not activated: until an administrator or reviewer activates it on the plausibility page, the matcher's plausibility bonus is 0.
