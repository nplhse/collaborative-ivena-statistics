# IVENA hospital short names

**Audience:** Developers and administrators working on hospitals and imports.

IVENA writes a short name of the hospital (column `Krankenhaus-Kurzname`) into every row of an allocation and closure
export. It is often not the catalog name of the hospital, and one hospital can appear under several spellings. Each
hospital therefore has a list of its IVENA short names (#2646,
[ADR 055](../../02-architecture/decisions/055-one-hospital-per-import-and-ivena-short-names.md)). Imports do not use
the list yet; checking rows against it follows in #2647.

The interface calls the short names **aliases** (German *IVENA-Aliase*), the term users and researchers find more
natural; code, tables, routes and the command keep *short name*, the name of the IVENA column.

## What is stored

| Table | Content |
|-------|---------|
| `hospital_short_name` | the name as first seen or entered, its normalised form (trimmed, lower case, whitespace collapsed; unique) and the hospital it belongs to, or none (*unassigned*) |
| `hospital_short_name_sighting` | per name and hospital the files were imported for: number of imports and rows that contain the name |

Only names and counts are stored, no import ids and no rows. `HospitalShortName` is audited: every assignment,
release, rename and deletion writes an audit entry (intents `hospital.short_names.backfilled`,
`hospital.short_name.assigned`, `hospital.short_name.released`, `hospital_short_name.admin.*`). Sightings are not
audited. Removing a hospital's data deletes the sightings of its files; the names assigned to the hospital stay
([hospital-data-removal.md](../../05-operations/hospital-data-removal.md)).

## Backfill from stored files

```bash
php bin/console app:import:backfill-hospital-short-names           # dry run: report only
php bin/console app:import:backfill-hospital-short-names --force   # store the names
```

The command reads every stored allocation and closure file whose source file still exists with the import's CSV
reader and counts the short names per hospital the files were imported for. Files removed by the raw data retention
or missing on disk are counted and skipped.

A new name is assigned automatically only when it clearly belongs to one hospital (`ShortNameMatcher`):

- name and catalog names are compared as sets of words: lower case, `ä`/`ae` → `a`, `ö`/`oe` → `o`, `ü`/`ue` → `u`,
  `ß` → `ss`, punctuation removed; the score is the Dice coefficient of the two sets (1.0 = same words);
- the most similar catalog hospital scores at least 0.5 and leads the second most similar by at least 0.2;
- the name was found in files of that hospital.

Otherwise the name is stored unassigned. The report lists every name with its decision, the two best scores and where
it was found, and warns about a name that is a catalog name but was found only in files of other hospitals (a catalog
entry named like another hospital's IVENA short name). The command does not change the catalog.

Running it again keeps the assignment of every name stored before and replaces only its counts. New hospitals or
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
