# Free-text extraction

**Audience:** Developers who change how facts are read from the IVENA free text.

[ADR 054](../../02-architecture/decisions/054-free-text-extraction.md) decides which facts are read from the IVENA free
text (`allocation.notes`, CSV column `freitext`) before the raw text is no longer stored. This page describes the rules.
Call signs and the referring hospital terms (each with storage, import, backfill and review) and pathogens are
implemented, and the facts appear in the case file, the data catalog and the vehicle filter of the allocation list.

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

## Referring hospital terms

`ReferringTermExtractor` reads the terms of ADR 054, section 7, from the lower-cased text:

1. A strong pattern starts a term: `aus` or `von`, optionally `der`, `dem`, `den` or `d.`, then `KH`, `Klinik`,
   `Klinikum` or `Krankenhaus` as a whole word (`Klinikverbund` does not count). A town without such a pattern never
   counts.
2. Up to three words follow. Dots become spaces (`St. Beispiel` → `st beispiel`), quotes and outer hyphens are removed,
   hyphens inside a word stay. The term ends at a line break, `,`, `;`, `:`, `!`, `?`, a bracket or slash, at a token
   that is not a word (a digit, for example) and at a stop word (`nach`, `zur`, `zum`, `mit`, `wegen`, `bei`, `und`,
   `verlegt`, `übernommen`, `kommend`, `Pat`, …).
3. Each term is kept once per text, at most 120 characters.

`ReferringHospitalResolver` asks the strategies, tagged services of `ReferringStrategyInterface`, by their priority;
the first one with a result settles the term:

| Priority | Strategy | Rule |
|---|---|---|
| 400 | `DecisionStrategy` | The decision of the review: the assigned hospital; a place resolves like `PlaceWithoutReceivingStrategy` with that place; a rejected term resolves to nothing. Open terms go on |
| 300 | `CatalogNameStrategy` | A word of the term with at least four letters occurs in the name of exactly one catalog hospital. Generic words (`Klinikum`, `Krankenhaus`, `Kliniken`, `GmbH`, `Zentrum`, `Standort`, `Sankt`, `Main`, …, `HospitalCatalog::GENERIC_NAME_WORDS`) do not count; words that point to different hospitals give no result |
| 200 | `CatalogPlaceStrategy` | A word of the term is the place of the address of exactly one catalog hospital |
| 100 | `PlaceWithoutReceivingStrategy` | The term is the place of several catalog hospitals; without the receiving hospital exactly one is left |

The place of an address is its city in lower case without additions such as `am Main`, `an der Lahn` or `(Oder)`; a
word of the place counts with at least three letters and not `Bad` (`Nordtal` finds `Bad Nordtal am Fluss`). A result
that is the receiving hospital itself counts as none. A new strategy is a class with the interface and an
`#[AsTaggedItem(priority: …)]`; the others stay untouched.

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

- Since extractor version 3 (migration `Version20261216111110`) `referring_term` holds one row per normalised term
  with the decision of the review (`decision`, `hospital_id`, `place`; all empty while the term is open), and
  `allocation_referring_term` links an allocation to its terms with the resolved hospital (`resolved_hospital_id`) and
  the strategy that resolved it (`resolved_by`: `decision`, `catalog_name`, `catalog_place`,
  `place_without_receiving`); both stay empty for an unresolved link. Neither table is part of research exports.

Rows are created by `VehicleRegistryInterface` (`VehicleRegistry`) and `ReferringTermRegistryInterface`
(`ReferringTermRegistry`), both with `INSERT … ON CONFLICT DO NOTHING` and shared by the import and the backfill, so
parallel runs never create a second row for one spelling or term.

### Cleanup of referring terms

The daily job `referring_term_cleanup` (`DeleteUnusedReferringTermsMessage`, 05:50 Europe/Berlin, #3279) deletes the open
terms that no allocation links to any more, for example after an import or the data of a hospital was deleted. A term can
contain a person's name, so it must not outlive its allocations. Decided terms stay, also without a link, so that a
rejected term is not proposed again. The job records only the number of deleted terms.

The job keeps terms that were created less than one day ago (#3486). A backfill creates a term first and writes the link
later, so the job must not delete the new terms of a running backfill. An unused term is therefore deleted at most two
days after it was created. The job runs in the same worker as the imports, so it never meets a running import.

## Import

`AllocationFreeTextFactsResolver` (Import context, runs after the dispatch area resolver) extracts the free text of
every imported row, links the vehicles, stores the pathogens and the unknown-candidate flag, links and resolves the
referring terms (the catalog is read once per import) and sets the version. The links are saved with the allocation,
so a rejected row leaves no link behind. A referring term rejected in the review is not linked again. A reprocess deletes the allocations with their links and links the same vehicle rows again;
the rows and their review state stay.

## Dry run and backfill

```bash
php bin/console app:allocation:extract-free-text
php bin/console app:allocation:extract-free-text --apply
```

Without `--apply` the command runs the extractor over every filled `allocation.notes` (in batches of 5,000 by id,
`FreeTextNotesQuery`) and writes nothing. With `--apply` it extracts the allocations that were never extracted or with
an older version (`FreeTextExtractionBackfill`, `FreeTextBackfillStore`): per batch of 5,000 it replaces their links,
stores their pathogens, resolves their referring terms and sets their version in one transaction, so a run can stop at
any time and be repeated. It writes no job run.

Both print counts only: allocations with a filled free text (or extracted), with one or more call signs, occurrences
with a regional code, distinct regional codes and those with at least 10 occurrences, occurrences per form and per
proposed type, allocations with a pathogen and with an unknown candidate, allocations per pathogen and allocations with
a referring term; `--apply` also the allocations with a referring hospital candidate, the term links per strategy and
the new vehicle spellings and terms. They never print text, call signs, regional codes, unknown words or terms.

After hospitals were added, renamed or moved, resolve the stored terms again; this needs no free text and writes only
the links whose result changed (`ReferringLinkReresolver`, `ReferringLinkStore`):

```bash
php bin/console app:allocation:resolve-referring-terms
```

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

Count of the referring terms on the mirror with extractor version 3 (2026-12-16, no decisions yet): 6,613 allocations
(1.0 %) hold a term, 6,614 links with 492 distinct terms (76 of them in at least 10 allocations). The catalog name
resolves 3,366 links, the catalog place 317, the place without the receiving hospital 7; 2,924 stay open for the
review. 3,690 allocations get a candidate, none has two different hospitals, and 49 catalog hospitals occur. About 450
of the open links name places where the catalog holds the same hospital twice (#2655); they resolve once the catalog
is cleaned up and the terms are resolved again.

## Review

### Vehicles

The vehicle review (`/tools/vehicle-review`, ADR 054) is a tool of the Tools section and follows the shared layout of
the review tools (#1402, [tools.md](../tools.md)). Administrators and hospital owners see it.

- **Worklist:** one row per spelling with regional code, call sign, type, dispatch centre, status and occurrences, in
  the tabs Open, Confirmed and Rejected, most occurrences first. Owners see only spellings that occur in the
  allocations of their own hospitals, with those counts; administrators see all. Aliases and spellings without links
  do not appear. The progress counts confirmed and rejected spellings.
- **Details page (#3241):** the title of a row opens a read-only page (`/tools/vehicle-review/{id}/details`) with code,
  call sign, type, dispatch centre, the context of the decision page and, for administrators, the aliases. The page of
  an alias names its main spelling instead of a type and a dispatch centre. Owners see only spellings of their own
  allocations. The "Review" button is there only for users who may decide, correct or unlink the spelling.
- **Decision page:** type and dispatch centre on the left, with the context: occurrences, how the spelling was
  written (prefix counts) and the dispatch centres of the allocations. Up to five sample allocations are in a table
  below the form. The page never shows free text. The type is preselected from the prefix written most often, otherwise the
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

### Referring hospital terms

The referring review (`/tools/referring-review`, ADR 054 section 7) uses the same layout and the same rights as the
vehicle review: administrators and hospital owners see it.

- **Worklist:** one row per term with the hospital (the decided one, or for an open term the proposal of the
  strategies: one hospital, the number of hospitals when they differ per allocation, or "No proposal"), status and
  allocations, in the tabs Open, Without proposal, Decided and Rejected, most allocations first. Owners see only terms
  in the allocations of their own hospitals, with those counts, and no Rejected tab (a rejected term has no links any
  more); administrators see all.
- **Details page (#3241):** the title of a row opens a read-only page (`/tools/referring-review/{id}/details`) with the
  decision, the allocations, the receiving hospitals, how the links resolve now and up to five sample allocations.
  Owners see only their own terms and counts, as on the decision page. The "Review" button is there only for users who
  may decide or correct the term.
- **Decision page:** the hospital select (all catalog hospitals) is preselected with the decided hospital or the single
  proposal, the place select (the address cities of the catalog) with the decided place or the place the term names.
  The context shows the allocations and the receiving hospitals, a table below the form up to five sample allocations;
  on the right how the
  links resolve now, with the strategy. It never shows free text.
- **Decisions:** "Assign hospital" stores the hospital, "Mark as place" the place (its hospital then follows per
  allocation as in `PlaceWithoutReceivingStrategy`), "Reject" marks the term as no catalog hospital and deletes its
  links; the term row stays, so import and backfill do not link it again. After a decision the links of that term are
  resolved again at once (`ReferringLinkReresolver` with the term id). An open term goes on to the next open one;
  "Skip" moves on without a decision. A decision applies to every allocation with the term, also those of other
  hospitals. Writes to the term go through Doctrine, so the audit log records person and time.
- **Corrections (administrators only):** on a decided term the same decisions change it, and "Reopen" hands it back to
  the strategies. A rejected term that is reopened gets its links back only with the next extraction of its
  allocations. Until then no allocation links to it, so the [cleanup](#cleanup-of-referring-terms) deletes it, and the
  extraction creates it again as an open term.

## Display

- **Case file:** the facts sit where they belong (`FreeTextCaseFacts`): the vehicles with type, exact call sign and
  dispatch centre in the transport card, the pathogens with the hint on a further one under "Infectious?" in the basic
  information, and the catalog hospitals the referring terms resolve to next to the secondary transport. Everyone who
  may open the case file sees them, as they see only their own hospitals' allocations (ADR 044). Rejected spellings are
  left out, an alias shows its canonical spelling, and an open spelling carries its status and a link to the review for
  those who may decide it. The free text and the referring terms are never shown.
- **Data catalog:** the allocation has the group "Free text" (extractor version, pathogens as a code set, further
  pathogen); `vehicle` (without call sign) and `allocation_vehicle` are objects of their own. The referring term tables
  are not listed; they are only used in the review.
- **Allocation list and export:** the filter "Vehicle type", see
  [explore-allocation-list.md](explore-allocation-list.md#vehicle-from-the-free-text).

## Change a rule

1. Change the extractor and the tables above, and raise `FreeTextFactExtractor::VERSION`.
2. Add an invented text with its expected result to `CallSignExtractorTest`, `VehicleTypeRuleTest`,
   `PathogenExtractorTest`, `ReferringTermExtractorTest` or `ReferringHospitalResolverTest`. Never use real
   free texts, not even shortened ones.
3. Run `app:allocation:extract-free-text` on the mirror before and after the change and note both counts in the pull
   request.

## Code locations

| Area | Path |
|---|---|
| Extractor, occurrence, form, type rule, vehicle key, pathogen and referring term extractors, dry run, backfill | `src/Allocation/Application/FreeText/Extraction/` |
| Referring hospital: catalog, strategies, resolver, re-resolve | `src/Allocation/Application/FreeText/Referring/` |
| Notes reader, hospital catalog reader (ADR 009) | `src/Allocation/Infrastructure/Query/FreeText/FreeTextNotesQuery.php`, `HospitalCatalogQuery.php` |
| Vehicle and term registries, backfill and link stores | `src/Allocation/Infrastructure/Repository/VehicleRegistry.php`, `ReferringTermRegistry.php`, `FreeTextBackfillStore.php`, `ReferringLinkStore.php` |
| Entities | `src/Allocation/Domain/Entity/Vehicle.php`, `AllocationVehicle.php`, `ReferringTerm.php`, `AllocationReferringTerm.php` |
| Import resolver | `src/Import/Infrastructure/Resolver/AllocationFreeTextFactsResolver.php` |
| Commands | `src/Allocation/UI/Console/Command/ExtractFreeTextCommand.php`, `ResolveReferringTermsCommand.php` |
| Review: services, type proposal | `src/Allocation/Application/FreeText/Review/` |
| Review: queries, voters, tool providers | `src/Allocation/Infrastructure/Query/FreeText/VehicleReviewQuery.php`, `ReferringReviewQuery.php`, `Infrastructure/Security/Voter/VehicleReviewVoter.php`, `ReferringReviewVoter.php`, `Infrastructure/Navigation/VehicleReviewToolProvider.php`, `ReferringReviewToolProvider.php` |
| Review: controllers, forms, templates | `src/Allocation/UI/Http/Controller/Vehicles/`, `Controller/Referring/`, `UI/Form/VehicleReviewType.php`, `ReferringReviewType.php`, `UI/Twig/templates/vehicles/`, `templates/referring/` |
| Display: case file, catalog, list filter | `src/Allocation/UI/CaseFile/FreeTextCaseFacts.php`, `UI/Twig/templates/allocations/show.html.twig`, `Application/DataCatalog/AllocationDataCatalogContributor.php`, `Application/Filter/VehicleFilterRule.php` |
| `VehicleType`, `VehiclePrefix`, `VehicleStatus`, `VehicleTypeBasis`, `VehicleDispatchAreaBasis`, `Pathogen`, `ReferringTermDecision`, `ReferringResolution` | `src/Allocation/Domain/Enum/` |
| Tests | `tests/Allocation/Unit/Application/FreeText/Extraction/`, `tests/Allocation/Unit/Application/FreeText/Referring/`, `tests/Allocation/Integration/Query/FreeText/FreeTextNotesQueryTest.php`, `tests/Allocation/Integration/Repository/`, `tests/Import/Integration/Application/MessageHandler/ImportAllocationsMessageHandlerFreeTextTest.php` |
