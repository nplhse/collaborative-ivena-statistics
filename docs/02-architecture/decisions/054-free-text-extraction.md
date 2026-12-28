# ADR 054: Extraction of vehicle call signs and pathogens from the IVENA free text

**Status:** accepted

## Context

The IVENA free text (`allocation.notes`, CSV column `freitext`) can contain personal data. It has been hidden in the
application since #1549. Decision D9 (#1571) said to evaluate it first and then extract only facts from a positive
list. From the release candidate on the free text is no longer stored, and by v1.0 the raw text is deleted from
allocations, source files, rejected rows and backups. Everything worth keeping therefore has to be extracted in v0.5,
while the text still exists.

The evaluation (`app:allocation:evaluate-free-text`, [free-text-evaluation.md](../../04-features/allocation/free-text-evaluation.md))
and the closer analysis on #2557 (local production mirror, aggregates only) found:

- **About 27 % of the allocations have a free text**, usually short (90 % at most 25 characters). The fill rate
  depends strongly on the year and the dispatch centre.
- **56 % of the filled texts contain an EMS radio call sign** such as `3-83-1`, also written with `/`, spaces or
  mixed separators, and often several in one text. A written vehicle prefix (RTW, NEF, …) is rare.
- **The middle group very likely encodes the vehicle type**: 82 goes with a high physician share (NEF), 83 and 84
  with RTW, 85 and 91–93 with KTW. 81, 87 and 89 are not clear yet.
- **About 54 % of the call signs carry an upper-case regional code** (`MTK 3-83-1`), which points to the dispatch
  centre of the vehicle. It can differ from the dispatch area of the allocation. A compact form (`MB 382`) is rare.
- **Call signs are stable identities**: with dispatch centre plus call sign there are about 3,600 distinct ones; 463
  of them cover 93 % of the occurrences. About 1,400 occur once (typos or other spellings).
- **Pathogens**: about 4.5 % of the allocations with the structured infection value "Sonstiges" name a pathogen in the
  text, mostly COVID, VRE, C. difficile, ESBL and RSV, which the structured field does not offer. Where both exist they
  agree.
- **Referring hospital**: about 14 % of the free texts of secondary transfers mention another known hospital, almost
  always only its town, which can also be the pick-up place.
- About 1 % of the filled texts show indicators of personal data. These are never extracted.

The maintainer decided the points below on 2026-12-15 (#2557).

## Decision

### 1. Positive list

Only these facts are read from the free text. Nothing else is stored, in particular no names, phone numbers, dates,
ages or addresses, and no text around a match.

| Fact | Stored |
|---|---|
| Vehicle call sign | Regional code as written, the normalised number groups, the written vehicle prefix, the order in the text |
| Pathogen | A code from a fixed list ([section 6](#6-pathogens)) |
| Referring hospital | A hospital of the catalog, from the term after a strong pattern, resolved by prioritised strategies and a review ([section 7](#7-referring-hospital-candidate)) |

### 2. One versioned extractor in the Allocation context

- `FreeTextFactExtractor` (`src/Allocation/Application/FreeText/`) turns one free text into the facts of the
  positive list. It has no database access and is covered by unit tests with invented strings only.
- It carries a version (`FreeTextFactExtractor::VERSION`). A change to a rule raises the version, which marks every
  allocation extracted with an older version for the backfill ([section 8](#8-import-reprocess-and-backfill)).
- Call sign rules follow `CALL_SIGN_REGEX` of the evaluation: three digit groups (1–2, 1–3, 1–2) separated by `-`, `/`
  or whitespace; no further digits directly before or after; date-like candidates (`12/03/80`) do not count.
  Separators are normalised to `-` and leading zeros are removed, so `3/83/01` becomes `3-83-1`.
- A **regional code** is a word of 2–4 letters directly before the call sign, in any case and stored in upper case,
  that is not a vehicle prefix (RTW, NEF, KTW, NKTW, NAW, ITW, RTH) or a stop word. Aid organisations written in front
  of it (`DRK MKK 3-83-1`) are skipped and not stored. (Amended in the first implementation step: a count on the
  mirror found many codes in lower or mixed case and many organisation prefixes.)
- The **short form** with two groups (`WM 3-83`) is common in some areas and is recognised only after a regional code.
  It is its own spelling and gets the proposed type of its middle group.
- The **compact form** (`MB 382`) is recognised only with a regional code and stored as its own spelling. It gets a
  proposed type only from a written prefix and is never assigned automatically (see
  [section 5](#5-review-and-confirmation)).
- Pathogen rules: keyword lists per code; a mention is dropped when a negation (`kein`, `keine`, `ohne`, `negativ`,
  `neg.`, `Ausschluss`) stands in the same part of the sentence. "V.a." (suspected) counts as a mention. (Amended in
  the pathogen step, #2557: a part of a sentence ends at a line break, semicolon, comma or sentence end, not at the
  dot of an abbreviation such as `neg.` or `V.a.`; "Z.n." (history of) also counts as a mention; ambiguous short forms
  such as `TB`, `C19` or `Grippe` do not count.)

### 3. Storage

Two new tables and three new columns; since the pathogen and referring hospital steps (#2557) four new tables and
three new columns. Confirmations live on the vehicle rows, not on allocations, so confirming or linking a call sign
never rewrites allocations.

| Where | What |
|---|---|
| Table `vehicle` | One row per spelling: `region_code` (nullable), `call_sign` (normalised), `dispatch_area_id` (nullable), `dispatch_area_basis` (`assigned`, `assumed`), `type`, `type_basis` (`prefix`, `middle_group`, `manual`), `status` (`proposed`, `confirmed`, `rejected`), `alias_of_id` (nullable) |
| Table `allocation_vehicle` | `allocation_id`, `vehicle_id`, `position` in the text, `written_prefix` (nullable). Deleted with the allocation |
| `allocation.free_text_extractor_version` | Version that extracted this allocation; `NULL` when there was no filled free text |
| `allocation.free_text_pathogens` | JSON list of pathogen codes; `NULL` when not extracted, `[]` when extracted without a match |
| `allocation.free_text_unknown_pathogen` | Whether an infection pattern names something on no list; `NULL` when not extracted (added in the pathogen step, #2557) |
| Table `referring_term` | One row per term after a strong pattern (amended in the referring hospital step, #2557; replaces the planned column `allocation.referring_hospital_candidate_id`): `term` (normalised, unique), `decision` (`NULL` while open, `hospital`, `place`, `rejected`), `hospital_id` (nullable, `ON DELETE SET NULL`), `place` (nullable) |
| Table `allocation_referring_term` | `allocation_id`, `referring_term_id`, `resolved_hospital_id` (nullable, `ON DELETE SET NULL`), `resolved_by` (the strategy that resolved it, nullable). Deleted with the allocation |

- **Identity of a spelling:** a row with a regional code is unique by (`region_code`, `call_sign`); a row without one is
  unique by (`dispatch_area_id`, `call_sign`), with the allocation's dispatch area as the assumed one. Two partial
  unique indexes enforce this. Rows are created during import with an insert that ignores conflicts, so parallel
  imports cannot create duplicates.
- **Aliases:** different spellings of the same vehicle (`MTK 3-83-1` and `3-83-1` in the Main-Taunus area, a typo)
  point with `alias_of_id` to one canonical row. Aliases are one level deep: a canonical row has no `alias_of_id`, and
  merging re-points the aliases of the merged row. Analyses read status, type and dispatch centre from the canonical
  row.
- `free_text_extractor_version` keeps the denominator "allocation had a free text" after the raw text is deleted, so
  coverage can still be shown per dispatch area and period.
- Vehicle rows are not hospital data and have no hospital reference. Removing a hospital's data
  ([ADR 052](052-account-removal-by-pseudonymisation-in-place.md)) deletes its allocations and with them their links;
  vehicle rows stay. Rows without any linked allocation are hidden in the review.
- Who confirmed or assigned what is recorded in the audit log, not in extra columns.

### 4. Vehicle type and dispatch centre

- **Types:** `RTW`, `NEF`, `KTW`, `ITW`, `NAW`, `RTH`, `unknown`.
- **Proposed type:** the most frequent written prefix of the spelling's occurrences; without a prefix the middle-group
  rule in code (`VehicleTypeRule`): 82 → NEF, 83 and 84 → RTW, 85, 91, 92 and 93 → KTW, everything else `unknown`. The
  rule changes only with a new extractor version, after the call sign scheme has been checked. A new row starts with
  the middle-group type (`type_basis = middle_group`), whatever order imports arrive in; the written prefixes stay on
  the links (`allocation_vehicle.written_prefix`), and the review proposes the most frequent one (amended in the
  storage step, #2557).
- **Dispatch centre:** a spelling without a regional code gets the allocation's dispatch area as a marked assumption
  (`dispatch_area_basis = assumed`). A spelling with a regional code has no dispatch centre until one is assigned in
  the review (`assigned`). It can also be confirmed with an unknown dispatch centre; it then counts as a vehicle of its
  type, and its dispatch centre stays empty (amended in the review step, #2557).
- **No separate list of regional codes.** The dispatch centre belongs to the vehicle row, not to the code. Which
  dispatch centre a code stands for follows from the vehicles already assigned: for an open spelling with code `MTK`
  the review proposes the dispatch centre that the confirmed vehicles with `MTK` have. A dispatch centre can therefore
  have several codes, for example after a merger or a renaming, without any extra table or column. A query over the
  confirmed vehicles lists the codes with their dispatch centres when needed.
- A code whose confirmed vehicles point to more than one dispatch centre is shown as a conflict in the review.

### 5. Review and confirmation

A tool in the Tools section ([ADR 031](031-tools-section-and-tool-registry.md)), similar to the indication review,
lists open spellings, grouped by regional code, with their number of occurrences. It never shows the free text.

| Action | Who |
|---|---|
| Set the dispatch centre of the open spellings with one regional code that have none yet, at once | Administrators for all of them; owners of a hospital in whose allocations the code occurs, for the spellings in their own hospitals' allocations (amended in the review step, #2557) |
| Confirm or reject a proposed spelling, with type and dispatch centre | Administrators; owners of a hospital in whose allocations the spelling occurs |
| Link a spelling as alias, merge, change or reject a confirmed vehicle | Administrators |

- There is no four-eyes rule: the proposal is made by the extractor, and administrators can correct every decision.
- Every decision is audited.
- A confirmed canonical row applies at once to every allocation linked to it or to one of its aliases, past and
  future; nothing is backfilled.
- Counts in the review cover only the viewer's own hospitals; administrators see all hospitals (as in
  [ADR 033](033-learning-plausibility-table.md#privacy)).

### 6. Pathogens

- Codes: `COVID`, `INFLUENZA`, `RSV`, `MRSA`, `MRGN3`, `MRGN4`, `MRGN` (without class), `VRE`, `ESBL`, `CDIFF`, `NORO`,
  `TBC`. A class (`3MRGN`) gives only `MRGN3` or `MRGN4`, not also `MRGN`.
- Rule based, without a review. The rules are deterministic and versioned; the data catalog shows the coverage.
- **Amended in the pathogen step (#2557):**
  - **More codes.** The list adds `PSEUDOMONAS`, `SCABIES`, `VZV` (chickenpox and shingles), `STREP_A` (including
    scarlet fever), `LICE`, `MEASLES`, `MENINGOCOCCI`, `PERTUSSIS`, `MPOX`, `SALMONELLA`, `ROTAVIRUS`, `ADENOVIRUS`,
    `LEGIONELLA` and `EHEC`: every pathogen that the mirror shows, however rarely, because any disease can start small.
    Analyses apply the usual small-cell rules; the list itself has no minimum.
  - **Exclusion list.** HIV, AIDS and hepatitis (all forms) are never stored and never count as an unknown candidate.
  - **Unknown candidates.** When an infection pattern (`Isolation wegen …`, `Keim: …`, `… positiv`) names a word that is
    on no list and not on a stop list of non-pathogen words (`Schnelltest`, `PCR`, …), only
    `allocation.free_text_unknown_pathogen` is set. The word itself is never stored or printed. The backfill counts
    these allocations, so a new pathogen shows up as a number; finding out which one needs the raw text, so after the
    raw text is gone a new code applies to new imports only.
  - **The list stays in code.** A list maintained at runtime and a review of candidate words were rejected: they would
    store words outside a positive list, possibly names, and a runtime list cannot be applied to allocations whose raw
    text is gone either.
- Stored for every extracted allocation, whatever the structured infection value is. `allocation.infection_id` (the
  IVENA field "ansteckungsfähig") is never changed.

### 7. Referring hospital candidate

*Rewritten in the referring hospital step (#2557). The first version stored one candidate column from strong patterns
and a catalog name match only; a count on the mirror left about half of the strong patterns without a hospital, mostly
licence-plate codes, district names and places of the hospital address.*

- **Strong pattern only:** "aus" or "von", optionally an article, then KH, Klinik, Klinikum or Krankenhaus, and up to
  three words. A town alone, without such a pattern, never counts.
- **Terms, like spellings of call signs:** the words after the pattern are stored, normalised, as a row of
  `referring_term` and linked to the allocation. Which hospital a term means is decided on the term, not on the
  allocation, so a decision applies to every linked allocation at once, also after the raw text is deleted.
- **Resolution by prioritised strategies** (tagged services with a priority; the first strategy with a single result
  wins, later strategies can be added without touching the others):

  | Priority | Strategy | Result |
  |---|---|---|
  | 1 | Decision in the review | The assigned hospital; a place goes on to strategy 4 with that place; a rejected term resolves to nothing |
  | 2 | Catalog name | A word of the term occurs in the name of exactly one catalog hospital (generic words such as Klinikum, Krankenhaus, St. or GmbH do not count) |
  | 3 | Catalog place | A word of the term is the place of the address of exactly one catalog hospital |
  | 4 | Place with several hospitals | The term is the place of several catalog hospitals; without the receiving hospital exactly one is left |

  Strategies 1 to 3 depend on the term only, strategy 4 also on the allocation. A result that is the receiving
  hospital itself counts as no result. When the links of one allocation resolve to different hospitals, the
  allocation has no candidate.
- **Stored result:** each link keeps the resolved hospital and the strategy (`resolved_by`). A decision in the review
  resolves the links of that term again; after changes to the catalog a console command resolves all links again.
  Reading needs no strategy.
- **Review:** a tool like the vehicle review lists the open terms with their proposal and number of allocations, never
  the free text. Owners of a hospital decide the terms that occur in their own hospitals' allocations: assign a
  hospital, mark as a place, or reject. Administrators decide all terms and change decisions. The hospital that a term
  points to sees nothing of it. A rejected term loses all its links; the row stays, so that it is not proposed again.
- **Use:** no statistic uses the candidate; using it needs its own decision. Outside the review, only the case file shows
  the catalog hospital that a referring term resolves to (amended with #2557).
- **Later strategies:** the IVENA short names of #2645 can be added as a strategy once they exist.

### 8. Import, reprocess and backfill

- **Import:** the allocation resolver that sets `notes` today (`AllocationSupplementaryFieldsResolver`) calls the
  extractor on the CSV value and writes the facts. From the release candidate on this happens in memory only and
  `notes` stays empty.
- **Reprocess:** a reprocess deletes the import's allocations and reads the source file again; the extractor
  produces the same facts, and the links point to the same vehicle rows, which keep their confirmations. No carry-over
  as in [ADR 050](050-carry-over-of-match-decisions-on-reprocess.md) is needed.
- **Backfill:** `app:allocation:extract-free-text` extracts the stored `notes` of every allocation that was never
  extracted or was extracted with an older version. Without `--apply` it only prints counts. It works in batches
  and can be repeated. It writes no job run: [ADR 018](018-job-run-monitoring.md) covers background jobs, and like the
  other one-time console backfills it reports its counts on the console (amended in the storage step, #2557). It is a rollout step of v0.5 and must
  run in production before the raw text is removed. Rejected rows are not extracted.

### 9. Raw free text

- This decision does not change how `notes` is stored or hidden. Stopping the capture (release candidate) and deleting
  the raw text (v1.0) remain follow-up issues.
- Direction for source files: when the raw text is removed from them, the `freitext` column is replaced by the
  extracted call signs in canonical form (`MTK 3-83-1; 3-82-1`), so that a later reprocess yields the same vehicles.
  Pathogens and the referring hospital terms cannot be reproduced from that and are lost on such a reprocess; the
  follow-up issue decides whether this is acceptable or whether they are carried over.

### 10. Visibility and exports

- **Exact call signs** of an allocation appear on its case file only for the viewer's own hospitals and for
  administrators ([ADR 044](044-explore-restricted-to-own-hospitals.md)).
- **Statistics** use only confirmed vehicles, and only their type and dispatch centre as aggregates, with small-cell
  suppression and with the coverage per dispatch area and period. Unconfirmed spellings never enter a statistic.
- **Research exports** ([ADR 045](045-data-extract-requests.md), [ADR 049](049-column-privileges-for-the-export-role.md)):
  `vehicle.type`, `vehicle.dispatch_area_id`, `vehicle.status`, `vehicle.alias_of_id`, `vehicle.region_code`,
  `allocation_vehicle`, `allocation.free_text_pathogens` and `allocation.free_text_unknown_pathogen` are allowed;
  `vehicle.call_sign`, `referring_term` and `allocation_referring_term` are blocked.
- **Referring hospital terms** are shown only in their review, to the owners of the receiving hospitals and to
  administrators (section 7).

### 11. Use in statistics

No existing number changes: the decision only adds fields, and neither the projection nor `infection_id` change.
Analyses that use the new fields (for example vehicle type and physician involvement, vehicles from other dispatch
centres, pathogens within "Sonstiges") are follow-up issues. Each states its population, scope, numerator,
denominator, missing values and comparison groups as required by
[statistics-filter-and-scope.md](../../04-features/statistics/statistics-filter-and-scope.md). The denominator for
coverage is the allocations with `free_text_extractor_version` set. The case file shows vehicles, pathogens and the
catalog hospitals the referring terms resolve to, and the data catalog lists the new fields. The allocation list and the
own-hospital export filter by confirmed vehicles, of any type or one type; this filter changes no statistic (amended in
the display step, #2557).

## Data protection

- The free text is treated as personal data. The extractor reads only the facts of the positive list and stores
  nothing else, apart from the referring hospital terms below; logs, command output and the review never contain free text.
- A call sign identifies a vehicle, not a person. Together with the time of an allocation it can still point to an
  incident, so exact call signs follow the visibility of allocations and are blocked in research exports.
- Referring hospital terms are words of the free text outside a fixed positive list. Only the words directly after a
  strong pattern are stored, which almost always name a place, a hospital or an abbreviation; a person's name cannot
  be ruled out (`Klinik Dr. …`). They are visible only in the review, and rejecting a term deletes all its links.
  An open term that no allocation links to any more is deleted by a daily job; decided terms stay (amended with #3279).
- Tests and fixtures use invented strings only; real free texts never enter the repository, issues or logs.
- The synthetic data generator may produce invented free texts with call signs to exercise the extractor.

## Consequences

**Positive**

- The useful content of the free text, above all the vehicles, survives the deletion of the raw text.
- Confirming one spelling applies to all its allocations at once without a backfill job.
- Hospital owners share the review work, including new regional codes, which one bulk action assigns.
- Several regional codes per dispatch centre need no extra table or column.
- The structured IVENA fields and all existing numbers stay unchanged.

**Negative**

- The review needs ongoing work: about 460 frequent call signs and a long tail of typos.
- Coverage differs strongly between dispatch centres and years; every analysis has to show it.
- A rule change needs a new extractor version and a backfill while the raw text still exists; after its deletion,
  rules can no longer be applied to old allocations.
- Pathogens cannot be recomputed after the raw text is gone. Referring hospital terms can still be decided later, but
  terms that only a new rule would find are lost.
- Referring hospital terms store words of the free text outside a fixed list and need a review.
- There is no maintained list of regional codes that could travel with the reference catalog; it is derived from the
  confirmed vehicles.

## Alternatives

1. **Store only the vehicle type, not the call sign** (proposal on #1571). Rejected: without the call sign there is no
   confirmation, no alias handling and no dispatch centre of the vehicle.
2. **Raw spellings and confirmed vehicles in separate tables, with a backfill on confirmation** (like the indication
   review). Rejected: more tables and a backfill job for no gain; one table with `alias_of_id` covers both.
3. **Regional codes as a column of the dispatch area or as their own table.** Rejected: a column allows only one code
   per dispatch centre, which is known not to hold, and a table adds a list to maintain that the confirmed vehicles
   already give. The middle-group rule stays in code for the same reason: it is a fixed scheme that changes only with
   the extractor.
4. **Overwrite `infection_id` with the refined pathogen.** Rejected: it would change existing statistics and mix
   IVENA data with derived data.
5. **Four-eyes rule for confirmations or regional codes.** Rejected: the extractor makes the proposal, decisions are
   audited, and administrators can correct them.
6. **Referring hospital from the town name.** Rejected: town names are ambiguous with the pick-up place. A town counts
   only after a strong pattern (`aus KH …`), see section 7.
7. **One candidate column per allocation from a catalog name match only** (the first version of section 7). Replaced:
   it found a hospital for about half of the strong patterns, could not be corrected, and new names could not be
   applied after the raw text is deleted.
8. **Licence-plate codes and place variants as a fixed list in code, or as reference data.** Rejected: a list in code
   ties the matching to one state, and imports from other states should work without new code. A reference list of
   all German codes (about 700 with the old ones) needs its own tables, a data source and maintenance, and still
   solves neither districts of a town nor abbreviations; the terms of the review cover all of them.
9. **A name list per hospital, shared with the IVENA short names of #2645.** Rejected for the free text: it would be
   maintained per hospital without the context in which a name occurs, while the term review shows exactly the names
   that occur. The short names can still become one more strategy.
