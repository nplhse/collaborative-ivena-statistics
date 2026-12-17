# Free-text evaluation

**Audience:** Maintainers who evaluate the IVENA free text on the local production mirror, and developers who
change the evaluation patterns.

The IVENA free text (`allocation.notes`, CSV column `freitext`) can contain personal data. Since #1549 the
application hides it everywhere; its only remaining use is the "field is filled" signal of
`AllocationProjectionDeduplicator`. It is not part of the [data catalog](data-catalog.md).

Decision D9 on #1571 says to evaluate the text before defining a positive list of facts that may be extracted. The
command `app:allocation:evaluate-free-text` does that evaluation. It prints **counts only** and never any text: no
samples, no examples and no frequent values. The maintainer reviews samples locally on the mirror and decides the
positive list. Extracting the listed facts into structured fields, no longer storing the free text on import, and
deleting the raw text are follow-up work for the release candidate and are not part of this command.

What is extracted, how it is stored and who confirms it is decided in
[ADR 054](../../02-architecture/decisions/054-free-text-extraction.md) (#2557); the extraction rules are in
[free-text-extraction.md](free-text-extraction.md).

## Scope

- Source: `allocation.notes` only. Rejected rows (`import_reject.row`), source files and backups are not evaluated.
- Period: the IVENA time `allocation.created_at`. Without `--from` the command counts all data. `--from`/`--to`
  follow the console conventions (both days inclusive, Europe/Berlin, at most 366 days, `--from` without `--to`
  through yesterday).
- Hospitals: every hospital, or the ids given with `--hospital` (repeatable).
- A note is **blank** when it is an empty string or only whitespace, and **filled** otherwise. Lengths, patterns and
  call signs only count filled notes.

## Run it on the mirror

The command is read only. It needs no `--apply` and has no web page.

```bash
php bin/console app:allocation:evaluate-free-text                        # all data, overall counts
php bin/console app:allocation:evaluate-free-text --by=hospital          # per hospital, small cells suppressed
php bin/console app:allocation:evaluate-free-text --by=month --from=2026-01-01 --to=2026-06-30
php bin/console app:allocation:evaluate-free-text --hospital=12 --min-cell=1   # exact counts, local use only
php bin/console app:allocation:evaluate-free-text --format=json > free-text-counts.json
```

| Option | Default | Effect |
|---|---|---|
| `--hospital=<id>` | all | Limit to these hospitals (repeatable) |
| `--from`, `--to` | all data | Limit the IVENA time |
| `--by=total\|hospital\|month` | `total` | Break the fill rate, lengths, patterns and call-sign summary down |
| `--min-cell=N` | `10` | Small-cell threshold (see below); `1` shows every count |
| `--format=table\|json` | `table` | `json` writes only the JSON document |

Exit codes: `0` success, `2` invalid options. Every pattern runs as a regular expression in PostgreSQL on every
filled note of the scope. On the whole mirror the command therefore scans the allocation table several times; the
runtime has not been measured yet.

## Output

| Section | Counts |
|---|---|
| Fill rate | Allocations, `NULL`, blank, filled, filled share |
| Length | Filled notes per length bucket in characters: 1–10, 11–25, 26–50, 51–100, 101–200, 201–254, `255 (max)`. The column holds at most 255 characters, so a note of exactly 255 characters was probably cut off |
| Patterns | Filled notes with at least one match per pattern, and their share of filled notes; `any_personal_data` counts notes with at least one personal-data indicator |
| Radio call signs | Notes with a call sign, notes with two or more, occurrences, date-like candidates, occurrences per separator variant and per prefix |
| Middle group × prefix | Occurrences per middle group (`82` in `3-82-1`) and prefix, over the whole scope (the breakdown is ignored) |
| Middle group × structured fields | Occurrences per middle group by `transport_type` (ground, air) and `is_with_physician`. This shows whether the middle group follows the vehicle type even when no prefix is written |
| Pattern definitions | Key, category and a short description of every pattern |

The JSON document has the same parts (`scope`, `fill`, `lengths`, `patterns`, `call_signs`, `middle_groups`,
`pattern_definitions`) and the number of suppressed cells (`suppressed_cells`).

## Small cells

Even counts can point to single cases if they are small and finely broken down. An example is "hospital 7, March:
2 notes with a phone number". The output is meant to be shared in the evaluation result on #1571, so the command
suppresses small cells by default:

- A count from 1 to `--min-cell` − 1 (default 1–9) is shown as `< 10`. In JSON it is `null`, and so is its share.
  0 stays 0.
- Exact are only the cells that cover every hospital and are not broken down, which means without `--hospital` and
  with `--by=total`.
- The middle-group cross tables are fine-grained and are suppressed in every scope.
- There is no secondary suppression, so a single hidden cell can be recovered from the total. Share a breakdown
  only together with its total if that is acceptable, or leave the breakdown out.
- `--min-cell=1` shows every count exactly. Use it only locally.

The threshold matches `MIN_CASES_PER_CELL` of the statistics pages
([statistics-filter-and-scope.md](../statistics/statistics-filter-and-scope.md#small-cells-1858)).

## Patterns

The patterns are defined in `FreeTextPatternCatalog` (`src/Allocation/Application/FreeText/`). They are PostgreSQL
regular expressions matched case-insensitively (`~*`). Umlauts are written as alternatives of both cases
(`(ü|Ü)`), because bracket classes and case folding of non-ASCII letters depend on the database encoding and locale.
`\m` and `\M` mark the start and end of a word. A pattern without `\M` also matches inflected forms
(`verleg` matches "Verlegung" and "verlegt").

The lists estimate frequencies; they do not extract anything. They match too much rather than too little. The
known over-matches are listed in the tables.

### Radio call signs

`CALL_SIGN_REGEX`: three groups of digits (1–2, 1–3, 1–2) separated by `-`, `/` or whitespace (also with spaces
around `-` or `/`), optionally after a prefix. More digits directly before or after the call sign, also across one
separator, rule a match out, so phone numbers such as `06 41 12 34` do not count. Every occurrence in a note counts.

| Prefix key | Matches |
|---|---|
| `florian` | `Florian` and one or two words (the place) |
| `rtw`, `nef`, `ktw`, `naw`, `itw` | The vehicle abbreviation, also without space (`ktw4-85-1`) |
| `rth` | `RTH` or `Christoph` |
| `none` | No prefix |

| Separator | Both separators are |
|---|---|
| `dash` | `-` |
| `slash` | `/` |
| `space` | whitespace only |
| `mixed` | different |

**Date-like** marks a candidate that could also be a date with slashes or dashes (`12/03/80`): first group 1–31,
middle group 1–12, last group two digits. These candidates are counted in the summary but left out of the
middle-group tables, because their middle group would be a month.

### Candidate facts

| Key | Looks for |
|---|---|
| `emergency_physician` | NA, NEF, NAW as words; Notarzt, Notärztin |
| `air_rescue` | RTH, ITH, Heli as words; Christoph, Hubschrauber |
| `intensive_transport` | ITW as a word; Intensivtransport, Intensivverlegung |
| `pre_alert` | Voranmeldung, Vorankündigung, vorab, angekündigt, avisiert |
| `resus_room` | Schockraum |
| `isolation` | MRSA, MRGN (also 3MRGN/4MRGN), VRE as words; Isol…, Infekt…, COVID, Corona, Influenza, Grippe, Noro |
| `transfer` | Verleg…, Rückverleg…, Zuverleg…, Sekundär… |
| `bed_capacity` | Bettennachweis, Kapazität, Bett/Betten as words, Intensivbett |
| `accompanying_person` | Begleit… |

### Personal-data indicators

These categories must never be extracted. The command only counts them.

| Key | Looks for | Known over-matches |
|---|---|---|
| `date` | `DD.MM.YY` or `DD.MM.YYYY` | Any date, not only dates of birth |
| `date_of_birth_keyword` | geb, geboren, Geburtsdatum, Jahrgang, Jg as words | – |
| `phone_number` | `+49` or a leading `0` followed by at least six digits, separators allowed | Other long numbers that start with 0 |
| `phone_keyword` | Tel, Telefon, Handy, Mobil, Rückruf, Rufnummer as words | – |
| `street_address` | Straße/Strasse/Str./Weg/Gasse/Platz/Allee/Ring/Damm followed by a house number | Words that end in "ring" or "weg" followed by a number |
| `postal_code` | Five digits followed by a word | Other five-digit numbers followed by a word |
| `name_indicator` | Herr, Frau, Hr, Fr, Name, Vorname, Nachname as words | "Fr" as Friday |
| `email_address` | `local@domain.tld` | – |

## Change a pattern

1. Change `FreeTextPatternCatalog` and the tables above.
2. Add an invented note for the new case to `FreeTextPatternQueryTest` or `FreeTextCallSignQueryTest`, with the
   expected counts in the doc comment. Never use real notes, not even shortened ones.
3. `EvaluateFreeTextCommandTest` checks that no fixture note, and no distinctive part of one, appears in the table
   or JSON output.

## Code locations

| Area | Path |
|---|---|
| Patterns, scope, small-cell rule, `FreeTextEvaluator` (applies the rule) | `src/Allocation/Application/FreeText/` |
| Reader contracts | `src/Allocation/Application/Contracts/FreeText*ReaderInterface.php` |
| Queries (ADR 009) | `src/Allocation/Infrastructure/Query/FreeText/` |
| Command | `src/Allocation/UI/Console/Command/EvaluateFreeTextCommand.php` |
| Tests | `tests/Allocation/Integration/Query/FreeText/`, `tests/Allocation/Functional/Command/EvaluateFreeTextCommandTest.php`, `tests/Allocation/Unit/Application/FreeText/` |
