# Indication normalization

Raw indications from import (`IndicationRaw`) are matched to normalized indications (`IndicationNormalized`) via a review worklist.

## Review worklist

Route: `GET /tools/indication-review` (`app_tools_indication_review`)

Requires `IndicationRawReviewVoter::VIEW` (`ROLE_PARTICIPANT`) on every review route. Path `access_control`
on `/tools` only requires `ROLE_USER`, so the voter is the participant check (before #1128 the
`/explore` rule also required `ROLE_PARTICIPANT`).

Part of the Tools section (`/tools`, [ADR 031](../../02-architecture/decisions/031-tools-section-and-tool-registry.md)), listed by
`IndicationReviewToolProvider`. Breadcrumbs start at Tools; the Explore indication list, the catalogue
normalization card and the mapping-quality warnings link to the worklist.

Above the table the worklist shows its progress (#1402): "x of y raw indications reviewed" over all raw indications,
reviewed meaning matched, not matchable or ignored; unreviewed ones and proposals waiting for approval are open
(`IndicationRawOccurrenceQuery::reviewProgress()`). For users who may edit matches, failing mapping checks show as one
compact line above it ("n quality checks report problems", red when one of them is a FAIL, yellow otherwise); the
individual checks with count and hint unfold on demand. The catalogue detail page in Explore keeps its full card.

The pre-#1128 URLs under `/explore/indication/raw/review…` redirected to the tool routes until v0.3; since
v0.4-beta they answer 404 (#1160).

### Worklist segments

| Segment | Description |
|---------|-------------|
| `open` | All open items |
| `unreviewed` | Not yet reviewed |
| `needs_review` | Flagged for review |
| `new` | Recently imported |
| `top_open` | Most frequent open |
| `matched` | Successfully matched |
| `not_matchable` | Cannot be matched |
| `ignored` | Deliberately ignored |

### Details page

The title of a row, in the worklist and in the Explore list of raw indications, opens a read-only details page (#3241):
status, proposed or assigned indication, occurrences, who proposed and who reviewed the match, comment and sample
allocations. "Review" in the row opens the decision page. The details page shows its "Review" button only to users who
may edit matches or review the item. A raw indication without a name has the title "Without name".

The occurrences count the allocations of all hospitals. Only users who may edit matches (reviewers and administrators)
see them, on both pages, in the worklist and in the Explore lists of indications, and only they can sort by them (#3292).
The page of a normalized indication follows the same rule. The samples come only from hospitals the user may see
(`IndicationRawReviewScope`), on both pages.

### Review actions

| Action | Route | Path |
|---|---|---|
| Look at the details | `app_tools_indication_review_show` | `GET /tools/indication-review/{publicId}/details` |
| Review and match | `app_tools_indication_review_item` | `GET\|POST /tools/indication-review/{publicId}` |
| Skip | `app_tools_indication_review_skip` | `GET /tools/indication-review/{publicId}/skip` |
| Start matching | `app_tools_indication_review_start_matching` | `GET /tools/indication-review/start/matching` |
| Start reviewing | `app_tools_indication_review_start_reviewing` | `GET /tools/indication-review/start/reviewing` |

`GET|POST /explore/indication/raw/assign/{publicId}` (`app_explore_indication_raw_assign`) is an older
entry that redirects to the review page.

Business logic: `IndicationRawReviewService`

## Import text rules

`AllocationRowNormalizationTrait::normalizeIndication()` strips a leading PZC prefix from `pzc_und_text` only when the cell matches `^\d{3}\s+` or `^\d{6}\s+`. A plain label is stored unchanged (no blind 4-character cut).

`IndicationKey::normalizeText()` collapses whitespace, treats ASCII `"`, typographic `“”„`, leftover `\"`, and the mixed-quote leftover `\OMI\""` as the same quote, and removes spaces around `/`. Quote variants of the same PZC + label share one `IndicationRaw` hash.

Background of the one-time repair of stubs, quote variants, and the mixed-quote STEMI leftover (`\OMI\""`): [repair-indication-corruption.md](../import/repair-indication-corruption.md).

## Permissions

| Action | Roles |
|--------|-------|
| View worklist and details | `ROLE_PARTICIPANT` |
| Edit match | `ROLE_PARTICIPANT` + `ROLE_REVIEW_INDICATIONS` |
| Review | Both roles; admin always; not the first matcher |

Four-eyes rule (#1868): a target is chosen only on an `unreviewed` item, with "Propose match" or the admin's
"Match and approve". While an item is `needs_review`, the page shows the proposed target read-only, and
approving accepts exactly that target; a posted target that differs is refused. A reviewer who disagrees
rejects the proposal, which returns the item to `unreviewed` for a new proposal. The voter refuses the review
when the first matcher or the reviewer has no id (#1870).

A match can only be rejected while it awaits approval, and only an open item can be ignored or marked as not
matchable. A form that was opened before the decision is refused with a message (#3463).

In the field for the normalized indication, an incomplete text is accepted only when exactly one entry starts with it;
the field then shows the complete name (#3464).

### Correct an approved match

An approved match can be changed on the decision page of the item (#3456, `IndicationRawReviewService::correctMatch()`):

- **Administrators** choose the new target with "Correct match". It applies at once.
- **Reviewers** choose it with "Propose correction". The item is `needs_review` again, and another person approves or
  rejects the correction. Until then `target_id` holds the proposed target and `normalized_id` the approved one. Imports
  and the backfill read `normalized_id`, so the approved match stays in use. A rejected correction restores it. While a
  correction is pending, the item cannot be ignored or marked as not matchable. The lists of raw indications per
  normalized indication and the reference catalogue export show the proposed target, as for every open proposal.

After the approval the job below moves all allocations (primary and secondary indication), their projection rows and
the MCI cases of the raw indication to the new target. Numbers by indication and by indication group can therefore
change for past periods. A resuscitation value that the import derived from the indication stays as it is until the
import is processed again.

## Backfill command

Matching a raw in the review UI sets `indication_raw.normalized_id` immediately and dispatches `BackfillAllocationsForIndicationRawMessage` on `async_priority_low`. Until that job runs, allocations and MCI cases keep their previous `indication_normalized_id` (NULL after the first match), and the statistics do not follow yet. The command fills only empty values of allocations; the job also replaces a previous match and updates MCI cases. Consume the queue or run this command with `--rebuild-projection`.

```bash
php bin/console app:allocation:backfill-indications          # preview: rows that would change
php bin/console app:allocation:backfill-indications --apply
```

| Option | Description |
|--------|-------------|
| `--apply` | Write the changes; without it the command only reports |
| `--skip-raw-sync` | Skip raw table sync |
| `--skip-allocations` | Skip allocation copy |
| `--rebuild-projection` | Rebuild stats projection after backfill |

Service: `BackfillAllocationIndicationNormalizedService`

Async variant: `BackfillAllocationsForIndicationRawMessage` → `BackfillAllocationsForIndicationRawHandler`.

## Consistency check

```bash
php bin/console app:check:indication-review                  # table, exit code 1 when a FAIL check reports issues
php bin/console app:check:indication-review --format=json
php bin/console app:check:indication-review --show-samples   # sample row IDs of WARN/FAIL checks
```

## Code locations

- `src/Allocation/UI/Http/Controller/Indications/IndicationRawReviewWorklistController.php`
- `src/Allocation/UI/Http/Controller/Indications/ReviewIndicationRawController.php`
- `src/Allocation/Infrastructure/Security/Voter/IndicationRawReviewVoter.php`

## Related

- [../../02-architecture/permission-model.md](../../02-architecture/permission-model.md)
- [explore-allocation-list.md](explore-allocation-list.md)
- [CSV indication corruption (issue 521)](../import/repair-indication-corruption.md)
