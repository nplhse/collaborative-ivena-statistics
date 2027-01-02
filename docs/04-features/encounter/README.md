# Encounter data (Behandlungsdaten)

**Audience:** Developers and domain experts working on the encounter data pilot.

**Status:** in development for beta v0.3 (umbrella #1043). This page describes the agreed design.
Sections are updated as the implementation steps land; nothing here is available in a release yet.

## Purpose

The pilot shows whether emergency departments (EDs) can link their routine data with IVENA
allocations and use them for local care improvement. IVENA allocations remain the primary data of
the project. The first source is the Manchester Triage System (MTS) export of ORBIS: triage, process
times, disposition and initial vitals.

Decisions: [ADR 026](../../02-architecture/decisions/026-encounter-data-context-and-exchange-format.md)
(context, exchange format, retention), [ADR 027](../../02-architecture/decisions/027-encounter-pseudonym-key.md)
(pseudonym key), [ADR 028](../../02-architecture/decisions/028-encounter-access-grants.md) (access),
[ADR 029](../../02-architecture/decisions/029-encounter-import-lifecycle.md) (import lifecycle),
[ADR 030](../../02-architecture/decisions/030-encounter-allocation-matching.md) (matching),
[ADR 032](../../02-architecture/decisions/032-mts-catalog-as-maintained-data.md) (MTS catalog),
[ADR 033](../../02-architecture/decisions/033-learning-plausibility-table.md) (plausibility table),
[ADR 037](../../02-architecture/decisions/037-encounter-case-hub-and-schema-plugins.md) (treatment case and schema
plugins; review in [encounter-schema-plugins-review.md](encounter-schema-plugins-review.md)).

**Where the code lives (#1300):** the core of the treatment case (encounter, keys, grants, import shell,
assignments and conflicts, cleanup, data preparation tool) is in `src/Encounter`; the ED visit schema with MTS
(import, catalog and curation, plausibility, matching, review and validation, visit pages, case file course) is
the plugin [cois-ed-visit](https://github.com/nplhse/cois-ed-visit) (`Cois\Plugin\EdVisit\…`), including the
encounter analytics page under Statistics, the synthetic ED data with its fixture and the `ed_visit` contribution
to the data preparation tool (#1301); what only the plugin does is described in its
[docs](https://github.com/nplhse/cois-ed-visit/blob/main/docs/README.md). Paths that start with `cois-ed-visit/` are in its repository. The application
does not contain the plugin; an installation adds it ([installation](https://github.com/nplhse/cois-ed-visit#installation)).

## Flow

1. The hospital downloads the data preparation tool (one HTML file) from its landing page
   `/tools/data-prep`, which also walks through grants, export, key file and local map
   ([data-preparation-tool.md](data-preparation-tool.md#landing-page)).
2. In the browser, the tool reads the vendor export and the hospital's key file, drops identifying
   columns, computes the visit fingerprint and writes a canonical `ed_visit` file
   ([exchange-format.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/exchange-format.md)).
3. A user with the upload grant uploads that file and confirms that it was produced with the tool and that
   the participation is agreed with the hospital's data protection and the data may be used on the platform.
4. The server validates manifest, header, key check value and content, skips known visits (counted
   as duplicates) and inserts new ones.
5. Matching links encounters with IVENA allocations; automatic links are effective, people review
   proposals and conflicts.
6. Uploaded files are kept for 30 days for error analysis (`app.encounter.source_file_retention_days`);
   files recognised as raw HIS exports are deleted immediately
   ([upload file retention](#upload-file-retention)).

Implemented in #1051: the tool v1 with the ORBIS MTS profile, its download (now on the landing page), the
public update check `/data-prep/latest.json` and the version options `app.encounter.data_prep`
([data-preparation-tool.md](data-preparation-tool.md)). #1130 added the landing page
`/tools/data-prep` (getting started, versions, changelog) with subpages for the key file and the
local map, and the local map editor in the tool (1.1.0). #1157 added the public MTS catalog
`/data-prep/mts-catalog.json` for the tool (1.2.0) and provisional catalog entries created by the import
([MTS glossary](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md)).

## Model

- One `Encounter` = one treatment case of a hospital (#1300, ADR 037): base data (hospital, key
  generation, case pseudonym, anchor, age, gender) and the **effective assignment** to an IVENA allocation,
  `encounter.allocation_id` (unique, `ON DELETE SET NULL`). It is the authoritative source; the case file,
  the assignment service and the matcher's check whether an allocation is taken read it there.
- Clinical records reference their encounter through `encounter_id`; one of them is the **ED visit**
  (`EdVisit`, table `ed_visit`, keyed by the encounter id) with triage, process times, disposition,
  initial vitals and flags. Identity: internal `visit_uid`; duplicate detection by a keyed visit
  fingerprint, unique per hospital and key generation.
- Each ED visit belongs to the import that created it. Deleting that import removes the visit with its ED
  matching history, suspected duplicates and validation items; the encounter stays with its assignment and
  the records of other imports. An encounter left without any record goes right away, with its assignment
  (#1644).
- The administrative case number is carried as a pseudonym only to report suspected duplicates; it
  does not group encounters. No patient-level key.
- `Allocation` is not changed and has no reference to encounter data.

Implemented in #1047:

- **One table `ed_visit`, one row per visit** (until #1300 the table `encounter`). Groups of the `ed_visit`
  contract are Doctrine embeddables in the same row: `EncounterTimes` (no prefix), `Triage` (`mts_*`), `Retriage`
  (`retriage_*`), `EncounterDisposition` (`disposition_code`, `disposition_care_level`) and
  `InitialVitals` (`vitals_*`). The admitting department is a foreign key to the department catalog
  (`SET NULL` when the department is deleted). Code lists are backed enums in
  `cois-ed-visit/src/Domain/Enum/`; the isolation set is a sorted JSON list of codes. MTS diagram and
  indicator are stored as codes of the MTS catalog ([MTS glossary](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md)). No dimension tables:
  every field belongs to exactly one visit.
- **Identity:** internal `visit_uid` (UUID v7), unique `(hospital_id, key_generation,
  visit_fingerprint)`. The row also stores the fingerprint anchor (`anchor_at`, `anchor_source`:
  first assessment contact, else ED admission, minute precision as exchanged); the matching anchor of
  ADR 030 (ED admission first) is derived from the timestamps and stored with the link (#1053).
- **Invariants** checked by the entity and, where cheap, by check constraints: age 0–130 (#1981), key
  generation ≥ 1, a time anchor exists, care level only with `admitted` or `transferred_external`,
  vitals need a reference when any value is set, `vitals_measured_at` only with
  `admission_measurement`. Plausibility ranges of the file are checked by the import ([Import](#import)).
- **Flags** `work_accident` and `tetanus_protected` are nullable: `true` = documented yes, `null` = not
  documented (unknown). The export only marks "yes", so there is no `false`; a check constraint
  rejects it.
- **Insert:** `EncounterRepository::insertIfNew()` runs `INSERT … ON CONFLICT (hospital_id,
  key_generation, visit_fingerprint) DO NOTHING RETURNING id` and returns `Inserted` or `Duplicate`.
  A second session inserting the same visit waits for the first and then inserts nothing, so parallel
  imports cannot create a visit twice. A known visit is never updated. New visits are never persisted
  through the EntityManager.
- **Owning import:** `import_id` (`ON DELETE CASCADE`). Deleting an import and the cleanup before a
  reprocess both go through `ImportRelatedDataCleanupService`, which calls `EncounterImportDataRemover`
  ([extension point](../../02-architecture/extension-points.md#import-data-removers)); it lets every
  schema handler delete exactly the records the import created. Links and review decisions (#1053, #1054) must reference
  `encounter` with `ON DELETE CASCADE` so they go with their visit.
- **Key state:** `encounter_key_state`, one row per hospital: `key_generation` (starts at 1),
  `active_check_value`, `retired_check_values`, `key_change_in_progress`. The import registers and
  checks check values ([Import](#import)); the [key change](#key-change) moves the generation. Changes
  through the ORM (the key change) are audited; the import's registration of a check value is not.
- **Schema bundles** (ADR 037, #1274): further schemas come from Symfony bundles
  ([extension point](../../02-architecture/extension-points.md#encounter-schema-bundles)); the test-only bundle
  `inpatient_stay` proves the mechanism end to end (`tests/Acceptance/Data/UploadEncounterDataStoryTest.php`, the
  schema contributions in `tests/Encounter/Functional/Controller/SchemaContributionsControllerTest.php`).
- **Schemas:** `EncounterDimensionInterface` (tag `encounter.dimension`) with `EdVisitDimension` as
  field contract of `ed_visit` v1
  ([extension point](../../02-architecture/extension-points.md#encounter-schemas)); rows are processed
  by the schema's handler (`EncounterSchemaHandlerInterface`, `EdVisitSchemaHandler` for `ed_visit`,
  [extension point](../../02-architecture/extension-points.md#encounter-schema-handlers), ADR 037).

Example (tested in the ED visit plugin's `EncounterRepositoryTest` and `EdVisitImportDeletionTest`): import A
has visits on 1, 5, 10, 12 and 15 October, import B on 10, 12, 15, 20 and 31 October. B inserts the 20th and
31st and counts three duplicates. Deleting B leaves A's five visits; deleting A instead leaves only B's two, and
B must be reprocessed to restore the 10th, 12th and 15th. Reprocessing B keeps its unchanged visits (same
`visit_uid`) and touches no visit of A (`EncounterImportRunTest`, `EncounterReprocessTest`).

## Import

Implemented in #1048. `ImportType::ENCOUNTER` runs through the import runs of the other import types
(queue, supersede, guarded commits, cleanup before a reprocess, deletion); the rest lives in the Encounter
context.

Encounter imports use the same import pages as allocation and closure imports (upload form, list,
detail page, processing page, reprocess and delete). The Encounter context plugs into them through the
`import.type_extension` extension point (`EncounterImportTypeExtension`), so `Import` does not depend
on it.

**Upload** (`/import/new`, type "Encounter data (beta)"): offered to users with the beta role and
`UPLOAD` on at least one hospital (or `ROLE_ADMIN`); the hospital list then also contains the hospitals
with `UPLOAD`, even without the hospital permission `Import`. For this type the form has a schema
(`ed_visit`) and one required confirmation: the file was produced with the data preparation tool, contains no
direct identifiers, and the participation is agreed with the hospital's data protection and the data may be used on
this platform (#1563, one checkbox for all of it on purpose, without a help text: raw exports are rejected with their
own reason). The checkbox text links to the tool's landing page `/tools/data-prep` (#1051, #1130). The confirmation is stored per upload on `encounter_import`
(`confirmed_by`, `confirmed_at`, `data_protection_confirmed`, and `terms_version`, the terms version in force
from `APP_TERMS_VERSION`, [ADR 043](../../02-architecture/decisions/043-terms-of-use-version-by-configuration.md);
audited with the import creation), together with the hospital's key generation at upload. Uploads from before
#1563 keep `data_protection_confirmed = false` and no terms version. Uploads are refused while the
hospital's key change is in progress.

**File checks** (`EncounterFileReader`, `EncounterFileValidator`), each rejecting the whole file; the run
fails with `invalid_file` and the reason is stored as `encounter_import.file_rejection`:

| Reason | Check | Source file |
|---|---|---|
| `raw_export` | first line is no `#encounter-exchange` manifest, or the header has a column that names identifying source data (name, birth, case number, patient, address, free-text columns …) | deleted at once |
| `identifying_content` | any cell with a date in a non-timestamp field, a name-like value (`Surname, Given name`, a title before a name) or more than 64 characters (code sets: 128) | deleted at once |
| `encoding_invalid` | not UTF-8 | kept |
| `manifest_invalid` | a manifest key is missing, `schema_version`/`rows` are no integers, `key_check` is no 64-digit hex, `tool` is no `x.y.z` | kept |
| `schema_unsupported` | schema differs from the one chosen at upload, or the version is not supported | kept |
| `profile_unsupported` | profile not `[a-z0-9-]`, profile version no positive integer | kept |
| `tool_version_too_old` | `tool` below `app.encounter.data_prep.min_version` (default `1.0.0`) | kept |
| `fingerprint_rule_unsupported` | not a rule of the schema version (`ed-visit:v1`) | kept |
| `header_mismatch` | header differs from the schema version in any way (order, missing or extra column) | kept |
| `row_count_mismatch` | number of data rows differs from `rows` | kept |
| `key_check_retired` | key check value belongs to an earlier key generation | kept |
| `key_check_mismatch` | key check value differs from the active one | kept |

The checks for identifying content run first and on every row, so such a file is deleted even when
its manifest is also wrong. The first file of a key generation registers its key check value. A deleted
file cannot be reprocessed.

**Rows** (`EdVisitRowMapper`, field contract `EdVisitDimension`): a row is rejected with line number,
field and error code (`required`, `invalid_format`, `invalid_code`, `out_of_range`, `inconsistent`,
`column_count`) and the profile version, stored as `import_reject` (`messages` like
`heart_rate: out_of_range`, `row` only holds profile and profile version). Rejects never contain the row
or a cell value. Values outside the plausibility ranges reject the row: the tool empties them before
upload. `admitting_department` must name a department of the reference catalog (case-insensitive, unique
name). A row without ED admission and without first assessment contact is skipped and counted.

**Write**: all valid rows are written in one guarded commit. It locks the hospital's key state, checks
that the key generation stored at upload is still current and no key change is in progress (otherwise
the run fails with `key_generation_changed` and nothing is written), checks or registers the key check
value and inserts row by row with `insertIfNew()`: known visits count as duplicates, new ones belong to
the import. The key generation is also checked before a reprocess removes the import's data, so a
reprocess after a key change keeps the visits. In the same commit, MTS diagram and indicator codes (initial
triage and retriage) of the new visits that resolve to nothing become provisional catalog entries
([MTS glossary](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md), #1157); the visits keep the codes as sent.

**Suspected duplicates**: a new visit with the same `case_key` as another visit of the hospital and key
generation (earlier, or earlier in the same file) and a time anchor at most 15 minutes away is inserted
and recorded in `encounter_suspected_duplicate` (line, minutes, anchor sources, both visits). The import detail
page shows their number only, like the deduplication counts of other imports; there is no list (#1622). They are
never merged.

**List and detail page** (`/import`, `/import/{id}`): encounter imports are listed and opened only with
`UPLOAD` on their hospital (or `ROLE_ADMIN`); hospital ownership or hospital grants alone do not show them
(ADR 028). The detail page adds an encounter section: new visits, rows without time anchor, suspected duplicates
(count), schema, profile, tool version, file rejection, and until when the upload file is kept or when it was deleted.
Rejected rows and known visits (deduplicated) are counted in the run card of the page only; the key
generation and the upload confirmation are stored and audited but not shown there; the upload confirmation (who,
when, data protection agreed, terms version) is operator information on the import detail page of the admin backend
(`ImportTypeExtensionInterface::adminDetails()`, #1563). The page lists neither rejected rows nor suspected
duplicates (#1622); administrators find the rejected rows in the admin backend (import detail, action
"Rejects"). With `VIEW_CASES` on the hospital the actions offer the records of the import in Explore, if the
schema contributes the link ([extension point](../../02-architecture/extension-points.md#encounter-import-record-links));
for ED visits that is the visit list filtered to the import. No file content. **Download** (`/import/{id}/source-file`) with `UPLOAD` on the hospital (or
`ROLE_ADMIN`), only while the file is kept; downloads are audited (`import.source_file.downloaded`).

| Count | Meaning |
|---|---|
| `import.row_count` | data rows of the file |
| `import.rows_rejected` | rejected rows; `rows_passed` = rows − rejected |
| `import.rows_deduplicated` | known visits (duplicates) |
| `encounter_import.inserted / duplicates / skipped / rejected / suspected_duplicates` | the report counts |

The import status follows the rejection ratio as for other imports (`ImportEvaluation`). The data
coverage counts the valid visits of the file (new and known) per day of their time anchor.

**Reprocess** (`/import/{id}/reprocess`, `UPLOAD`, only while the file is retained; #1300, amends ADR 029):
one write transaction under the encounter hospital lock. What belongs to the import as a whole goes first
(rejects, row counters, pending assignments and the decisions on them), then the visits reconcile by
fingerprint: a visit still in the file keeps its encounter, `visit_uid` (URL), IVENA assignment and ED
matching history and gets the file's values; visits no longer in the file are removed (with their ED
matching history, suspected duplicates and validation items, the encounter stays); new rows are inserted.
Suspected duplicates are found again. A run that fails commits nothing: the visits, assignments, history,
rejects and report of the last successful run stay, the run is shown as failed. The same holds for a file
above the rejection limit of 35 % or without rows: it writes no records and registers no key check value. On
a first import such a file keeps only its rejects and report (#1551). A changed fingerprint
input (for example a later documented ED admission) is handled by `VisitReplacement` (ADR 050, #2108): when
exactly one visit of a `case_key` left the file and exactly one new row with that `case_key` is no known visit, the
new row takes over the old encounter (id, `visit_uid`/URL, records of other schemas) with its new values; its
confirmed links become proposals marked "previously confirmed", rejected pairs, automatic links and open proposals
go, and the effective assignment is released ([carry-over](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching-runs.md#carry-over-on-reprocess)). With several visits on one
side of a `case_key` the new rows get new encounters and the old encounters release their assignment at once. Other
new rows make new visits as before. Schemas without reconciliation (`inpatient_stay`) are removed and written again
in the same transaction.

**Delete** (`/import/{id}/delete`, `UPLOAD` via `EncounterAttribute::DELETE_IMPORT`): goes through
`ImportDeletionService` like every import deletion and removes the import's visits with their ED matching
history (candidates, links, review decisions in `encounter_match`), suspected duplicates and validation
items, its rejects, report and source file. Encounters with records of other imports or schemas stay with their
effective IVENA assignment (#1300); encounters of the hospital that are left without any record are removed
in the same transaction, with their assignment (#1644, `EncounterImportDataRemover` runs the cleanup below for
the import's hospital). Without that, the matcher rerun after the deletion would still treat those
allocations as linked, and a corrected file uploaded the same day would match only the rest. Visits of other
imports stay (ADR 029). The confirmation dialog says so; the deletion is audited like every import
deletion.

**Attached records** (ADR 037, #1274): records of attaching schemas reference the encounter with ON DELETE
RESTRICT; `ed_visit.encounter_id` has no delete action (checked at the end of the statement). Since #1300
deleting or reprocessing an ED import no longer deletes encounters that still have records, so it is never
refused because of attached records. Attaching schemas count their records as assigned, unassigned (no candidate) and
conflicts in the report (`encounter_import.assigned / unassigned / conflicts`, null for `ed_visit`), and
keep unassigned records in `encounter_pending_assignment`
([extension point](../../02-architecture/extension-points.md#encounter-assignments)).

**Assignment conflicts** (ADR 037, #1307): users with the `REVIEW` grant decide each open conflict
(ambiguous or contradictory) on its detail page `/tools/encounter-assignments/{id}/conflicts/{pendingId}`
(`app_tools_encounter_assignments_conflict`, #1402); the list `/tools/encounter-assignments/{id}` links each
conflict there. The detail page has the layout of the other decision pages:

- left: the record (kind of data, import, what the import asked for) compared with the candidate chosen on the
  right: time (the distance, without a threshold), case key, IVENA allocation (with a link to its case file), age
  and gender ("same", "different" or "not comparable" when one side lacks the value; on phones each row stacks like the
  match comparison, #2426), below that the case's list
  column values and record sections, and the record's further fields;
- right: the candidates with time, age, gender, reason and a linked allocation; a candidate that is gone cannot be
  chosen;
- the decision bar: "Skip" (the next open conflict, nothing saved), "Leave unassigned for now" and "Assign to this
  case". After a decision the next open conflict opens (the list when none is left); when the state changed, the
  same conflict shows its current state again.

The record's own values come from the schema (extension point `encounter.pending_record_details`,
[extension-points.md](../../02-architecture/extension-points.md#encounter-pending-record-details)); without it the
page compares only what the import asked for. The decisions:

- **Assign to a candidate:** the record is attached to the chosen encounter (through the schema's handler,
  which only attaches a record that is still without encounter) and from then on appears like an
  automatically assigned one, for example in the case file.
- **Leave unassigned for now:** the conflict is closed without assignment; the record keeps status
  `deferred` with the conflict the reviewer saw and stays eligible for automatic assignment. Deferred
  records are listed read only in the tab "Left unassigned for now" of the list, with reviewer and time; there
  is no action to reopen them.

Above its tabs the list shows the progress of the hospital (#1402): "x of y conflicts decided". Decided are the
records with a decision in `encounter_assignment_decision` that are not open again (an assigned record's pending row
is gone, a deferred one has status `deferred`); the total adds the open conflicts. Conflicts the import resolved by
itself have no decision and do not count (`AssignmentConflictReaderInterface::progressOf()`; example in
`AssignmentConflictDecisionControllerTest`: 0 of 2, 1 of 2 after an assignment, 2 of 2 after deferring).

Both actions re-check the conflict before deciding: under the encounter hospital lock they reload the
record and run the assignment again. If the kind or the candidate set (compared as an unordered set)
differs from what the reviewer saw, nothing is decided and the page shows the current state with a
warning. Each decision is kept in `encounter_assignment_decision` (who, when, the conflict seen, the chosen
encounter). Deleting or reprocessing the import removes its pending records and decisions; reprocessing
keeps the import row, so the encounter import remover deletes them explicitly, and the conflicts come back
as before any decision. Records without candidate are only counted, not listed.

If the assignment now finds exactly one encounter (for example a candidate left the case), the action also
decides nothing; after its commit it starts the **targeted retry** of that record
(`RetryEncounterAssignmentMessage`), which attaches it, so that the conflict cannot stay open in this state.

**Automatic retries** (#1307, `AssignmentRetrier`): after every encounter import that added encounters
(`EncountersImported`, after the run's commit) the records of the hospital's current key generation that
are open without candidate or left unassigned for now are tried again (`RetryEncounterAssignmentsMessage`,
`async_priority_low`). Open conflicts wait for review. Per record, with the stored request:

| Fresh result | Open, no candidate | Left unassigned for now |
|---|---|---|
| exactly one encounter (`assigned`) | attached, pending record removed | attached, pending record removed |
| no candidate | unchanged | open again without candidate, candidates emptied |
| conflict equal to the one the reviewer saw | – | unchanged |
| any other conflict | open conflict | open conflict with the new candidates |

Only `assigned` attaches; a contradictory result stays a conflict even with a single candidate.
Retries record no decision (the earlier decision stays in the history) and do not change the import
report. Nothing is retried while a key change is in progress, nor records of an older key generation. A
record or encounter that changed meanwhile (record gone or already attached, encounter deleted) is
skipped and stays for the next retry. A record that names an IVENA allocation is retried after the next
encounter import or by the command; a matcher run that links the allocation later does not start a retry
yet. Manual run: `php bin/console app:encounter:retry-assignments [--hospital=<id>] --apply` (all hospitals with
waiting records when left out).

The **encounter hospital lock** (`EncounterHospitalLockInterface`, a transaction-level advisory lock per
hospital) is taken by the decisions, the retries, the encounter import write (also a reprocess), the
matcher, the match review (#1300) and the deletion of an encounter import, before its records go (#1644).
Decisions and retries still re-check the record and rely on the foreign keys, because deleting an allocation
import runs without it.

**Removing an assignment by hand** (#1300): when the allocation's encounter has no ED visit any more, a
reviewer (`REVIEW`) sees "Remove assignment" on the case card (`POST
/explore/allocation/{publicId}/encounter/unassign`). The encounter and its records stay; a later record
naming the allocation or a matcher run can assign it again. With an ED visit the match review decides.

**Cleanup of encounters without records** (#1300, ADR 037): runs for the import's hospital when an encounter
import is deleted (#1644), and as a daily job (`encounter_cleanup`, 03:30) for encounters that became empty in
other ways, for example during a reassignment. It removes encounters that no clinical record references any
more. A clinical record is a row of any table whose foreign key to `encounter` refuses the deletion
(`RESTRICT` or no action), read from the database catalog, so tables of disabled schema bundles count too.
Rows that cascade with the encounter (ED matching history, suspected duplicates, validation items) are no
records and go with it. An encounter with an IVENA assignment is removed as well; the allocation stays and
can be assigned again by a later record or matcher run. There is no waiting time: an encounter that is
empty at the run is removed.

Each hospital runs in its own transaction under the encounter hospital lock, so a write that attaches a
record to an existing encounter or assigns an allocation either finishes first (the encounter then has a
record and stays) or starts after the cleanup (and creates a new encounter). If a foreign key still refuses
the deletion, the hospital is rolled back and counted as skipped. Manual run:
`php bin/console app:encounter:clean-up [--hospital=<id>] --apply` (all hospitals with encounters when left out).

### Upload file retention

Accepted files and files rejected for a possible processing error are kept for
`app.encounter.source_file_retention_days` days (default 30, positive integer, no env variable) for
error analysis and reprocessing after a bug fix (ADR 026, #1049).

- The age counts from the upload (`import.created_at`); a reprocess does not extend it. A file is
  deleted once it is older than the retention: uploaded on 1 October 10:00, it is kept on 30 October
  and deleted by the run on 1 November.
- The daily scheduler job `encounter_source_file_retention` (03:10 Europe/Berlin,
  `DeleteExpiredEncounterSourceFilesMessage`, `EncounterSourceFileRetention`) deletes the files and
  stores the date in `encounter_import.source_file_deleted_at`. It is recorded in `job_run` with the
  counters `deleted_files`, `missing_files`, `failed_deletions` and `retention_days`
  ([messenger-monitoring.md](../../05-operations/messenger-monitoring.md#scheduler-jobs-in-the-run-log)).
- Imports with a pending or running run are left for the next day. A file that is already gone is
  marked as deleted; a failed deletion is logged and retried the next day.
- Manual run: `php bin/console app:encounter:delete-expired-source-files [--apply]` (lists the files without `--apply`) (import ids only;
  not recorded as a job run).
- Afterwards the detail page shows "File deleted on …"; download and reprocess are no longer offered
  and refused. The import record, its report, rejects and the imported encounters stay.
- Files recognised as raw HIS exports or with identifying content are deleted by the import at once,
  with the date of that run.
- Allocation and closure imports are not affected.

**Monitoring**: every attempt is recorded in `job_run` as job `encounter_import` with the row counters,
also when Messenger gives up after retries; there are no thresholds until runs have been measured
([observability-sentry.md](../../05-operations/observability-sentry.md#imports), #1070).

**Afterwards**: a successful run with new visits dispatches `EncountersImported` (hospital, import, anchor
days of the inserted visits); the matcher reruns those days ([Matching](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching.md)).

## Key change

Implemented in #1050 (ADR 027). Page `/hospitals/{id}/edit/encounter-key` ("Change pseudonym key"), linked
from the encounter section of the hospital edit pages for the hospital owner and administrators
(`EncounterAttribute::CHANGE_KEY`, beta role required). Users with an encounter grant, also `UPLOAD`, get
403.

The page explains in a few sentences what the key file is for (recognising visits again without the
server learning who the patient is), when to change it (only if the key file was lost or may have been
seen by unauthorised people) and what follows: everyone needs the new key file, and visits uploaded so
far can no longer be matched with new uploads. The person then chooses **delete** (shows how many
encounters and imports go; afterwards any period can be uploaded again) or **keep** (only upload new
periods afterwards, otherwise visits are counted twice, because the new key gives them other fingerprints
and duplicate detection works only within one generation) and types the hospital name exactly in a red
confirmation box. The button stays disabled until the name matches (`encounter-key-change` Stimulus
controller; the server checks the name again). The button opens a confirmation modal (the shared `Modal`
component, as for deleting an import) that names the consequence of the chosen option; its button submits
the form. The "delete" texts also name the IVENA links (automatic or confirmed) and the
review decisions (confirmed or rejected) of the hospital that go with the visits.

Flow (`EncounterKeyChanger`, one transaction holding the key state lock that the import commit takes):

1. Refused when a key change of the hospital is already in progress.
2. `key_change_in_progress` is set, `key_generation` incremented, the active check value moved to the
   retired values (`active_check_value` becomes empty). The audit entry of `encounter_key_state` carries
   the intent `encounter.key.changed` with `option`, `previous_generation` and `generation`.
3. Imports uploaded with the old generation can no longer write: a queued run fails before it starts, a
   running one in its commit, both with `key_generation_changed` and without data ([Import](#import)).
   A file carrying a retired check value is rejected with `key_check_retired`.
4. **keep**: the change ends in the same transaction. Existing visits keep their `visit_uid` and
   generation; their links stay effective. Old imports stay listed; a reprocess fails with
   `key_generation_changed` and keeps their visits.
   **delete**: `DeleteEncounterDataAfterKeyChangeMessage` is queued in the same transaction (worker,
   queue `low`). The worker deletes every encounter import of the hospital with an earlier generation
   through `ImportDeletionService`: visits with links and review decisions, rejects, report, suspected
   duplicates, source and reject files. Imports of attaching schemas go first, `ed_visit` imports last
   (ADR 037), so attached records do not block them; an import that is still refused stays complete with
   its old generation, as with "keep", and is logged (`encounter.key_change.import_refused`). An import
   that is still running is retried after a minute
   (Messenger retry strategy of the transport, at most three times; then the message is in the failed
   transport and the change stays in progress until it is retried). Afterwards it ends the change under
   the audit intent `encounter.key.change_completed`. Uploads stay refused until then.
5. The next upload registers the check value of the new generation.

Administrators get `admin.encounter_key_changed` (hospital, username, new generation, option) once per
hospital and generation ([notifications](../notification/README.md#notification-types)).

## Population

Self-presenters and EMS arrivals without IVENA link are part of the pilot population on purpose.
Two separate attributes describe each encounter:

| Attribute | Values | Source |
|---|---|---|
| Arrival route | EMS, self-presenter, unknown | derived from the documented `arrival_mode` of the clinical export |
| IVENA link | linked (automatic), linked (confirmed), not linked | matching |

Arrival route mapping (`ArrivalRoute::fromArrivalMode()`, stored as `encounter.arrival_route` so queries
can filter on it; a check constraint keeps it consistent with `arrival_mode`):

| `arrival_mode` | ORBIS `Transport` | Arrival route |
|---|---|---|
| `ambulance` | `RTW` | EMS |
| `patient_transport` | `KTW` | EMS |
| `physician_vehicle` | `NAW/NEF/ITW` | EMS (a special case, usually an RTW with an emergency physician) |
| `self` | `Ohne` | self-presenter |
| `other`, empty | `Anderes`, empty | unknown |

A missing link says nothing about the arrival route. EMS arrivals without an allocation are normal.
Overviews cross both attributes, for example "EMS arrival, not linked".

## Access

| Action | Needs |
|---|---|
| Pilot pages and navigation | `ROLE_ENCOUNTER_BETA` (inherited by `ROLE_ADMIN`) |
| Upload | beta role + encounter grant `UPLOAD` on the hospital, or `ROLE_ADMIN` |
| Key change | hospital owner or `ROLE_ADMIN` (no grant action allows it) |
| Match review | beta role + encounter grant `REVIEW` (implies `VIEW_CASES`), or `ROLE_ADMIN` |
| Match validation: draw samples, record verdicts, read the report | beta role + encounter grant `REVIEW`, or `ROLE_ADMIN` |
| Case-level views, case card on an allocation, visit list and visit detail page | beta role + encounter grant `VIEW_CASES`, or `ROLE_ADMIN` |
| Open proposals (state "proposal pending") and links into the match review on the visit list and detail page | beta role + encounter grant `REVIEW`, or `ROLE_ADMIN` |
| Assignment conflicts of attaching schemas: view and decide (#1274, #1307) | beta role + encounter grant `REVIEW`, or `ROLE_ADMIN` |
| Filter "Linked encounter" and column "Encounter" in the Explore allocation list (#1203) | beta role + encounter grant `VIEW_CASES` (or `REVIEW`) for at least one hospital, or `ROLE_ADMIN`; rows and cells only for those hospitals ([explore-allocation-list.md](../allocation/explore-allocation-list.md#filters-and-columns-of-other-contexts)) |
| Explore tiles of further encounter schemas | beta role + encounter grant `VIEW_CASES` (or `REVIEW`) for at least one hospital, or `ROLE_ADMIN`; the target page checks the hospital |
| Descriptive aggregates of the own hospital | beta role + any encounter grant + `STATISTICS`, or `ROLE_ADMIN` |
| View or download a retained upload file | beta role + encounter grant `UPLOAD` on the hospital, or `ROLE_ADMIN` |
| Reprocess a retained upload file | beta role + `UPLOAD`, or `ROLE_ADMIN` (shows no file content) |
| Delete an encounter import | beta role + `UPLOAD`, or `ROLE_ADMIN` |
| Manage encounter grants of a hospital | hospital owner or `ROLE_ADMIN` |
| Import status, counts, reject codes, match diagnostics without case details or file content | `ROLE_ADMIN` |
| Encounter list in the back office: links to allocations and records, without case key, age and gender (#2698) | `ROLE_ADMIN` |
| Plausibility table: edit problem areas, review, activate, retire and delete snapshots (points only, no case access) | beta role + `ROLE_ENCOUNTER_CATALOG_REVIEWER` (inherited by `ROLE_ADMIN`) |

Hospital ownership and hospital grants do not imply an encounter grant. `ROLE_ADMIN` holds every
grant action on every hospital without a stored grant; an administrator impersonating a user has that
user's rights only. Every row
needs `ROLE_ENCOUNTER_BETA` first, including grant management and the key change, so a hospital owner
needs the beta role to manage encounter grants.

Implemented in #1046:

- Pilot entry page `/encounter` with a navigation entry for the beta role. Removed in #1128: review,
  validation and the data preparation tool are Tools ([below](#tools-section)), `/encounter` redirects to
  `/tools`, and My Hospitals shows "Encounter data" on the cards of the hospitals whose encounter analysis
  the user may open.
- Grant management at `/hospitals/{id}/edit/encounter-access`, linked from the hospital edit pages.
  Candidates are the owner (who can grant themselves case access) and users with a hospital access
  grant. Removing someone's hospital access, or changing the owner, removes their encounter grant.
- `EncounterVoter` with the attributes in `EncounterAttribute`; later steps check them on the hospital
  of the requested object. Downloads of upload files are audited like every import source file download.

Details:
[ADR 028](../../02-architecture/decisions/028-encounter-access-grants.md),
[permission-model.md](../../02-architecture/permission-model.md#encounter-grants).

## Encounter list in the back office

Admin → Encounter data → Encounters (`/admin/encounters`, #2698) lists the encounters of all hospitals, newest
anchor first. It only reads: it shows how each encounter is linked, so an administrator can check the case hub without
opening the clinical records. It shows nothing that is not already stored.

- Columns: ID, hospital, anchor time, the IVENA allocation (empty without one), the assignment, when it was assigned,
  and the records as one badge per schema with its count. "Automatic" means the assignment has no account: the
  matching assigned it, or the account that assigned it by hand was removed since (`allocation_assigned_by_id` is set
  to `NULL` then). An encounter without records says so; the daily cleanup removes it. An encounter whose records
  come only from schemas without a count shows "—".
- Filters: hospital, with or without allocation, anchor period, without records. The last one uses the same check as
  the cleanup (foreign keys to `encounter`, [Model](#model)).
- Detail page: the same fields and a link to the records page of the first schema that has one
  (`EncounterLinkProviderInterface`).
- Not shown: case key (pseudonym), age and gender.

Schemas add their badges with `EncounterRecordCountProviderInterface` and their back office pages to the submenu
Data → "Encounter data" through the navigation tree (`Menu::ADMIN_GROUP_ENCOUNTER_DATA`, #2719); see
[extension-points.md](../../02-architecture/extension-points.md#encounter-record-counts). The ED visit plugin counts
its visits and adds its MTS diagrams and indicators to that submenu itself (#2464).

## Matching

Described in the docs of the ED visit plugin: [matching.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching.md).

## Plausibility table

Described in the docs of the ED visit plugin: [plausibility.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/plausibility.md).

## Match review

Described in the docs of the ED visit plugin: [match-review.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/match-review.md).

## Match validation

Described in the docs of the ED visit plugin: [match-validation.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/match-validation.md).

## Statistics in the pilot

Described in the docs of the ED visit plugin: [statistics.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/statistics.md).

## MTS glossary

Described in the docs of the ED visit plugin: [mts-glossary.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md).

## Synthetic data

Described in the docs of the ED visit plugin: [sample-data.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/development/sample-data.md).

## Tools section

Since #1128 the interactive encounter workflows are tools ([ADR 031](../../02-architecture/decisions/031-tools-section-and-tool-registry.md)),
listed for `ROLE_ENCOUNTER_BETA` with a beta badge: match review, validation and plausibility table by
`EncounterToolProvider` of the ED visit plugin, the data preparation tool and the assignment conflicts by the core
(`DataPrepToolProvider`, `AssignmentConflictToolProvider`, so they stay without the plugin). Names and
naming rules: [tools.md](../tools.md).

| Tool | Route | Path |
|---|---|---|
| ED match review | `app_tools_encounter_review` | `/tools/encounter-review` (data pool per hospital), `/tools/encounter-review/{id}/…` |
| ED match validation | `app_tools_encounter_review` with `mode=validation` | the same entry with the validation counts per hospital, linking to `/tools/encounter-review/{id}/validation` |
| Encounter data preparation | `app_tools_data_prep` | `/tools/data-prep`, `/tools/data-prep/key`, `/tools/data-prep/local-map`, `/tools/data-prep/download` |
| Assignment conflicts (#1274, #1307) | `app_tools_encounter_assignments` | `/tools/encounter-assignments` (data pool: open conflicts, records left unassigned for now and newest open conflict of each hospital with grant `REVIEW`; administrators: every hospital with conflicts; #1402), `/tools/encounter-assignments/{id}` (DataTable with two tabs: open ambiguous and contradictory records of attaching schemas with their candidates, each linking to its detail page `/tools/encounter-assignments/{id}/conflicts/{pendingId}` with the two decisions, and, read only, the records left unassigned for now; each the newest 200, #1402), `POST /tools/encounter-assignments/{id}/conflicts/{pendingId}/assign\|defer` (`app_tools_encounter_assignments_decide`) |
| PZC × MTS plausibility table (also needs `ROLE_ENCOUNTER_CATALOG_REVIEWER`, [above](https://github.com/nplhse/cois-ed-visit/blob/main/docs/plausibility.md)) | `app_tools_encounter_plausibility*` | `/tools/encounter-plausibility`, `…/areas/new`, `…/areas/{code}/edit`, `…/areas/{code}/delete`, `…/snapshots/{id}`, `…/snapshots/{id}/{activate,retire,delete}` |

There is no encounter entry in the main navigation anymore: descriptive figures are in Statistics
(`/statistics/encounter-analytics`), the MTS glossary and the case card in Explore, the upload in Import and
grants in the hospital edit pages. `EncounterMyHospitalActionProvider` adds "Encounter data" (link to the
analysis of that hospital) to the My Hospitals cards of the hospitals in `AggregateHospitalScope`; a
hospital with an encounter grant but outside My Hospitals (no hospital permission) gets no button.

The old paths under `/encounter…` redirected to their tool routes until v0.3; since v0.4-beta they answer 404
(#1160). `/data-prep/latest.json` (`app_encounter_data_prep_latest`) is called by the downloaded tool and stays
where it is.

## Governance

Before the first real upload the pilot hospital documents the data flow:
[governance.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/governance.md).

## Steps

| Issue | Step |
|---|---|
| #1044 | ADRs and documentation |
| #1045 | ORBIS visit fingerprint |
| #1046 | Context skeleton, beta role, encounter grants |
| #1047 | Data model and import lifecycle |
| #1048 | Encounter import |
| #1049 | Source file retention |
| #1050 | Key change |
| #1051 | Data preparation tool v1 |
| #1052 | Synthetic encounter data |
| #1053 | Matcher v1 |
| #1054 | Match review |
| #1055 | Descriptive pages and case card |
| #1056 | MTS glossary |
| #1057 | Match validation |
| #1058 | IVENA case number in encounter sources (after the pilot) |
| #1130 | Tool landing page and local map editor |
| #1136 | MTS plausibility (umbrella): #1152 ADRs, #1082 catalog in the database, #1153 plausibility table, #1154 matcher `1.2.0`, #1155 learning job, #1156 analyses, #1157 catalog distribution |
| #1178 | Visit detail page and visit list per hospital |
