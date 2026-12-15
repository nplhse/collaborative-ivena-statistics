# Free-text extraction

**Audience:** Developers who change how facts are read from the IVENA free text.

[ADR 054](../../02-architecture/decisions/054-free-text-extraction.md) decides which facts are read from the IVENA free
text (`allocation.notes`, CSV column `freitext`) before the raw text is no longer stored. This page describes the rules.
Only call signs and a dry run are implemented so far; storage, import, backfill, review and pathogens follow in later
steps of #2557.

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

## Dry run on the stored free texts

```bash
php bin/console app:allocation:extract-free-text
```

The command runs the extractor over every filled `allocation.notes` (in batches of 5,000 by id,
`FreeTextNotesQuery`) and prints counts only: allocations with a filled free text, with one or more call signs,
occurrences with a regional code, distinct regional codes and those with at least 10 occurrences, occurrences per form
and per proposed type. It never prints text, call signs or regional codes, and it writes nothing. Storing the facts
(`--apply`) follows with their storage. On the production mirror it takes about 20 seconds.

First run on the mirror (2026-12-15, extractor version 1): 61 % of the 654,000 filled free texts hold at least one call
sign; of 430,000 occurrences 395,000 are full, 34,000 short and 900 compact; 57 % carry a regional code; the proposed
types are RTW 359,000, NEF 40,000, KTW 27,000 and unknown 4,000.

## Change a rule

1. Change the extractor and the tables above, and raise `FreeTextFactExtractor::VERSION`.
2. Add an invented text with its expected result to `CallSignExtractorTest` or `VehicleTypeRuleTest`. Never use real
   free texts, not even shortened ones.
3. Run `app:allocation:extract-free-text` on the mirror before and after the change and note both counts in the pull
   request.

## Code locations

| Area | Path |
|---|---|
| Extractor, occurrence, form, type rule, dry run | `src/Allocation/Application/FreeText/Extraction/` |
| Notes reader (ADR 009) | `src/Allocation/Infrastructure/Query/FreeText/FreeTextNotesQuery.php` |
| Command | `src/Allocation/UI/Console/Command/ExtractFreeTextCommand.php` |
| `VehicleType`, `VehiclePrefix` | `src/Allocation/Domain/Enum/` |
| Tests | `tests/Allocation/Unit/Application/FreeText/Extraction/`, `tests/Allocation/Integration/Query/FreeText/FreeTextNotesQueryTest.php` |
