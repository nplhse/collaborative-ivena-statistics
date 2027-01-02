# Import workflow

## Overview

Imports process CSV data asynchronously via Symfony Messenger.
Upload/dispatch is separated from processing in the worker.

## What data is imported?

- Allocation records
- MCI/MANV-related rows
- Closure intervals, when the upload is a closure list ([closure-import.md](closure-import.md))
- Encounters (ED visits) from canonical `ed_visit` files (`ImportType::ENCOUNTER`), with the encounter beta
  role and grant `UPLOAD` ([encounter README](../encounter/README.md#import))
- Rejected rows are recorded as rejects

Source: CSV or plain-text files (`.csv`, `.txt`) uploaded through the import UI.

Excel files (`.xls`, `.xlsx`) are **not** supported. The importer reads rows via `SplCsvRowReader`; users must export spreadsheet data as CSV first.

The reader accepts UTF-8 (with or without byte order mark), ISO-8859-1 and the DOS code page CP850 (`EncodingDetector`;
a file that is not UTF-8 counts as CP850 when its first 8 KB spell more German umlauts in CP850 than in ISO-8859-1,
#2653), and LF, CRLF or CR
line endings. A file that ends its lines with CR only (classic Mac, some macOS tools; #2338) is recognised by its first
line break (`SplCsvStreamFactory::usesCrLineEndings()`, first 8 KB) and read through the stream filter
`CrLineEndingFilter` after the conversion to UTF-8, which turns every lone CR into LF; a CR at the end of a read chunk
waits for the next chunk, so a CRLF is never split. Files with LF or CRLF are read unchanged. The filtered stream is
never rewound, because the filter keeps state between chunks.

## Who may upload

The upload form (`/import/new`) is only offered to users who can submit it (#1351). `ImportUploadTargets` lists, per import type, the hospitals the user may upload to; the form offers only those hospitals and types, the type field shows only the types allowed for the chosen hospital (Stimulus controller `import-type-fields`), and the controller checks the submitted combination again. A participant without any upload right is sent to the import list with a notice.

**Upload authority** (#1565, key points A1/A2): before the first upload for a hospital the person confirms "I am
authorised to upload data for this hospital." The checkbox appears only for a selected hospital without a stored
confirmation (option attribute `data-needs-upload-authority`, shown by `import-type-fields`; without JavaScript it is
always shown) and the controller refuses the upload without it. A hospital assignment request approved with the import
permission already stores it when the requester ticked the same sentence in the request
([hospital-assignment-requests.md](../allocation/hospital-assignment-requests.md)). The confirmation is stored in the same flush as the
import as a `TermsAcceptance` of kind `upload_authority` with the hospital and the terms version in force
(`UploadAuthority` in `Allocation/Application/Hospital/UploadAuthority`, called by Import because Import may not use
User). It is asked again per hospital after `APP_TERMS_VERSION` is raised, unless the person renewed it on the terms
acceptance page at login; while the variable is empty any stored confirmation counts. Administrators upload as operators and are never asked. It applies to every import type; the
encounter checkbox of #1563 still comes on every encounter upload.

Links to the form use the same source: the import list and the dashboard ask `IMPORT_CREATE` (any type); the empty states of the allocation list, the Analysis Explorer and the reports, and the onboarding step "Start your first import", ask `ImportUploadTargets::canUpload($user, ImportType::ALLOCATION)` because they offer an allocation import; the data preparation guide asks for `ImportType::ENCOUNTER`. My Hospitals and the hospital detail page show the upload link per hospital with `HospitalPermission::Import`, which is the same rule for allocation imports. The welcome mail and the monthly reminder link the form only for hospital owners, who always have that permission. Rules: [permission-model.md](../../02-architecture/permission-model.md#voters).

## Upload validation

Rejected uploads are caught **before** dispatch to the worker. Validation runs in three layers:

1. **Form constraint** — `ImportSourceFile` on the file field in `ImportCreateType` (Symfony Validator).
2. **Controller guard** — `NewImportController::rejectUnsupportedImportFile()` adds a field error when the form is submitted but not yet fully validated (defensive duplicate of the guard logic).
3. **Upload service** — `FileUploader::resolveExtension()` rejects Excel extensions and guessed Excel types as a last line of defence.

Shared rules live in `ImportAllowedFileTypes` and `ImportUploadGuard`:

| Check | Result |
|---|---|
| Extension `.xls` / `.xlsx` | Rejected with `validation.import.excel_rejected` |
| Extension other than `.csv` / `.txt` | Rejected with `validation.import.file_extensions` |
| Allowed extension but content MIME not in `EXTENSION_MIME_MAP` | Rejected with `validation.import.file_mime_types` |
| Spreadsheet content MIME on a `.csv` file | Rejected as Excel (`validation.import.excel_rejected`) |

The file input uses `accept=".csv,.txt"`. Windows may report CSV exports as `application/vnd.ms-excel`; that MIME is mapped to `.csv` when the extension is allowed.

User-facing messages are in the `validators` domain (`validation.import.*`); help text on the form uses `label.import.helpFile` in the `import` domain.

## Shared source files

Allocation and closure imports with the same content share one stored file (#2648, ADR 055). Every upload is stored
first, and the submission leads to the processing page without waiting for other imports (#3275). When the worker
starts to process the import, `ImportFileSharing::useFileOfOlderImport()` compares the SHA-256 checksum
(`import.file_checksum`) with the older imports of the same type whose raw data is still there. When one of their files
still exists, the import refers to it from then on (`import.file_path`), and its own file is deleted (log
`import.upload.duplicate_discarded`, with the id of this import) unless another import uses it. So the first file
stays, and the later copy goes. There is no time window: any such stored file counts. The import itself stays, so the
same file uploaded twice for the same hospital still gives two imports. An import for another hospital starts with a
copy of the source file and is treated the same way. Encounter uploads are never shared; their files follow their own
deletion rules ([encounter README](../encounter/README.md#upload-file-retention)). Files stored twice before #2648 stay
until the newer import is processed again.

A stored file is used by every import with its path whose raw data has not been removed. It is deleted only when the
last of them goes: [deleting an import](#deletion-cleanup) (also through hospital data removal) and the
[raw data retention](../../05-operations/import-raw-data-retention.md) keep a file that another import still uses. The
import page names the other imports of the file (linked when the user may view them, otherwise counted), and the
delete dialog says that the file stays.

The worker, the deletion of an import and the raw data retention check for other users of a file, change the database
and delete the file under one application-wide lock (`ImportFileSharing::whileLocked()`, #3275). Otherwise a file
could be deleted while another import starts to use it. Whoever finds the lock taken waits and then continues; creating
an import does not need the lock. It is a PostgreSQL advisory lock (`app.lock.store`), so it applies to the web
application and all workers.

## Background upload

The file field of the upload form is a drop area around the native file input (#977). Selecting or dropping a file uploads it at once, while the user fills in the rest of the form; the submission then sends only a token. Without JavaScript the form is the plain file upload it was before.

1. **Upload:** the Stimulus controller `import-upload` posts the file to `POST /import/upload` (`app_import_upload`, `PendingImportUploadController`). The endpoint needs `ROLE_PARTICIPANT`, `IMPORT_CREATE`, the CSRF token `import_upload` and the rate limit `import_upload` (60 per hour per user and IP). It applies the same file checks as the form (`ImportSourceFile`, `ImportUploadGuard`, `app.imports_max_size`) and answers `201` with `{token, name, size}`, or `422` with the message. No import is created.
2. **Storage:** `PendingImportUploadStore` keeps the file outside `public/` under `var/imports/pending/<user id>/<token>.upload`, with `<token>.json` next to it (client name, MIME type, size, time). The token is 128 random bits and is only looked up in the folder of the current user, so it cannot reach another user's file or an arbitrary path. Storage measurement counts the folder as imports.
3. **Submission:** the hidden field `uploadToken` carries the token. A `PRE_SUBMIT` listener of `ImportCreateType` puts the stored file into the file field as an `UploadedFile`, so every constraint, the controller's permission and type checks, the extension hooks and the move into the import storage run exactly as for a direct upload. A file sent with the form wins over a token; a foreign or expired token leaves the file field empty. Moving the file consumes the token: a second submission with the same token finds no file and gets `validation.import.upload_consumed` instead of a second import.
4. **Form errors:** when another field is invalid, token and file stay; the form shows "Already uploaded: <name>" and the user does not upload again.
5. **Client behaviour:** a newer selection aborts the older request and ignores its late answer; the replaced upload is deleted (`replaces`), "Remove" deletes it (`POST /import/upload/{token}/discard`). Submitting during the transfer shows a waiting note and submits when the upload is done; the submit button is disabled after the first submission. A failed upload keeps the file in the input (so the plain submission still works) and offers "Try again" unless the server rejected the file.
6. **Cleanup:** the hourly scheduler job `import_pending_upload_purge` deletes pending files older than 24 hours (`PendingImportUploadStore::RETENTION_HOURS`, by file time), metric `deleted_files` ([messenger-monitoring.md](../../05-operations/messenger-monitoring.md#scheduler-jobs-in-the-run-log)).

Automatic detection of the file format and preselection of the import type are not part of this; see #1005.

## Processing page and expected duration

After the submission the user is on `/import/{id}/processing`, which polls the status of the import. While the import is
not finished, the page shows how long the processing will probably take (#3365):

- **Estimate:** `ImportDurationForecastQuery` reads the last 50 successful runs (`completed`, `partial`) of the same
  import type. The estimate is the median processing time (`started_at` to `finished_at`) of the five runs with the most
  similar file size, shown in whole minutes, rounded up. With fewer than five runs there is no estimate.
- **Late:** the page says that the import takes longer than usual and that the data is stored safely. This text appears
  after twice the estimated time, but not before one minute; without an estimate it appears after five minutes. The
  time counts from the request of the current run, so it includes the time in the queue.
- **Limit:** the estimate does not include the time in the queue. One worker processes all messages one after another
  ([messenger workers](../../05-operations/messenger-workers.md)).

When an existing import is processed again, the import keeps the result of the previous run until a worker starts the new
one. `ImportCurrentStatus` therefore reports the import as pending while its current run is open, so the page waits for
the new run (#3451). The import list and the detail page still show the previous result during that time.

## Import options and the target hospital override

The upload form has an **Options** section below the file field, right above the submit button (#1352). It lists only the options the current user can use in the current environment and is missing when there is none. A quiet toggle with a chevron opens it, like an accordion; it starts collapsed and opens on its own when an option is set or has a validation error. The fields of other contexts' import types (for example the encounter fields of `ed_visit`) keep their own fieldset.

Options are registered in one place, `ImportCreateType::OPTIONS`: an unmapped checkbox with label, help and a voter attribute. An option the voter does not grant is not added to the form, so a posted value is an extra field and the form is invalid; the controller asks the same attribute before it uses the value.

The first option is **Override target hospital** (#878). It lets a real allocation or closure export be loaded into a fictional demo hospital and is recorded on the import (`hospital_override`, `hospital_override_source_label`).

- Available in `dev` and `demo` (`ImportHospitalOverride`), never in `prod` or `test`; tests switch it on by replacing that service.
- Right: `ImportCreateVoter::OPTION_HOSPITAL_OVERRIDE`, granted to everyone who may upload to the selected hospital (without subject: to at least one hospital). Form and controller use it; the asynchronous closure handler has no user and only checks the environment.
- Allocations are always stored on the selected hospital; the file's `Krankenhaus-Kurzname` is not compared, so the flag only records the intent.
- Closures: the flag lets a single file hospital name that matches another catalog hospital pass (details: [closure-import.md](closure-import.md#target-hospital-override-dev-and-demo)).
- Permissions, validation, duplicate handling and reference resolution do not change. Outside `dev` and `demo` the option does not exist and a stored flag has no effect.
- These imports are real operational data, not synthetic data; the synthetic data generator never replaces them. In the demo the Options section warns that such an import contradicts the "all data is synthetic" banner ([ADR 023](../../02-architecture/decisions/023-demo-environment.md#real-exports-through-the-target-hospital-override)).

## Technical flow

1. Create import in the UI (file + context; the file may arrive earlier as a [background upload](#background-upload))
2. Store file under `var/imports/...`
3. Register a new [import run](import-runs.md) (`ImportRun`, status `queued`) and point `Import::currentRunId` to it
4. The UI, or `app:import:start <IMPORT_ID>` for the import's type, dispatches the matching message with the run id
5. `ImportAllocationsMessageHandler` / `ImportClosuresMessageHandler` / `ImportEncountersMessageHandler` (Encounter context) processes the file in the worker; every commit checks that the run is still current
6. The run ends exactly once; the winner emits `ImportCompleted` or `ImportFailed` (with `runId`)
7. Trigger downstream statistics rebuild

## Core components

- `StartImportCommand`
- `ImportStartDispatcher`
- `ImportAllocationsDispatcher`
- `ImportClosuresDispatcher`
- `ImportEncountersDispatcher` (Encounter context, registered through the `import.workflow_dispatcher`
  [extension point](../../02-architecture/extension-points.md#import-workflow-dispatchers))
- `ImportAllocationsMessageHandler`
- `ImportClosuresMessageHandler`
- `ImportRunLifecycle`, `ImportRunCommitGuard`, `ImportRunErrorClassifier` (see [import-runs.md](import-runs.md))
- `AllocationImporter`, `ClosureImporter`, `SingleShortNameAssigner`, `ShortNameRowCheck` (which rows belong to the hospital,
  by their [IVENA short name](../allocation/hospital-short-names.md#checking-import-rows), #2647, #2669, #3404)
- `RuleBasedRowTypeDetector`
- `ImportRequeueBatchOrchestrator`
- `ImportAllowedFileTypes`, `ImportUploadGuard`, `ImportSourceFile` / `ImportSourceFileValidator` (upload validation)
- `FileUploader` (store file under `var/imports/...`)

## Audit during import

`ImportAllocationsMessageHandler::__invoke()` suppresses per-row Doctrine audit entries for bulk import entities via `ImportRunSuppressedAuditClasses`:

- `Allocation`
- `Assessment`
- `IndicationRaw`
- `ImportReject`
- `MciCase`

The `Import` entity itself remains audited (status updates and run intents such as `import.run.started` / `import.run.finished`).

Assessments are created when a CSV row has valid ABCD values (`AllocationAssessmentResolver`). Empty placeholders (`A-`, `B-`, …) skip assessment creation entirely.

Why import-generated assessments are not audited: [../../05-operations/audit-log-maintenance.md](../../05-operations/audit-log-maintenance.md).

## File layout pre-check

Before any row of an allocation or closure import is mapped, `ImportFileStructureCheck` reads the source file once
(#1005). The reader pads or cuts every record to the header length, so a layout the importer does not understand would
otherwise turn into thousands of meaningless rejects. The run fails with `format_unsupported` when

- a required column is missing (`ImportFileStructureCheck::requiredHeaders()`; the columns of required values, present
  in every allocation and closure export on the production mirror), or
- at least 10 % of the records, and at least 10, have another column count than the header.

Single broken records stay below that threshold and become rejects as before. The check runs like the other
preconditions (`ImportFileStructureGuard`): before the rows of an earlier run are removed, so a failed reprocess keeps
them. The facts go into one reject (`FORMAT_UNSUPPORTED | Unsupported file layout | missing columns … | records …
| header columns … | records with another column count … | first at record …`, records counted with the header as
record 1), which shows in the reject list of the import. Empty files keep the existing `no_rows` result.

The same read records the [format profile](format-profile.md) of the file on the import (#1993), whether the check
passes or not.

### Ignored columns

Allocation exports carry many columns the importer leaves out on purpose
(`ImportFileStructureCheck::KNOWN_IGNORED_HEADERS`, #2331). The format profile does not list them as unknown. By
normalized header name:

- hospital address and supply area: `krankenhaus`, `khs_versorgungsgebiet`;
- derived calendar fields: `datum`, `uhrzeit`, `erstellungsdatum`, and `tag_`, `wochentag_`, `monat_`, `monatsname_`,
  `jahr_`, `stunde_` and `minute_` each of `erstellungsdatum` and `eintreffzeit`;
- facility, practice and accessibility fields: `art_der_einrichtung`, `typ`, `partnerpraxisnummer`, `praxis_typ`,
  `praxis_art`, `praxis_kooperationsform`, `praxis_oeffnungszeiten`, `barrierefreiheit`,
  `bemerkungen_zu_barrierefreiheit`, `mehrsprachigkeit`;
- identifiers and personal references, never read: `disponent`, `funkrufname`, `funkrufname_leitstelle`,
  `kfz_kennzeichen`, `kis_nr`, `leitstelle_tel`, `vak_nr`, `vak_nr_leitstelle`, `plt_nr`, `transportnummer`,
  `masterfall_id`, `smed_url`;
- process and clinical fields that no analysis uses yet: `fms_status_0`, `fms_status_3`, `fms_status_4`,
  `fms_status_7`, `fms_status_8`, `transportbereit`, `transportprioritaet`, `patientenankunft`, `bestaetigt_am`,
  `alarmierungsbestaetigung`, `qualifiziert_gesichtet`, `assessment_vorhanden`, `pzc_synonym`, `pzc_text`,
  `manv_abschnitt`, `manv_patientenablage_zeitpunkt`, `arztbegleitung_notwendig` (older exports:
  `arztbegleitung_erforderlich`), `gewichtsklasse`, `polizeibegleitet`, `patienten_uebergabepunkt_puep`,
  `schockraum_2`, `schockraum_art`.

Reading one of them later is a change of its own; the list only says that a column is known.

## Allocation rows: incomplete source values

Some IVENA exports leave fields empty (#127). The allocation mapper and `AllocationRowDTO` handle them as follows:

- **Age 0** is a valid age (infants under one year, mostly paediatrics); the accepted range is 0–99. MCI rows use the
  same range.
- **No department, but a speciality:** the row gets the most general department of its speciality
  (`DepartmentFromSpecialityFallback`): Innere Medizin → Allgemeine Innere Medizin, Neurologie → Neurologie,
  Kinder- und Jugendmedizin → Kinderheilkunde, Urologie → Urologie, Neurochirurgie → Neurochirurgie,
  Hals-Nasen-Ohrenheilkunde → Hals-Nasen-Ohrenheilkunde, Psychiatrie und Psychotherapie → Psychiatrie. Surgery and
  gynaecology/obstetrics are left out on purpose, because their sub-specialities differ too much; such rows stay
  rejected. In department statistics these cases count towards the general department. MCI rows use the same
  fallback (#2035); an MCI row whose department cannot be derived is not rejected but keeps no department, because the
  department is optional for MCI cases.
- **Arrival before the allocation time** (the allocation was entered after the patient arrived, #1980): the row is
  imported with both times as recorded, at any distance. Its transport time counts as missing in the statistics
  ([Transport time](../statistics/statistics-filter-and-scope.md#transport-time-1787)). MCI rows are imported the same
  way; MCI cases have no transport time statistics.
- **Still rejected, with a message that names the cause** (`import.reject.*` in the `validators` domain): no valid
  PZC (urgency and indication code are derived from it), no indication text, and no department that can be derived.

### Values of other federal states

Exports from outside Hesse fill some columns differently (first seen in an export from Bavaria):

- **Transport type:** the vehicle types `RTW`, `KTW`, `NAW`, `ITW` and `MZF` count as ground transport, like `Boden`.
- **Infection:** `I-` means "not infectious" and is stored as no infection, like `k.A.` and `Keine` (#3413). MCI rows
  use the same rule.
- **ABCD:** the levels carry a number (`A1-Frei`) and other names. They are stored as the existing levels:

| Column | Value in the export → stored level |
|---|---|
| Airway | `A1-Frei` → free, `A2-Gefährdet` → at risk, `A3-Gesichert` → intubated |
| Breathing | `B1-Unbeeinträchtigt` → spontaneous, `B2-Beeinträchtigt` → insufficient, `B3-NIV` → NIV, `B3-INV` → invasive |
| Circulation | `C1-Stabil` → stable, `C2-Stabil nach Therapie` and `C3-Katech.` → stable with medication, `C4-Instabil unter Therapie` → unstable |
| Disability | `D1-Wach` → awake, `D2-Getrübt` → GCS below 15, `Bewusstlos` → GCS below 9, `D4-Sed/Nark` → anesthetized |

  Some levels are only the closest match: `A3-Gesichert` can also be a supraglottic airway, and `D4-Sed/Nark` can also be a
  sedation. An unknown value is logged and stored as no level.
- **Empty columns for physician, ventilation and CPR** are derived for allocations. A recorded value always wins, also
  a recorded "no":

| Flag | "Yes" when its column is empty and |
|---|---|
| With physician | the transport type is `NAW` |
| Ventilated | Breathing is `B3-INV` or `B3-NIV` |
| CPR | the normalized indication has code 131 to 134, and the transport type is `RTW`, `KTW` or `NAW` |

The first two rules are in `FlagsFromOtherColumns`, the CPR rule is in `AllocationCprFromIndicationResolver`. The CPR rule
does not apply to `Boden` and `Luft`, because these exports record CPR and an empty column means "no". An indication text
without a normalized indication gives "no" until it is assigned and the import is reprocessed. The application does not
store whether a "yes" was recorded or derived. MCI rows keep an empty column as unknown. Shock and work accident cannot be
derived: an empty column is stored as "no".

Imports rejected before this change keep their rejects until they are reprocessed ([Reprocessing](#reprocessing)).

## Order and error handling

- Previous run data may be cleaned up before a re-run
- Missing file / invalid preconditions end the run as `failed` with a reason code and mark the import as failed
- Row-level business errors become rejects
- Allocation and closure rows whose IVENA short name is unknown or belongs to another hospital are skipped and counted on the
  import, not rejected ([hospital-short-names.md](../allocation/hospital-short-names.md#checking-import-rows))
- Non-retryable errors end the run as `failed`; retryable database errors (connection loss, deadlock, lock timeout) are rethrown so Messenger retries the run. Details: [import-runs.md](import-runs.md#errors)

## Deletion cleanup

When an import is deleted (UI, admin or a [bulk deletion](bulk-actions.md#delete-selected-imports) in the worker), `ImportDeletionService` removes:

- The import database record and its `import_run` history (database cascade)
- Related allocations, assessments, MCI cases, and projection rows
- Rows other contexts stored for the import, through `ImportDataRemoverInterface` implementations
  ([extension point](../../02-architecture/extension-points.md#import-data-removers)); today the encounters the import
  created ([encounter README](../encounter/README.md#model)) and the encounter links of its allocations or
  visits ([matching](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching.md))
- Batch-run history entries for that import
- The uploaded source file under `var/imports/...`, unless another import still uses it
  ([shared source files](#shared-source-files))
- The reject CSV file, if one was written during processing

A data remover can refuse the deletion (`ImportDeletionRefusedException`,
[extension point](../../02-architecture/extension-points.md#import-data-removers)). No remover of the application refuses today: since
#1300 encounters that still have records of other imports stay instead
([encounter README](../encounter/README.md#import)). The refusal paths are covered by a test-only remover
(`tests/Support/Import/RefusingImportDataRemover`, #2037). Nothing is removed then: the import, its data and its
files stay, and the reason is shown (import page and administration) or the import is skipped (bulk
deletion).

Reimports intentionally keep the source file; only result data from the previous run is cleared. See [batch-requeue.md](batch-requeue.md).

File paths are resolved and removed through `ImportFileStorage` (Symfony `Filesystem::remove()`). Failed deletions are logged as `import.file.delete_failed`.

## Reprocessing

An existing import can be processed again from its stored source file with **Reprocess import** on the detail page, or with `app:import:start`. Both register a new run; the handler removes the data of the previous run first, after calling the [rerun participants](../../02-architecture/extension-points.md#import-rerun-participants) in the same transaction. Details: [import-runs.md](import-runs.md#reprocessing-from-the-detail-page)

> **Hospitals with encounter data:** before the previous run's data is removed, the
> [rerun participants](../../02-architecture/extension-points.md#import-rerun-participants) keep what they need. The
> ED visit plugin keeps the manual IVENA link decisions (confirmed, rejected) and the match validation items of the
> import's allocations and restores them after the next successful run for the new allocation with the same key
> (hospital, IVENA case id hash, event data); the matcher recreates the automatic links
> ([ADR 050](../../02-architecture/decisions/050-carry-over-of-match-decisions-on-reprocess.md),
> [encounter README](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching-runs.md#carry-over-on-reprocess)). Decisions of allocations whose key changed
> are dropped; the import page shows how many were restored, dropped or ambiguous to people who may review the
> hospital's matches. Deleting an import still removes everything.

## Data coverage

At the end of each run the import stores which days its records cover, shown on the detail page with potential gaps. Details: [data-coverage.md](data-coverage.md)

## Upload cycle check

Hospitals upload at their own pace, so a missing upload cannot be judged by a fixed date (#770). The daily job
`import_cycle_check` (06:15 Europe/Berlin, `CheckImportCyclesMessage`) derives each participating hospital's usual
cycle from its own history and reports the hospitals whose next allocation upload is overdue.

- Only completed and partial allocation imports of the last `history_months` count, by upload time
  (`import.created_at`). Failed or cancelled imports and closure or encounter imports do not.
- The usual cycle is the median gap between these uploads, rounded to whole days and at least `floor_days`. The
  median keeps one long pause from stretching the cycle.
- An upload is overdue when the last one is more than `factor` cycles ago, and never before `minimum_days`.
- Hospitals that do not participate, or that have fewer than `minimum_imports` uploads in the window, are not judged.
  A hospital that stopped uploading more than `history_months` ago therefore drops out of the check.

**Chosen import rhythm** (#2101, [ADR 051](../../02-architecture/decisions/051-chosen-submission-rhythm.md)): a
hospital whose owner or an administrator chose a rhythm (`Hospital::$submissionRhythm`, on the edit page
*Participation*) is judged by the rhythm's fixed deadlines instead, in days since its last completed or partial
allocation import, looked up without the window (`ImportCycleReaderInterface::chosenRhythms()`):

| Rhythm | Expected cycle | Delayed after | Late (overdue) after |
|---|---|---|---|
| monthly | 30 | 45 | 90 |
| quarterly | 91 | 120 | 182 |
| yearly | 365 | 425 | 545 |

It is judged from its first such import on; `minimum_imports` and `history_months` only apply to the derived cycle.
Without any import it has no assessment. The derived cycle is still computed from the window as the *observed* cycle
(`ImportCycleAssessment::$observedCycleDays`) and shown in the badge tooltip; it does not change the status. Without a
chosen rhythm everything above applies unchanged.

Each overdue hospital is logged as `import.cycle_overdue` (warning, `import` channel) with `hospital_id`,
`days_since_last_import` and `expected_cycle_days` (with a chosen rhythm its expected cycle) only; a Sentry log alert turns it into a notification
([observability-sentry.md](../../05-operations/observability-sentry.md#alert-rules-sentry-ui)). The job run records
`hospitals_checked` and `hospitals_overdue`.

The admin hospital list and detail page show the import cycle as a badge (`ImportCycleMonitor`, `ImportCyclePolicy`,
`ImportCycleStatus`). The list shows the status only (details as a tooltip). The detail page has one row each for the
badge, the last import ("66 days ago"), the deadlines and where they come from ("From the chosen rhythm: delayed
after 120 days, late after 182 days" or "From the usual cycle of 31 days: …") and the observed cycle ("about every
31 days"); without an assessment the badge explains why and the rows show a dash:

| Badge | Colour | When |
|-------|--------|------|
| On track | green | Last upload at most `delay_factor` cycles ago (rounded down) |
| Delayed (n days) | yellow | More than `delay_factor` cycles, up to the overdue limit; admin list only, nothing is logged |
| Late (n days) | red | Overdue as above; the same hospitals the job logs as `import.cycle_overdue` |
| No regular cycle | grey | Participating, no chosen rhythm and fewer than `minimum_imports` uploads in the window |
| No import yet | grey | Participating with a chosen rhythm, but no completed or partial allocation import |
| — | – | Not participating |

The list can be filtered by this status (`ImportCycleStatusFilter`: on track, delayed, late, or no assessment, which
keeps participating hospitals without a badge status) and by the chosen rhythm.

The card "Active hospitals" of the admin dashboard and the platform figure of the data import reminder count the
hospitals on track or delayed, plus hospitals without an assessment that imported successfully in the last 30 days
([kpi-aggregation.md](../kpi/kpi-aggregation.md#admin-kpi-row), #2111).

Settings under `app.import.cycle` (bundle defaults, override in `config/packages/app.yaml`):

| Key | Default | Meaning |
|-----|---------|---------|
| `factor` | `3` | Overdue after this many usual cycles |
| `delay_factor` | `1.5` | Shown as delayed after this many usual cycles (admin badge only) |
| `floor_days` | `7` | Lowest usual cycle, so frequent uploaders are not flagged after a few quiet days |
| `minimum_days` | `30` | Never overdue before this many days |
| `minimum_imports` | `4` | Fewer uploads in the window: not judged |
| `history_months` | `12` | Window the cycle is derived from |
| `rhythms.<rhythm>.expected_days` / `delayed_after_days` / `overdue_after_days` | see the table above | Fixed deadlines for a chosen rhythm (`monthly`, `quarterly`, `yearly`); `delayed_after_days` must not exceed `overdue_after_days` |

Example: uploads on 1 July, 1 August, 1 September and 1 October have gaps of 31, 31 and 30 days. The usual cycle is
31 days: the badge shows "On track" up to 46 days after 1 October (1.5 × 31 = 46.5), "Delayed" from 47 days on
(17 November) and "Late" from 94 days on (3 January), when the job also reports the hospital.

## Source file download

Administrators and the owner of the import's hospital can download the original uploaded file from the import detail page (`/import/{id}`), for example to keep a copy before the hospital leaves the platform (#1569). The file is served through `DownloadImportSourceFileController` at `/import/{id}/source-file` — not via a public path under `var/imports/`.

- Access requires `ImportVoter::DOWNLOAD_SOURCE`. For allocation and closure imports it is granted to `ROLE_ADMIN` and to the hospital owner. It is not granted to the creator of the import or to other users with grants, because source files hold the IVENA free text and the case number in clear. An import created with "import for another hospital" is marked (`import.copied_from_other_hospital`) and grants its file only to `ROLE_ADMIN` and to a hospital owner who created the copy: it uses the complete file of the original import, with the rows of the other hospitals (#3287). Only the uploader of the original file can create a copy, so this owner knows the file (#3403). For encounter imports it is granted to users with the encounter grant `UPLOAD` (or `ROLE_ADMIN`) while the file is kept ([encounter README](../encounter/README.md#upload-file-retention)).
- The download link is shown only when the voter grants access and the file is still stored; otherwise the card says that the original file is no longer stored.
- Source files and rejected rows are deleted after the raw data retention period (12 months after the upload, `auto_purge` off until v1.0); the card then says when and why, and the import can no longer be reprocessed ([import-raw-data-retention.md](../../05-operations/import-raw-data-retention.md), #1574).
- Requesting the download of a missing file redirects to the import detail page with the same message.
- Downloads are recorded with audit intent `import.source_file.downloaded`.
- The response sends `Cache-Control: private, no-store`, so neither shared caches nor the browser keep a copy, for
  example on a shared workstation (#1814). The allocation export under Tools sends the same header.

## Test locally

```bash
php bin/console app:import:start <IMPORT_ID>
php bin/console app:import:requeue-all              # preview
php bin/console app:import:requeue-all --resume --apply
```

Useful tests:
- `tests/Import/Integration/...`
- `tests/Import/Functional/Command/StartImportCommandTest.php`
- `tests/Import/Functional/Command/RequeueAllImportsCommandTest.php`
- `tests/Import/Integration/Application/Service/ImportStartDispatcherTest.php`
- `tests/Import/Functional/Controller/DownloadImportSourceFileControllerTest.php` (source file download)
- `tests/Import/Unit/Application/Service/ImportUploadGuardTest.php`
- `tests/Import/Unit/Domain/Validation/Constraints/ImportSourceFileValidatorTest.php`

## Reject writer configuration

Reject persistence is configured via `app.import.reject_writer` in `config/packages/app.yaml`:

| Value | Behaviour |
|-------|-----------|
| `db` | Rejects stored in database (default in production) |
| `csv` | Rejects written to `app.import.csv_reject_dir` (default `var/import_rejects`) |

See [../../02-architecture/decisions/005-reject-writer-strategy.md](../../02-architecture/decisions/005-reject-writer-strategy.md).

Encounter imports ignore this setting: they always store their row rejects in the database, with line
number, field, error code and profile version only, never the row or a cell value (ADR 026).

## Encounter imports

`ImportType::ENCOUNTER` reuses the import runs (`ImportRunLifecycle`, `ImportRunCommitGuard`), the
previous-run cleanup, deletion (`ImportDeletionService` with `EncounterImportDataRemover`) and the data coverage
of the other types, and the import pages. The Encounter context contributes through two extension points:
its workflow dispatcher (`import.workflow_dispatcher`) and `EncounterImportTypeExtension`
(`import.type_extension`): the type in the upload form with its extra fields and checks, access for
`ImportVoter` and `ListImportsQuery` by the encounter grants, and a section on the detail page. Message
(`ImportEncountersMessage`) and handler belong to the Encounter context. Encounter upload files are
deleted after a retention period by a daily job of the Encounter context; files of other import types
are kept until their import is deleted. Details:
[encounter README](../encounter/README.md#import).

## Related documentation

- Import runs: [import-runs.md](import-runs.md)
- Data coverage: [data-coverage.md](data-coverage.md)
- Requeue: [batch-requeue.md](batch-requeue.md)
- Reject analysis: [reject-analysis.md](reject-analysis.md)
- Indication corruption repair: [repair-indication-corruption.md](repair-indication-corruption.md)
- Statistics projection: [../statistics/projection-and-materialized-views.md](../statistics/projection-and-materialized-views.md)
- Operations diagnosis: [../../05-operations/troubleshooting.md](../../05-operations/troubleshooting.md)
