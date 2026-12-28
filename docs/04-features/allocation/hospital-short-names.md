# IVENA hospital short names

**Audience:** Developers and administrators working on hospitals and imports.

IVENA writes a short name of the hospital (column `Krankenhaus-Kurzname`) into every row of an allocation and closure
export. It is often not the catalog name of the hospital, and one hospital can appear under several spellings. Each
hospital therefore has a list of its IVENA short names (#2646,
[ADR 055](../../02-architecture/decisions/055-one-hospital-per-import-and-ivena-short-names.md)). Allocation and closure
imports check every row against the list ([Checking import rows](#checking-import-rows), #2647, #2669).

The interface calls the short names **aliases** (German *IVENA-Aliase*), the term users and researchers find more
natural; code, tables, routes and the command keep *short name*, the name of the IVENA column.

## What is stored

| Table | Content |
|-------|---------|
| `hospital_short_name` | the name as first seen or entered, its normalised form (trimmed, lower case, whitespace collapsed; unique) and the hospital it belongs to, or none (*unassigned*) |
| `hospital_short_name_sighting` | per name and hospital the files were imported for: number of imports and rows that contain the name |

Only names and counts are stored, no import ids and no rows. `HospitalShortName` is audited: every assignment,
release, rename and deletion writes an audit entry (intents `hospital.short_names.backfilled`,
`hospital.short_name.assigned`, `hospital.short_name.assigned_by_import`, `hospital.short_name.released`, `hospital_short_name.admin.*`). Sightings are not
audited. Removing a hospital's data deletes the sightings of its files; the names assigned to the hospital stay
([hospital-data-removal.md](../../05-operations/hospital-data-removal.md)).

## Backfill from stored files

```bash
php bin/console app:import:backfill-short-names           # dry run: report only
php bin/console app:import:backfill-short-names --apply   # store the names
```

The command reads every stored allocation and closure file whose source file still exists with the import's CSV
reader and counts the short names per hospital the files were imported for. Files removed by the raw data retention
or missing on disk are counted and skipped.

A new name is assigned automatically only when it clearly belongs to one hospital (`ShortNameMatcher`):

- name and catalog names are compared as sets of words: lower case, `ä`/`ae` → `a`, `ö`/`oe` → `o`, `ü`/`ue` → `u`,
  `ß` → `ss`, punctuation removed; the score is the Dice coefficient of the two sets (1.0 = same words);
- the most similar catalog hospital scores at least 0.5 and leads the second most similar by at least 0.2;
- the name was found in files of that hospital.

A name is also assigned when it is the only name in the files of one hospital and occurs in no other hospital's
files, by the [rule for the only name of a file](#the-only-name-of-a-file). This includes a name that was stored
unassigned before.

Otherwise the name is stored unassigned. The report lists every name with its decision, the two best scores and where
it was found. The section "Unassigned names per hospital" shows for each hospital the names that are still open and their
rows, which imports skip until the names are assigned. Only hospitals with stored files appear there. The report warns about a name that is a catalog name but was found only in files of other hospitals (a catalog
entry named like another hospital's IVENA short name). The command does not change the catalog.

Running it again keeps the hospital of every name assigned before and replaces only its counts. New hospitals or
spellings that appear later are added unassigned or assigned by the same rule.

## Who sees and changes the names

| Where | Who | What |
|-------|-----|------|
| Hospital page (`/explore/hospital/{publicId}`), card "IVENA short names" | users with the view permission for the hospital, administrators | the names of the hospital, read only |
| Hospital settings, "IVENA short names" (`/hospitals/{id}/edit/short-names`) | users with the import permission for the hospital (`HospitalVoter::MANAGE_SHORT_NAMES`), administrators | release a name of the hospital; assign an unassigned name that was found in files of a hospital the user may import for |
| Admin, Data › IVENA short names | administrators | add, rename, assign, release and delete names; filter unassigned names; see where a name was found |

Where a name was found is shown only for hospitals the user may view. To move a name from one hospital to another, a
user releases it in the settings of the first hospital and assigns it in the settings of the second; that needs the
import permission for both. Users who only hold the import permission see only this page in the hospital settings.

## Checking import rows

Every run of an allocation or closure import (upload, reprocess, bulk reprocess, batch requeue, `app:import:start`)
loads the list once and checks the `Krankenhaus-Kurzname` of each row before the row is mapped (`ShortNameRowCheck`).
MCI rows are checked the same way. A record of the grouped closure layout is checked once per department and care
level it splits into, so each of its rows counts; a record that cannot be split counts once
([closure-import.md](../import/closure-import.md#hospital-assignment)).

| Short name of the row | What happens |
|-----------------------|--------------|
| a name of the import's hospital | the row is imported |
| a name of another hospital | the row is not imported, not counted in the import's rows and not a reject; the import counts it for that hospital |
| a name nobody has, or an unassigned name | the row is not imported, not counted in the import's rows and not a reject; the import counts it under the name (#3404) |
| empty | left to the row validation, which rejects the row as before |

The counts are stored on the import (`import.short_name_report`, `ImportShortNameReport`): rows per other hospital and
rows per unknown name, the first and last creation day of the rows per other hospital (allocation files, #3448), and the
name the import assigned, nothing else. Names assigned by a user while a run is in
progress apply from the next run. A file that holds no row of the selected hospital ends as failed, like an empty file.

### The only name of a file

Most files hold the rows of one hospital. Before the rows are checked, `SingleShortNameAssigner` therefore looks for a
file with exactly one name that belongs to no hospital, and compares it with the catalog names (`ShortNameMatcher`):

| The only name of the file | What happens |
|---------------------------|--------------|
| clearly belongs to another hospital (0.5 and lead 0.2 as in the backfill, or the same words as its catalog name) | stays unassigned, no row is imported |
| clearly belongs to the import's hospital | assigned to the hospital, rows are imported |
| resembles no hospital clearly, and the hospital has no name yet | assigned to the hospital, rows are imported |
| resembles no hospital clearly, and the hospital has names | stays unassigned, no row is imported |

The import page shows which name was assigned, for 7 days after the import was created. Users who may manage the short
names of the hospital can close the notice before (#3453). This removes the name from the import's report, so the notice
is gone for everyone; the name stays assigned. **Limit:** when the first file of a hospital was uploaded for the wrong
hospital and its name resembles no catalog name, the name is assigned to the wrong hospital. To correct it:

1. Release the name in the settings of the wrong hospital and assign it to the right one.
2. Process the import again. Its rows are removed and not imported again, because the name belongs to the other hospital.
   The import stays without rows and as failed; it can be deleted.
3. Use **Create import** on the import page to import the file for the right hospital.

When the right hospital does not take part, release the name and delete the import. Processing the import again while
the name belongs to no hospital would assign it again.

A file with several names assigns none of them. The development override for closures
([closure-import.md](../import/closure-import.md#target-hospital-override-dev-and-demo)) assigns no name either.

The import page shows, to everyone who may view the import:

- a table of the rows that were not imported, with their total. It has one line per other hospital. The user
  who uploaded the file, with the import permission for that hospital, and administrators get **Create import**
  (#3403), which opens a form with type, hospital and file
  fixed and only the name editable, and asks for the upload authority like the upload form. The suggested name is the
  source import's name with the source hospital's catalog name, city and short names replaced by the target
  hospital's name and city (longest first, ignoring case; unchanged when nothing matches). Both imports use the
  same stored file ([shared source files](../import/import-pipeline.md#shared-source-files)). The new import has the type of the
  source import. When an import of that type and hospital with the same file content (checksum) exists, the line
  links to it instead, for users who may open that import (#3406).
  When the hospital already has as many allocations and MCI cases as the file held rows of it, counted from the first to
  the last creation day of these rows, the line says "Allocations already imported" and links to the import, or to the filtered import
  list when several imports hold them (#3448). Only users with access to that hospital see this. The comparison uses the
  number and the period, not the single allocations. With another number, **Create import** stays; the run removes
  duplicates. Closure imports and imports that did not run since v0.5.0-beta store no period, so they are not compared.
- in the same table one line per unknown name, with a link to the alias settings for users
  who may manage them. After the name is assigned, the import has to be processed again;
  the message after the assignment says so and links to the imports of the hospital. Until then the line shows
  that the name is assigned to this or to another hospital, without naming the other one. The heading shows the
  total. It asks to assign the unknown names when no row was imported, and to process the import again when all of
  them are assigned.
- a notice with the name the import assigned to its hospital, with the same link.

After a run that found unknown names, `StoreUnknownShortNamesMessage` (queue `async_priority_low`) stores the names of
this run, unassigned. No stored file is read again (#3264). The names then appear in the alias settings, ready to be assigned.

The counts of where a name was found grow with the first run of an import; a later run only adds what is missing. The
counts are a hint, not an exact number: names that already belong to a hospital are not counted, an import whose first
run failed is not added to an existing count, and deleting an import does not lower a count. The backfill command
counts again from the stored files. No statistic uses these counts.

Each run with rows of other hospitals or unknown names writes the warning log `import.other_hospital_rows`
(ids, import type and counts only) and counts the rows in the metric `import.rows` with the results `other_hospital` and
`unknown_short_name` ([observability-sentry.md](../../05-operations/observability-sentry.md)).

### Effect on statistics

- **Population:** a reprocessed or new allocation or closure import contains only rows with a short name of the
  selected hospital. Rows of another hospital and rows with an unknown name (#3404) do not count for it. For closures this changes the closure
  counts, durations and volumes of the hospital. Imports that were not run again keep their rows
  until they are reprocessed; no import is requeued automatically.
- **Filters, scope and comparison groups:** unchanged; the rows of the other hospital count for it only once its own
  import of the file exists.
- **Numerator and denominator:** the import's row count, rejects and the failed rule (≥ 35 % rejects) are computed on
  the rows of the selected hospital only.
- **Unknown values:** rows with an unknown or unassigned name count for no hospital until the name is assigned and the
  import is processed again.
- **Period and coverage:** the export period and the data coverage of the import come from the imported rows, so they
  can become shorter when the other hospital's rows covered other days.
