# ADR 055: One hospital per import, matched by IVENA short names

**Status:** accepted

## Context

IVENA writes a short name of the hospital (column `Krankenhaus-Kurzname`) into every row of an allocation and closure
export. It is often not the name in our hospital catalog (for example "GPR Rüsselsheim" for "GPR Klinikum
Rüsselsheim"), and a hospital can appear under several spellings over the years (renames, typos, lost umlauts).
Hospitals have no external id; the long column `Krankenhaus` is an address line.

Allocation imports ignore this column: every row is stored for the hospital selected for the import. Closure
imports reject a row only when its short name is exactly the catalog name of another hospital (#2491, #2493).

An analysis of the stored allocation files (#2497) found files that contain rows of another hospital, partly or as a
whole file, and showed that the closure rule does not fit allocations: catalog entries named like another hospital's
IVENA short name would make it reject large numbers of correct rows, while files of another hospital whose short
name is not a catalog name would pass unchecked.

Options considered:

1. **Keep allocations unchecked.** Rows of other hospitals keep being counted for the wrong hospital.
2. **Apply the closure rule to allocations.** Rejects correct rows on a name clash and misses most misassigned files.
3. **Split a file across hospitals within one import.** An import would carry several hospitals; permissions, the
   import page, reprocessing and the data removal of a hospital all assume one hospital per import.
4. **A list of short names per hospital, one hospital per import** (chosen).

## Decision

**An import keeps exactly one hospital**, the one selected for it. A file with rows of several hospitals is not split
into one import with several hospitals. The import of the selected hospital keeps the rows of that hospital; the rows
of other hospitals are reported, so that the same stored file can be imported for them as well (#2647).

**Each hospital has a list of IVENA short names** (`hospital_short_name`, #2646):

- A hospital can have several names. Each name, normalised like `ReferenceNameKey` (trimmed, lower case, whitespace
  collapsed), belongs to at most one hospital (unique constraint). A name without a hospital is *unassigned*.
- For every name, `hospital_short_name_sighting` counts in how many stored imports of which hospital and in how many
  of their rows it was found. Only counts are stored, no import ids and no rows.
- Administrators maintain the names. Users with access to a hospital see its names on the hospital page; users with
  import permission assign unassigned names found in files of hospitals they may import for, and release names of
  their hospital, in the hospital settings. Every change is audited.

**Names found in the stored files are assigned automatically only in clear cases**
(`app:import:backfill-short-names`, `ShortNameMatcher`):

- The name and each catalog name are compared as sets of words (lower case, ä/ae → a, ö/oe → o, ü/ue → u, ß → ss,
  punctuation removed); the score is the Dice coefficient of the two sets.
- The name is assigned to the most similar catalog hospital when the score is at least 0.5, it leads the second most
  similar hospital by at least 0.2, and the name was found in that hospital's own files.
- Everything else stays unassigned. A name that is a catalog name but was found only in files of other hospitals is
  reported as a conflict with the catalog; the command does not change the catalog.
- Names assigned before keep their hospital when the command runs again; only their counts are replaced.

**The only name of a file is assigned to the hospital of the import** (#3404), because most files hold the rows of one
hospital. This applies when the name belongs to no hospital yet and either clearly belongs to the hospital by the rule
above, or resembles no hospital clearly and is the first name of the hospital. A name that clearly belongs to another
hospital is not assigned. The backfill uses the same rule for a name that is the only one in the files of a hospital. The
assignment is audited and shown on the import page.

**A row is imported only when its name belongs to the hospital of the import** (#3404). Rows with an unknown name are
counted on the import and not stored: they can be cases of a hospital that does not take part. Until #3404 these rows
stayed with the selected hospital.

A name the rule leaves unassigned costs one manual assignment; a wrong assignment would drop correct rows from imports.
In a dry run on the stored files of the production data the rule assigned about two thirds of the names, all of them
correctly. The others were abbreviations, names with lost characters, a value from a shifted column and names that
clash with catalog entries; weighting rare words higher assigned none of them either, so the plain rule stays.

## Consequences

- Allocation imports tell the rows of the selected hospital from rows of other hospitals by the stored names (#2647):
  a row with another hospital's name, or with an unknown or unassigned name, is not imported and is counted on the
  import. A new spelling can therefore miss in the statistics until its name is assigned and the import is processed
  again. Every run checks,
  reprocessing included, so a reprocessed import can lose rows it had before; nothing is requeued automatically. The
  same stored file can be imported for the other hospital as an import of its own. Unknown names are added to the
  list unassigned. When the first file of a hospital was uploaded for the wrong hospital and its name resembles no catalog
  name, the name is assigned wrongly; the name has to be assigned to the right hospital by hand and the import
  processed again. Closure imports check their rows the same way since #2669; their former check against the catalog
  names (`HOSPITAL_CONFLICT`, `HOSPITAL_MISMATCH`) is gone.
- Imports with the same file content share one stored file (#2648): when an allocation or closure import whose
  content (SHA-256) is already stored for an older import of the same type is processed, it refers to that file and its
  own copy is discarded. This includes the import for another hospital. A shared file is deleted only with the last import
  that still has its raw data, so after the retention period it can outlive the upload it came from. The import for
  another hospital gives its owner access to the shared file, which holds the rows of all hospitals, only when the
  owner created it (#3287). Only the uploader of the file or an administrator can create it (#3403).
- Rows already stored for a wrong hospital are not moved by this decision; correcting them is a separate data
  correction.
- A new hospital gets its name with its first file. A new IVENA spelling that does not resemble the catalog name, and
  the names of a file with several unknown names, are assigned once by an administrator or a user with import permission.
- Removing a hospital's data removes the counts of names found in its files; the names assigned to the hospital stay,
  like its name.
- Later, an upload for a whole dispatch area (for example for a medical director of the EMS, after 1.0) would make the
  import's hospital nullable and give the import a dispatch area instead; this ADR does not prepare that.
