# ADR 050: Carry over match decisions when an import is reprocessed

**Status:** moved to the ED visit plugin as its [ADR 004](https://github.com/nplhse/cois-ed-visit/blob/main/docs/decisions/004-carry-over-of-match-decisions-on-reprocess.md)

This decision belongs to the ED visit plugin, which has its own repository since January 2027 ([ADR 061](061-application-installations-and-plugins.md)). The ADR of the plugin is the one that is maintained. This text stays as an archive with its history and its issue numbers, and is not updated any more. Paths that start with `plugins/ed-visit/` are now in the [repository of the plugin](https://github.com/nplhse/cois-ed-visit).

Amends the consequences of [ADR 029](029-encounter-import-lifecycle.md) and
[ADR 030](030-encounter-allocation-matching.md) for reprocessing, requeueing and the deduplication of
allocations. Deletion is unchanged.

## Context

Reprocessing, requeueing or redelivering an **allocation** import removes all of its allocations and writes
them again with new ids (ADR 029 rejected upserts). Links and review decisions reference the allocation, so
`EncounterMatchDataRemover` deletes them in the cleanup before the run. The matcher afterwards recreates
only automatic links. Confirmed links, rejected pairs, decided conflicts, swaps and match validation verdicts
on these allocations are lost and have to be reviewed again. The deduplication after an allocation import
deletes duplicate allocations of other, older imports and loses their decisions by cascade, even without a
reprocess.

Reprocessing an **`ed_visit`** import reconciles its visits by fingerprint (amendment #1300 of ADR 029). A
visit whose fingerprint input changed (for example an ED admission documented later) is removed with its ED
matching history and inserted as a new visit with a new encounter. The old encounter keeps its assignment, so
the allocation stays blocked until the encounter cleanup removes the empty encounter, and the new visit stays
unlinked.

A reprocess after a bug fix, or a batch requeue, therefore throws away review work that can take hours
(#2108). Constraints:

- Allocations have no natural key; their ids and public ids are new after every run.
- The ED visit fingerprint contains the time anchor by design, and the server never sees the case number
  (ADR 027, ADR 029).
- Import must not depend on Encounter or the `ed_visit` plugin (ADR 007).
- The matcher never changes a manual decision (ADR 030).

## Decision

### Identity of an allocation across runs

An allocation is "the same" allocation as before when it has the same **carry-over key**: the duplicate key
of `AllocationProjectionDeduplicator`, i.e. `hospital + case_id_hash + event fingerprint`. The event
fingerprint covers `created_at`, `arrival_at`, age, gender, urgency, speciality, department, assignment,
dispatch area and raw indication. Allocations without `case_id_hash` use the deduplicator's other strategy,
`hospital + event fingerprint`, so the key is the same partition the deduplicator uses.

The deduplication runs after every allocation import, so the key is unique within a hospital once an import
has completed. If a fix changes one of the key's fields, the allocation counts as a different one: its
decisions are dropped and counted.

### Snapshot and restore (no stable ids)

Allocation ids stay unstable. Decisions are kept in a snapshot keyed by the carry-over key and restored to
the new allocations:

1. **Snapshot.** A new Import extension point (a sibling of `ImportDataRemoverInterface`, documented in
   [extension-points.md](../extension-points.md)) is called by `ImportPreviousRunCleanupService` **before**
   the data removers, i.e. only when a run replaces the data of an earlier run or attempt (reprocess,
   requeue, redelivery and the resume of a failed run), **never on deletion**. The `ed_visit` plugin
   implements it and writes the decisions of the import's allocations into a snapshot table of its own.
   Import knows nothing about what the participants keep.
2. **Cleanup.** The removers run as today and remove links, decisions and effective assignments of the
   import's allocations. On a rerun the plugin queues no matcher run at this point; the run after the restore
   covers these days.
3. **Restore.** A synchronous listener of the plugin on `ImportCompleted` restores the snapshot to the new
   allocations **before** it queues the matcher run, so the matcher sees the restored decisions as manual
   decisions and fills in the rest. The matcher run covers the days of the new allocations and the days the
   snapshot names.
4. **Failure.** `ImportFailed` restores nothing. The snapshot stays for the next successful run of the same
   import. A later snapshot of the same import adds to it and never replaces it: an entry already in the
   snapshot is only overwritten by a decision that exists in the database at the time of the later snapshot.
   Snapshots that no successful run has consumed are removed after a configurable retention period
   (default 90 days); their decisions are then lost as they are today.

### Deduplication across imports

When the deduplication after an allocation import deletes a duplicate allocation of **another** import, its
decisions move to the kept allocation with the same key, with the same snapshot and restore. Import calls
the same extension point with the allocations it is about to delete before the deduplication deletes them;
the restore runs on the `ImportCompleted` of the triggering import.

### What is carried over

| Item | Carried over |
|---|---|
| `confirmed` links (also from decided conflicts, swaps and "correct" verdicts) | yes, as `confirmed` with the effective assignment |
| `rejected` pairs | yes |
| Match validation items of the allocation, with their verdicts | yes, pointing to the new allocation |
| `auto_accepted` links | no; the matcher recreates them |
| Open proposals | no; the matcher recomputes them (ADR 030) |

- Restored decisions keep their original `decided_by` and `decided_at`, score, contributions, pass and
  matcher version. The restore does not rescore them.
- The partner of a restored decision is the encounter it named. It is not touched by an allocation rerun.
- A decision is restored only when its encounter still exists and neither side has an effective link to
  another partner by then; otherwise it is dropped and counted.
- **Audit:** each restore writes the audit action `encounter.match.carried_over` with the import, the
  old and the new allocation id and the encounter. Restores of one run share one audit intent.
- **Report:** each restore reports how many decisions were **restored**, **dropped** (key not found among
  the new allocations, encounter gone, or a side already linked elsewhere) and **ambiguous** (the key matches
  more than one allocation, or two entries of the snapshot claim the same allocation or encounter). The
  counts are logged and shown on the import.

### `ed_visit`: a visit whose fingerprint changed

The reconciliation of an `ed_visit` reprocess runs in one transaction (#1300). The replacement is decided
there; it needs no snapshot.

- **Same visit.** Per `case_key` (case pseudonym) within the import: when **exactly one** visit of the import
  is no longer in the file and **exactly one** new row is inserted, the new visit is "the same" visit. It
  takes over the old **encounter** (with its records of other schemas and its uid), which gets the new base
  data (anchor, age, sex). So no allocation stays assigned to an encounter without a visit.
- **Decisions become proposals.** The time anchor changed, and a decision rests on the data it was made on
  (ADR 029). A `confirmed` link of the old visit becomes a **proposal marked "previously confirmed"** with its
  original `decided_by` and `decided_at` as provenance; the effective assignment is released. Unlike other
  proposals, it is kept by matcher runs and **reserves both sides**: neither the allocation nor the visit is
  linked automatically to another partner until a person confirms or rejects it in the review.
- `rejected` pairs of the old visit are dropped and counted; the matcher may propose the pair again with the
  new anchor. `auto_accepted` links are removed with their assignment; the matcher recomputes them.
- Match validation items of the old visit stay as the history of their sample. Their verdicts no longer act
  on the link; the link follows the proposal rule above.
- **Ambiguous** (several removed or several new visits with the same `case_key`): the new visits get new
  encounters, as today. The old encounters release their assignment at once, so the allocation can be
  matched again; the empty encounters go with the encounter cleanup as today.
- The reprocess report counts replaced visits, carried-over proposals, dropped decisions and ambiguous cases.
  The audit action is `encounter.match.carried_over` as for allocations.

### Deletion

Deleting an allocation or `ed_visit` import keeps today's behaviour: its links, decisions and validation items
are removed and nothing is carried over. A deliberate deletion means the data is wrong.

## Consequences

**Positive:**

- Reprocessing or requeueing an allocation import with unchanged content keeps all manual decisions and
  validation verdicts; the share of linked ED visits stays stable instead of dropping until the review is
  redone.
- The deduplication no longer loses decisions of the allocations it replaces.
- A later documented ED admission no longer blocks an allocation or makes a reviewer start from scratch.
- Import stays independent of Encounter; the snapshot is an extension point like the data removers.

**Negative:**

- Decisions of an allocation whose key fields a fix changes are lost; the report shows how many. A fix that
  changes one key field for all rows (for example a parser change of `created_at`) loses all decisions of the
  import, as before.
- A snapshot table and a retention job are added; a failed run keeps decisions only in the snapshot until the
  next successful run or the end of the retention period.
- A "previously confirmed" proposal keeps both sides out of automatic matching until a person decides.
- The ED visit replacement relies on the case pseudonym, which groups visits but does not identify one
  (ADR 029). Cases with several visits in one reprocess are treated as ambiguous.

**Statistics impact:** only the numerator "linked" (share of linked ED visits and everything derived from
links: encounter analytics, case course, match validation) changes: it stays at its value before the reprocess
instead of dropping. Population, filters and scope, denominators, period boundaries and comparison groups do
not change. Unknown values: allocations whose decisions are dropped count as unlinked until the matcher or a
person links them, as today. Visits with a "previously confirmed" proposal count as unlinked until confirmed.

## Alternatives

- **Stable allocation ids (upsert instead of delete and insert):** rejected; it changes the import pipeline for
  all contexts and consumers, and ADR 029 already rejected upserts.
- **A key without the event fields (case id hash only):** rejected; IVENA case numbers repeat across years and
  are missing for some rows, which is why the deduplicator adds the event fingerprint.
- **Restore effective links for a changed `ed_visit` fingerprint:** rejected; the decision was made on another
  time anchor. Showing it as a proposal keeps the work visible without asserting it.
- **Carry over on deletion too:** rejected; a deletion should remove everything the import created.
- **Restore inside Import:** rejected; Import would have to know about encounter links (ADR 007).

## References

- [029-encounter-import-lifecycle.md](029-encounter-import-lifecycle.md)
- [030-encounter-allocation-matching.md](030-encounter-allocation-matching.md)
- [007-bounded-contexts-and-dependency-directions.md](007-bounded-contexts-and-dependency-directions.md)
- Issues #2108, #1300, #1980
