# Closure-list import

**Audience:** Operators and developers importing IVENA closure lists.

Closure lists are imported like allocation lists: every participant with the import permission for a hospital can choose the type, and sees and opens those imports like other imports. The import left the beta in #1350; the former opt-in role `ROLE_CLOSURE_BETA` no longer exists. The EasyAdmin import screen lists every import for operators.

Allocation imports are unchanged. The flag `departmentWasClosed` on allocations is not derived from these intervals.

## File

IVENA export `Schließungsliste`: semicolon-separated, often ISO-8859-1. Some exports quote every cell, others only cells that contain line breaks. The existing CSV reader detects the encoding and normalizes headers to snake_case. A quoted cell may span several physical lines; its line breaks are kept as LF (for example in remarks). One record may span up to 64 KiB. A quote that never closes keeps only its first line, and the following lines are read as records of their own.

One row is one interval for one department and one care level. The same closure is repeated across departments and care levels. Rows that share department, care level, and time but differ in closure unit, group id, reason, or remark are stored as separate intervals. There is no deduplication.

IVENA exports a closure in one of two layouts, depending on how the hospital set up its closure units:

- **Flat:** one record per department and care level. Each record is one row.
- **Grouped:** one record per closure unit. `Fachgebiet`, `Fachbereich` and `Behandlungsdringlichkeit` hold one value per line, and line *i* of each column belongs together. The record is split into one row per line; every other column applies to each row. A record whose three lists differ in length is rejected as one row (`GROUPED_LIST_MISMATCH`), and nothing from it is stored.

Both layouts give the same rows, so counts and durations stay comparable across hospitals. `row_count`, the stored and rejected counts, and the rejection ratio of the import status count rows, not source records. Rejects of a split record share the line number of that record. The line number counts records with the header as 1; it is not the physical line in the file when cells span several lines and show the single department and care level that failed.

Samples used in tests: `tests/Import/Fixtures/closure_import_sample.csv` (flat) and the grouped records built in `ClosureImportFeatureTest`. Do not commit a full production export; those files contain staff names.

## Stored columns

| CSV column | Stored as | Notes |
|------------|-----------|--------|
| `Krankenhaus-Kurzname` | Hospital of the upload | Plausibility only. The hospital selected at import start is stored. See below. |
| `Fachgebiet` | Speciality | Existing name lookup, including speciality aliases. Unknown names reject the row. |
| `Fachbereich` | Department | Existing name lookup, including department aliases. Unknown names reject the row. |
| `Behandlungsdringlichkeit` | `ClosureCareLevel` | Notfallversorgung, Stationäre Versorgung, and Ambulante Versorgung are SK1–SK3. `Sonstige` is stored and is not an SK. |
| `Datum` / `Uhrzeit` of start and end | `starts_at`, `ends_at` | Europe/Berlin wall clock. End must be after start. |
| `Schließungs-Dauer (Minuten)` | Checked, not stored | Must match either the elapsed minutes in Europe/Berlin or the difference of the local clock times. The two differ only across a DST switch, and IVENA reports both: a closure from 07:30 on the day before the spring switch to 08:30 the next day can be listed as 1440 (elapsed) or 1500 (clock). Any other value rejects the row (`DURATION_MISMATCH`). The stored duration is always derived from start and end, so it is the elapsed time. |
| `Grund` | `ClosureReason` | Shared catalog: Überlastung der Notaufnahme, keine Bettenkapazitäten, Technische Störung, OP-Meldung, `k.A.`. `k.A.` is its own category. Unknown text rejects the row. |
| `Schließungseinheit` | `closure_unit` | Optional hospital-local snapshot. Empty stays null. A later rename in IVENA does not rewrite old rows. Index: `(hospital_id, closure_unit)`. |
| `Gruppen-Schließungs-ID` | `source_group_id` | Optional IVENA action id, not a group catalog. Index: `source_group_id`. |
| `Bemerkung`, `Krankenhausinterne Bemerkung` | Optional text | Not categories. |
| `Eingetragen am`, `Geändert am` | Source timestamps | |
| `Typ` | `ClosureFacilityKind` | `Klinik` is accepted. Unknown values reject the row. |

## Torn remarks

IVENA writes a quote inside a remark as `\"`. A spreadsheet program can read it as the end of the field. When it saves the
file again, every further line of the remark becomes a record of its own that starts with `<br />`. The last of these
pieces also holds the columns after the remark (#3492).

`SplCsvRowReader` joins the pieces with their record (`TornClosureRecord`) only when all of this is true:

- the last filled column of the record is `Bemerkung` or `Krankenhausinterne Bemerkung`,
- the pieces between the record and the last piece hold nothing but text of the remark,
- the joined record has no value beyond the last column of the header,
- `Eingetragen am` and `Geändert am` are timestamps, and `Typ` is not empty.

A joined record counts as one record, also for the line number of rejects. The import page shows the number of
*Repaired records*, if there are any (`repaired_records` in the [format profile](format-profile.md)). The remark can keep a
stray quote or backslash.

If the pieces do not fit, nothing is joined. Each piece is rejected with `TORN_RECORD`, and its columns are not read as a
hospital short name. The record itself is rejected because of its missing columns. Remedy: export the file again and
upload it without opening it in a spreadsheet program. Imports from before this change need a reprocess.

## Ignored columns

Derived calendar fields (day, weekday, month, month name, year) are not stored: `Tag (Schließungs-Beginn)` … `Jahr (Schließungs-Beginn)` and the same five for `Schließungs-Ende` (normalized `tag_schliessungs_beginn` … `jahr_schliessungs_ende`).

Not read: the long `Krankenhaus` address, `KHS-Versorgungsgebiet`, `Art der Einrichtung`, the practice columns (`Partnerpraxisnummer`, `Praxis-Typ`, `Praxis-Art`, `Praxis-/Kooperationsform`, `Praxis-Öffnungszeiten`) and the accessibility columns (`Barrierefreiheit`, `Bemerkungen zu Barrierefreiheit`, `Mehrsprachigkeit`).

`Eingetragen von` and `Geändert von` are not stored.

These columns are listed in `ImportFileStructureCheck::KNOWN_IGNORED_HEADERS` (#2331), so the [format profile](format-profile.md) does not show them as unknown.

## Hospital assignment

The import is always stored on the hospital selected when the upload starts. That selection does not change, and the file cannot assign rows to a different hospital.

Since #2669 closure imports check `Krankenhaus-Kurzname` against the hospitals'
[IVENA short names](../allocation/hospital-short-names.md#checking-import-rows), like allocation imports:

- A row whose short name belongs to another hospital is not stored, not counted in the import's rows and not a reject.
  The import page names that hospital with its rows and offers **Create import** (a closure import of the same
  file). A file that holds only such rows ends with no row for the selected hospital and fails like an empty file.
- Rows with an unknown or unassigned name are skipped the same way (#3404). The names are listed on the import page and
  added to the list unassigned after the run. The only name of a file can be
  [assigned automatically](../allocation/hospital-short-names.md#the-only-name-of-a-file).
- Rows with the selected hospital's short name and rows without a name are stored on the selected hospital.
- In the grouped layout every department and care level of a record counts as one row of that hospital; a record that
  cannot be split counts once.

The catalog names of the hospitals no longer decide: the former rejects `HOSPITAL_CONFLICT` (one name of another
catalog hospital) and `HOSPITAL_MISMATCH` (several names, one of them another catalog hospital, #2491) are no longer
written. Rejects stored by earlier runs keep their message. There is no fuzzy match. Hospitals have no external id.
The long `Krankenhaus` column is an address line, not an id. A single name that differs from the selected hospital's
catalog name is still logged (`closure.import.hospital_label`).

### Target hospital override (dev and demo)

A real closure export can be loaded into a fictional demo hospital (#878). In the `dev` and `demo` environments the Options section of the upload form offers **Override target hospital** to everyone who may upload to the selected hospital (#1352, [import-pipeline.md](import-pipeline.md#import-options-and-the-target-hospital-override)). When it is ticked and the file holds a single `Krankenhaus-Kurzname`, its rows are stored on the selected hospital even when that name belongs to another hospital (#2669: no rows are skipped).

- Only the hospital assignment changes. Parsing, the closure catalogs, speciality and department resolution, duplicate handling and rejects stay as without the override. Specialities and departments are one global catalog; there is no per-hospital list of departments, so a row with an unknown speciality or department is rejected as usual.
- A file with several hospital names is still checked row by row, and rows of other hospitals are skipped. The override does not spread one file across hospitals.
- The import records `hospital_override = true`; when the name belongs to another hospital, `hospital_override_source_label` keeps it. The import page shows a notice with that name.
- Outside `dev` and `demo` the field does not exist (a posted value makes the form invalid) and a stored flag is ignored: the run applies the normal checks and logs `closure.import.hospital_override.ignored`. The check is `ImportHospitalOverride`.
- The rows stay real operational data. Assigning them to a fictional hospital does not make them synthetic ([synthetic-data-generator.md](../../03-development/synthetic-data-generator.md)).

## Rejects

Invalid rows are rejected with a message and are not stored. The same reject writer, import status, and deletion cleanup as allocation imports apply. Deleting an import removes its closure intervals.

Adding a new shared reason, care level, or facility kind is a catalog class under `src/Import/Application/Mapping/`. Adding or renaming a column is `ClosureRowMapper`. The import loop stays the same.

## Analytics coverage limitation

The export period selected in IVENA is not part of the CSV. `import.export_starts_at`
and `import.export_ends_at` stay empty unless that period is known from somewhere
else. They are never filled from the earliest start or the latest end. Closure
Analytics still estimates a span per import for orientation. That span is not
proof of coverage and is not a denominator. A pause inside it is labelled as
unknown coverage. See [closure-architecture.md](../statistics/closure-architecture.md).

## Requeue

```bash
php bin/console app:import:start <IMPORT_ID>
```

This resolves the import type and, for a closure import, dispatches `ImportClosuresMessage` on `async_priority_high`. A worker must consume that transport. The source file stays on disk; a later run clears only data that belongs to this import and does not itself schedule a rebuild. A successful completion schedules one analysis rebuild for the hospital. If the run fails after that cleanup, the analysis is scheduled then. The volume projection follows asynchronously. Only completed and partial imports feed the analysis.
