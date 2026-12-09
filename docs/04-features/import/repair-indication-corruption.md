# CSV indication corruption (issue 521)

Background of the one-time repair for [issue 521](https://github.com/nplhse/collaborative-ivena-statistics/issues/521): IVENA CSV quote handling, the blind 4-character indication prefix strip, and the STEMI/`\OMI\""` leftover that hid cases from statistics.

The repair command `app:import:repair-indication-corruption` and its production runbook were removed in v0.4-beta (#953) after the repair ran on all supported deployments. The causes below are fixed in the import, so new imports are not affected.

## What broke

Three independent defects stacked. Together they made STEMIs vanish from hospital statistics after May 2025 even though the rows were imported.

### 1. CSV quote / column shift

PHP `fgetcsv` / `str_getcsv` with enclosure `"` and a backslash escape splits fields that contain ASCII quotes (notably `STEMI / "OMI"`). Columns shift; `manv` often receives a dispatcher name; the row is classified as MCI and lands in `import_reject`.

**Going forward:** `IvenaQuotedCsvParser` uses RFC 4180 empty escape. When a line is fully quoted (`"…";"…"`), a `";"` field split recovers unescaped inner quotes without shifting columns.

### 2. Blind 4-character strip

`normalizeIndication()` always did `mb_substr($value, 4)`. When `pzc_und_text` was already a plain label, the first four letters disappeared and a stub `IndicationRaw` was created.

**Going forward:** strip only a leading `^\d{3}\s+` or `^\d{6}\s+` PZC prefix.

### 3. Mixed-quote IVENA exports (Kassel STEMIs)

Many production CSVs do **not** quote every cell. Rows start unquoted (`Leitstelle Kassel;1;…`) and only special fields are quoted. In those files the STEMI cell is already stored as `332 STEMI / \OMI\""` (backslash, then `OMI`, then `\""`).

That path never uses the lenient `";"` splitter (`startsQuoted` is false). Column count still matches the header, so the row imports as a **valid allocation**, not a reject. The repair command’s requeue step therefore **does not pick these imports up**.

`IndicationKey` originally treated `STEMI / \"OMI\"` and `STEMI / \OMI\""` as different hashes. Two raws existed:

| Role | Typical name | Review | Statistics |
|------|----------------|--------|------------|
| Intact | `STEMI / \"OMI\"` | matched → catalog `STEMI/“OMI“` (PZC 332) | visible |
| Garbled leftover | `STEMI / \OMI\""` | unreviewed, `normalized_id` NULL | **invisible** |

Dashboards join `allocation.indication_normalized_id` / `allocation_stats_projection.indication_normalized_id`. Unreviewed raws with `NULL` normalized id look like “no STEMIs”. NSTEMI (333) was unaffected, which looked like recoding.

**Going forward:** `IndicationKey::normalizeText()` maps `\OMI\""` (and the same leftover for other tokens) onto `"OMI"`, so both names share one hash. New imports attach to the matched raw instead of opening a stub.

Matching the garbled raw in the review UI is enough for the **catalog** row. Allocations are updated asynchronously (`BackfillAllocationsForIndicationRawMessage` on `async_priority_low`). Until that job runs, `allocation.indication_normalized_id` stays `NULL` and statistics stay empty.

## Why a “successful” repair command was not enough

The command did two things: merge raws that **already share a hash**, then requeue imports with **quote-shift rejects** and a readable CSV.

Kassel/Elisabeth STEMIs failed both gates:

- hashes differed (`\OMI\""` vs `\"OMI\"`) → no merge
- rows were not rejects → no requeue

Re-importing the same mixed-quote files without the hash fix would recreate the garbled stub.

## A garbled raw that is matched later

If a garbled raw still shows up in the indication review, match it in the review UI. The match dispatches
`BackfillAllocationsForIndicationRawMessage` on `async_priority_low`, which copies the normalized ID onto the
allocations **and** `allocation_stats_projection`. If the message is gone but allocations are still `NULL`:

```bash
php bin/console app:allocation:backfill-indications --rebuild-projection --apply
```

Without `--rebuild-projection` the allocation table is updated and dashboards that read the projection stay wrong.

## Related

- Parser: `SplCsvRowReader`, `IvenaQuotedCsvParser`
- Prefix strip: `AllocationRowNormalizationTrait::normalizeIndication()`
- Quote hash: `IndicationKey::normalizeText()`
- Review match → async backfill: `IndicationRawReviewService`, `BackfillAllocationsForIndicationRawMessage` (`async_priority_low`)
- Console backfill: `app:allocation:backfill-indications` — see [../allocation/indication-normalization.md](../allocation/indication-normalization.md)
- [../statistics/projection-and-materialized-views.md](../statistics/projection-and-materialized-views.md)
- Workers: [../../05-operations/messenger-workers.md](../../05-operations/messenger-workers.md)
