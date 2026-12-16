# Free-text extraction

**Audience:** Developers who change how facts are read from the IVENA free text.

[ADR 054](../../02-architecture/decisions/054-free-text-extraction.md) decides which facts are read from the IVENA free
text (`allocation.notes`, CSV column `freitext`) before the raw text is no longer stored. This page describes the rules.
Call signs (with storage, import, backfill and review) and pathogens are implemented; the referring hospital candidate
and the display in the case file, the data catalog and the allocation list follow in later steps of #2557.

`FreeTextFactExtractor` (`src/Allocation/Application/FreeText/Extraction/`) is the single entry point. It returns
nothing for a missing or blank text, and otherwise the facts of the positive list, never any other part of the text.
Its `VERSION` is raised with every rule change, so the backfill knows which allocations to extract again.

## Call signs

`CallSignExtractor` finds the number groups first and then reads up to four words backwards in front of them.

| Part | Rule |
|---|---|
| Number groups | Groups of 1–2, 1–3 and 1–2 digits separated by `-`, `/` or whitespace, as `CALL_SIGN_REGEX` of the [evaluation](free-text-evaluation.md#radio-call-signs). Digits directly before or after, also across one separator, rule a match out (phone numbers) |
| Normalised call sign | Groups joined by `-`, leading zeros removed: `3/83/01` → `3-83-1` |
| Vehicle prefix | `RTW`, `NEF`, `KTW`, `NKTW`, `NAW`, `ITW`, `RTH` (also `Christoph`), `Florian`; any case, also glued to the digits (`ktw4-85-1`). `Florian` and up to two place words after it count as prefix without a type |
| Aid organisation | `AK`, `ASB`, `BRK`, `DRK`, `FL`, `JO`, `JUH`, `MHD`, `RK`, `SA`, `SAMA` are skipped and not stored |
| Regional code | The nearest word of 2–4 letters that is neither a prefix, an organisation nor a stop word; any case, stored in upper case (`wm` → `WM`). Words further left are ignored |
| Stop words | `ALLE`, `AM`, `AN`, `AUS`, `BEI`, `BZW`, `CA`, `DAS`, `DER`, `DIE`, `IM`, `IN`, `KH`, `MIT`, `NA`, `NACH`, `NR`, `ODER`, `PAT`, `RR`, `SPO`, `TEAM`, `TEL`, `UM`, `UND`, `VON`, `VOR`, `ZUM`, `ZUR`. Digits glued to a stop word (`SpO2 88/90`) are no call sign |

| Form | Example | Counts when |
|---|---|---|
| `full` | `3-83-1`, `MTK 3-83-1` | always |
| `short` | `WM 3-83` | a regional code stands in front |
| `compact` | `MB 382` (3–4 digits) | a regional code stands in front |

**Date-like** candidates do not count: a full form with day 1–31, month 1–12 and a two-digit last group (`12/03/80`),
and a short form with day and month (`AB 12/03`). Their middle group would be a month, which is never a vehicle type.

Known limitation, shared with the evaluation: two call signs separated only by a space or a slash (`3-83-1 3-82-1`)
look like one long digit sequence and are not found. Separated by a comma or a word they are.

The organisation list and the stop words come from an aggregate count on the production mirror (2026-12-15, words in
front of a call sign with at least 10 occurrences; no free text was read).

## Vehicle type

`VehicleTypeRule` proposes a type (`VehicleType`). A written prefix wins (`NKTW` counts as KTW); otherwise the middle
group decides:

| Middle group | Type |
|---|---|
| 82 | NEF |
| 83, 84 | RTW |
| 85, 91, 92, 93 | KTW |
| any other, compact form | unknown |

The scheme is derived from the data (#1571, #2557): the middle group follows the physician share and the written
prefixes. Other groups (81, 87, 89) stay unknown until the call sign scheme is checked; changing the table needs a new
extractor version.

## Pathogens

`PathogenExtractor` finds the pathogens of the positive list (`Pathogen` enum, ADR 054 section 6) on the lower-cased
text:

1. Abbreviations lose their dots (`V.a.`, `Z.n.`, `neg.`, `pos.`, `C. diff`, `Strep. A`, `Hep.`), then the text is split
   into parts of a sentence at line breaks, `;`, `,`, `!`, `?` and a dot before a space or the end.
2. A part with a negation (`kein`, `keine`, `keinen`, `keinem`, `keiner`, `ohne`, `negativ`, `neg`, `Ausschluss`) is
   skipped as a whole. `V.a.` and `Z.n.` count as a mention.
3. Terms of the exclusion list (HIV, AIDS, hepatitis, `Hep. B`, HBV, HCV) are removed from the part and never stored.
4. MRGN with a class (`3MRGN`, `4-MRGN`, `MRGN 3`) gives `mrgn3` or `mrgn4`, without one `mrgn`. Then each keyword
   list is matched as whole words (`Rotation` is no rotavirus). Short forms that are ambiguous (`TB`, `C19`,
   `Grippe`) are not on a list.
5. In what is left, a word of at least three letters in an infection pattern (`isol… wegen|bei|bzgl|aufgrund …`,
   `Keim|Keime|Erreger: …`, `… positiv|pos`) that is not on the stop list (`Schnelltest`, `Test`, `PCR`, `Abstrich`,
   `Pat`, `ist`, …) sets the unknown-candidate flag. The word is not kept. `V.a. …` is no pattern: it mostly precedes
   diagnoses such as sepsis or pneumonia.

The codes are stored unique and in the order of the enum cases, whatever the structured infection value is;
`allocation.infection_id` is never changed.

## Storage

Since extractor version 1 the vehicles are stored (ADR 054, migration `Version20261215142941`):

- `vehicle` holds one row per spelling: regional code and call sign, or, without a code, the allocation's dispatch
  area as an assumption (`dispatch_area_basis = assumed`) and the call sign. Two partial unique indexes keep one row per
  spelling. A new row starts with the middle-group type (`type_basis = middle_group`) and `status = proposed`; the
  review (a later step of #2557) confirms, changes or merges it.
- `allocation_vehicle` links an allocation to its vehicles in the order of the text (`position`, from 0) and keeps the
  written prefix (`written_prefix`), from which the review proposes the type.
- `allocation.free_text_extractor_version` records the extractor version that read the allocation; it stays `NULL`
  without a filled free text.
- Since extractor version 2 (migration `Version20261216071455`) `allocation.free_text_pathogens` holds the pathogen
  codes as a JSON list (`[]` without a match) and `allocation.free_text_unknown_pathogen` the unknown-candidate flag;
  both stay `NULL` until the allocation is extracted.

Rows are created by `VehicleRegistryInterface` (`VehicleRegistry`, `INSERT … ON CONFLICT DO NOTHING`), shared by the
import and the backfill, so parallel runs never create a second row for one spelling.

## Import

`AllocationFreeTextFactsResolver` (Import context, runs after the dispatch area resolver) extracts the free text of
every imported row, links the vehicles, stores the pathogens and the unknown-candidate flag and sets the version. The links are saved with the allocation, so a rejected
row leaves nothing behind. A reprocess deletes the allocations with their links and links the same vehicle rows again;
the rows and their review state stay.

## Dry run and backfill

```bash
php bin/console app:allocation:extract-free-text
php bin/console app:allocation:extract-free-text --apply
```

Without `--apply` the command runs the extractor over every filled `allocation.notes` (in batches of 5,000 by id,
`FreeTextNotesQuery`) and writes nothing. With `--apply` it extracts the allocations that were never extracted or with
an older version (`FreeTextExtractionBackfill`, `FreeTextBackfillStore`): per batch of 5,000 it replaces their links,
stores their pathogens and sets their version in one transaction, so a run can stop at any time and be repeated. It writes no job run.

Both print counts only: allocations with a filled free text (or extracted), with one or more call signs, occurrences
with a regional code, distinct regional codes and those with at least 10 occurrences, occurrences per form and per
proposed type, allocations with a pathogen and with an unknown candidate, and allocations per pathogen; `--apply` also
the new vehicle spellings. They never print text, call signs, regional codes or unknown words.

First run on the mirror (2026-12-15, extractor version 1): 61 % of the 654,000 filled free texts hold at least one call
sign; of 430,000 occurrences 395,000 are full, 34,000 short and 900 compact; 57 % carry a regional code; the proposed
types are RTW 359,000, NEF 40,000, KTW 27,000 and unknown 4,000. The dry run takes about 20 seconds. The backfill on a
copy of the mirror took 2.5 minutes, created 6,400 vehicle spellings (2,300 of them without code) and 430,000 links
(about 50 MB); a second run found nothing to do.

Dry run with extractor version 2 (2026-12-16, 18 seconds): the call-sign counts are unchanged; 8,704 allocations
(1.3 %) name at least one pathogen, most often COVID 2,636, VRE 1,316, MRSA 770, C. difficile 745, ESBL 734 and VZV
684; 170 allocations carry the unknown-candidate flag, and no unknown word reaches 10 allocations. About two thirds of
the allocations with a pathogen have the structured infection value "Sonstiges". Raising the version makes the backfill
read every filled allocation again; the vehicle links stay the same.

## Review

The vehicle review (`/tools/vehicle-review`, ADR 054) is a tool of the Tools section and follows the shared layout of
the review tools (#1402, [tools.md](../tools.md)). Administrators and hospital owners see it.

- **Worklist:** one row per spelling with regional code, call sign, type, dispatch centre, status and occurrences, in
  the tabs Open, Confirmed and Rejected, most occurrences first. Owners see only spellings that occur in the
  allocations of their own hospitals, with those counts; administrators see all. Aliases and spellings without links
  do not appear. The progress counts confirmed and rejected spellings.
- **Decision page:** type and dispatch centre on the left, with the context: occurrences, how the spelling was
  written (prefix counts), the dispatch centres of the allocations and up to five sample allocations linking to
  Explore. It never shows free text. The type is preselected from the prefix written most often, otherwise the
  stored proposal; a different type is stored as chosen by hand (`type_basis = manual`). On the right the dispatch
  centre candidates: dispatch centres of confirmed spellings with the same code, then those of the allocations. When
  confirmed spellings of a code lie in two dispatch centres, a warning shows them.
- **Without regional code** the dispatch centre stays the assumed one of the allocations and cannot be changed in
  the review, because it is part of the unique key; a wrong one is a case for rejecting or for an alias.
- **Unknown dispatch centre:** a spelling with a code can be confirmed with "Dispatch centre unknown". It counts as a
  vehicle of its type; its dispatch centre stays empty and shows as "unknown" in the worklist.
- **Bulk per code:** when a spelling with a code is confirmed with a dispatch centre, a checkbox sets it also on the
  other open spellings of the code that have none yet: for owners only those in their own hospitals' allocations,
  for administrators all. They stay open and are confirmed one by one. A dispatch centre already set is never
  overwritten.
- **Decisions:** "Confirm" stores type and dispatch centre and sets the status confirmed; "Reject" marks the spelling
  as no vehicle. Both open the next open spelling; "Skip" moves on without a decision. Writes go through Doctrine, so
  the audit log records person and time.
- **Corrections (administrators only):** on a confirmed or rejected spelling the form stays active: "Confirm" saves a
  changed type or dispatch centre (also one for "unknown"), "Reject" rejects it, "Reopen" sends it back to the open
  list. The page stays on the spelling.
- **Aliases (administrators only):** "Same vehicle as …" merges a spelling into a main spelling, chosen from
  suggestions (same call sign with another or no code, same dispatch centre or none) or typed as written, for example
  `MTK 3-83-1`; the typed spelling must name exactly one spelling. The merged spelling and its own aliases become
  aliases of the main spelling (one level deep); the main spelling may still be open. Aliases leave the worklist, and
  their occurrences count for the main spelling, whose status, type and dispatch centre apply to all of them. The page
  of a main spelling lists its aliases; "Unlink" makes an alias a spelling of its own again, open in the worklist.

## Change a rule

1. Change the extractor and the tables above, and raise `FreeTextFactExtractor::VERSION`.
2. Add an invented text with its expected result to `CallSignExtractorTest`, `VehicleTypeRuleTest` or
   `PathogenExtractorTest`. Never use real
   free texts, not even shortened ones.
3. Run `app:allocation:extract-free-text` on the mirror before and after the change and note both counts in the pull
   request.

## Code locations

| Area | Path |
|---|---|
| Extractor, occurrence, form, type rule, vehicle key, pathogen extractor, dry run, backfill | `src/Allocation/Application/FreeText/Extraction/` |
| Notes reader (ADR 009) | `src/Allocation/Infrastructure/Query/FreeText/FreeTextNotesQuery.php` |
| Vehicle registry, backfill store | `src/Allocation/Infrastructure/Repository/VehicleRegistry.php`, `FreeTextBackfillStore.php` |
| Entities | `src/Allocation/Domain/Entity/Vehicle.php`, `AllocationVehicle.php` |
| Import resolver | `src/Import/Infrastructure/Resolver/AllocationFreeTextFactsResolver.php` |
| Command | `src/Allocation/UI/Console/Command/ExtractFreeTextCommand.php` |
| Review: service, type proposal | `src/Allocation/Application/FreeText/Review/` |
| Review: query, voter, tool provider | `src/Allocation/Infrastructure/Query/FreeText/VehicleReviewQuery.php`, `Infrastructure/Security/Voter/VehicleReviewVoter.php`, `Infrastructure/Navigation/VehicleReviewToolProvider.php` |
| Review: controllers, form, templates | `src/Allocation/UI/Http/Controller/Vehicles/`, `UI/Form/VehicleReviewType.php`, `UI/Twig/templates/vehicles/` |
| `VehicleType`, `VehiclePrefix`, `VehicleStatus`, `VehicleTypeBasis`, `VehicleDispatchAreaBasis`, `Pathogen` | `src/Allocation/Domain/Enum/` |
| Tests | `tests/Allocation/Unit/Application/FreeText/Extraction/`, `tests/Allocation/Integration/Query/FreeText/FreeTextNotesQueryTest.php`, `tests/Allocation/Integration/Repository/`, `tests/Import/Integration/Application/MessageHandler/ImportAllocationsMessageHandlerFreeTextTest.php` |
