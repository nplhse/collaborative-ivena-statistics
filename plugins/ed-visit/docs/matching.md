# Matching

Summary of [ADR 030](../../../docs/02-architecture/decisions/030-encounter-allocation-matching.md):

- Same hospital; pass 1 EMS arrivals, −20 … +45 min, age ±2; pass 2 the rest, −30 … +90 min, age ±5.
- Features: time difference, gender, age difference, arrival route, physician vehicle, work accident.
  MTS category, MTS indicator and admitting department are not used. Since matcher `1.2.0` (#1154) pass 2 adds
  a bonus of 0 … +3 when PZC and MTS diagram are plausible together in the active snapshot
  ([plausibility table](plausibility.md)); pass 1 never uses the diagram.
- Score 0.0–1.0 with competition between candidates, shown as agreement with feature contributions.
- `auto_accepted` (≥ 0.90, no conflict: no other allocation reaches 0.90 for the same visit in the
  same pass) is an effective link with visible automatic origin;
  `proposed` (≥ 0.50) needs a decision; manual decisions are sticky.
- Pass 1 reserves both sides; later runs only fill gaps and never reassign links. The review may
  propose a targeted swap.

Implemented in #1053 (matcher version `1.0.0`); production matcher since #1154: `1.2.0` (`1.1.0` before; see [ADR 030](../../../docs/02-architecture/decisions/030-encounter-allocation-matching.md#matcher-versions) and the matcher versions below). The review is #1054 ([Match review](match-review.md#match-review)); the overview and the case card (#1055) show links as described in [Statistics in the pilot](statistics-and-pages.md).

**Table `encounter_match`**, one row per pair of allocation and visit: `status` (`auto_accepted`,
`proposed`, `confirmed`, `rejected`), `conflict`, `score`, `points`, `contributions` (points per feature),
`pass`, `matcher_version`, `time_anchor` (`admission`, or `assessment` as marked substitute),
`time_difference_minutes` (anchor − IVENA arrival), `plausibility_snapshot_id`, `plausibility_level` and
`plausibility_decisive` (since `1.2.0`, see below), `decided_by`/`decided_at` (manual decisions only;
a check constraint enforces it) and `created_at`. Partial unique indexes make effective links
(`auto_accepted`, `confirmed`) one-to-one on both sides. The row goes with its visit, its allocation and
its hospital (`ON DELETE CASCADE`); a deleted user leaves the decision with `decided_by` empty.

**Score**: each candidate visit of an allocation weighs 2^points, the "no match" option 2^4; a
candidate's score is its share of the total weight (`MatchPlanner`, points in `FeatureScorer`). The
points and the "no match" weight were set by judgement for v1 (ADR 030); the
[match validation](match-review.md#match-validation) measures them. They live in `MatchWeights` with their version
(`MatchWeights::production()`, currently `MatchWeights::v1_2()`, `1.2.0`); a new matcher version is a new
set of points with a new version, which `MatchPlanner::VERSION` names and every written row stores.

| Feature | Points (`1.2.0`; earlier versions where different) |
|---|---|
| time: matching anchor − IVENA arrival | −5 … +15 min: +4; −20 … −6 or +16 … +30: +3 (v1: +2); +31 … +45: 0; otherwise (pass 2): −2 |
| gender | equal: +2; male vs female: −2 (v1: −4); one side diverse: 0 |
| age difference | 0: +2; 1: +1; 2: 0; 3–5 (pass 2): −2 |
| arrival route | EMS: +1; unknown: 0; self-presenter (pass 2): −2 |
| physician vehicle ↔ IVENA "with physician" | physician vehicle and physician: +2; ambulance with physician (rendezvous system, `physician.rendezvous`): +1 (`1.0.0`, `1.1.0`: −1); physician vehicle without, or patient transport with physician: −1; otherwise 0 |
| work accident ↔ IVENA work accident | both: +2; one side only: −1; neither: 0 |
| plausibility (pass 2 only, since `1.2.0`) | bonus of the allocation's PZC × the visit's canonical MTS diagram in the active snapshot, 0 … +3 ([plausibility table](plausibility.md)); never negative |

**Plausibility bonus** (`1.2.0`, ADR 030 amendment, ADR 033): pass 2 reads the snapshot active when the run
starts (`PlausibilityLookup::active()`) and adds, for every candidate, the bonus of its cell (exact PZC × diagram,
or the PZC's problem area × diagram when the exact cell has too few observations; stored alias codes resolve to the
canonical diagram), at most `MatchWeights::$plausibilityCap` (+3), as contribution `plausibility` (0 included). It
competes like any other point; candidates, windows, thresholds and the conflict rule are unchanged. No PZC (no
normalized indication), no diagram, no cell or no active snapshot: 0. Pass 1 adds nothing and records nothing. Each
pass-2 pair stores `plausibility_snapshot_id` (null without active snapshot; the reference keeps active and retired
snapshots from being deleted), `plausibility_level` (`exact`, `area` or `none`) and `plausibility_decisive`: its
score with the bonus removed from every candidate of the allocation in that pass stays below the threshold of its
status (0.90 for an automatic link, 0.50 for a proposal), so the bonus decided it. Pairs of pass 1, of earlier
versions and manual pairs are never decisive. The bonus can also lower a pair: a competitor's bonus takes share of
the score, so an automatic link becomes a proposal or a proposal is not stored. Nothing marks such a pair (it is
not decisive, or there is no row); `app:encounter:evaluate-matcher` counts these allocations ("worse with the bonus"). The match review and the validation score candidates as in pass 2, with the bonus of
the active snapshot, and a pair confirmed there without a stored row records snapshot and level, never decisive.

Example (as in the unit tests): arrival 10:00, admission 10:07, male vs female, same age, ambulance:
4 − 2 + 2 + 1 = 5 points, 32 / 48 = 0.6667, a proposal of pass 1. With PZC 711 and the diagram "Urologisches
Problem" (seed area "Urologie", +3) pass 2 gives 8 points, 256 / 272 = 0.9412: an automatic link, decisive
(0.6667 < 0.90). An ambulance with IVENA "with physician" and everything else matching scores
4 + 2 + 2 + 1 + 1 = 10 points, 1024 / 1040 = 0.9846 (`1.1.0`: 8 points, 0.9412).

Example: arrival 10:00, ED admission 10:07, same gender and age, ambulance: 4 + 2 + 2 + 1 = 9 points; alone
it scores 512 / (16 + 512) = 0.9697 and becomes `auto_accepted`. A second visit at 10:06 with the same
values gives both 512 / 1040 = 0.4923: nothing is proposed. Admission at 10:20 instead ("near"):
3 + 2 + 2 + 1 = 8 points, 256 / 272 = 0.9412, `auto_accepted` (v1: 7 points, 0.8889, a proposal). Admission
at 10:07 but male vs female: 4 − 2 + 2 + 1 = 5 points, 32 / 48 = 0.6667, a proposal (v1: 3 points, 0.3333,
nothing). Times are compared on the local wall clock at minute precision.

**Matcher versions** (ADR 030): `1.0.0` (points by judgement), `1.1.0`
(`time.near` +3, `gender.different` −2, after the validation of one pilot hospital, October 2026) and `1.2.0`
(`physician.rendezvous` +1, plausibility bonus in pass 2, cap +3) are all defined; `1.2.0` is the production
matcher. Stored pairs keep the version that scored them. A new version
rescores nothing in bulk: automatic links and manual decisions stay with their old version, open proposals
are recomputed with the new version by the next run over their allocations (after an import, or
`app:encounter:match`), and unlinked cases are matched with it on that run. Activating or retiring a
plausibility snapshot follows the same rule (ADR 033): links and decisions stay, open proposals change on the next
run over their allocations.

**Rollout of `1.2.0`**: the migration adds the three plausibility columns; existing pairs get no snapshot, no level
and `plausibility_decisive` false. Nothing is rescored on deploy. Until an administrator or reviewer activates a
snapshot, `1.2.0` differs from `1.1.0` only by the rendezvous rule. To apply `1.2.0` and a newly activated snapshot to
open proposals and unlinked cases of past months, run `app:encounter:match --hospital=<id> --from=… --to=… --apply` per
hospital; check the effect first with `app:encounter:evaluate-matcher --snapshot=<id>`.

**Runs** (`EncounterMatcher`, one transaction under the encounter hospital lock, which the review and the import take too). An automatic link is also written as the encounter's effective assignment in the same transaction (#1300):

1. Scope: the allocations of one hospital whose IVENA arrival falls on the given days; candidate visits
   from the pass windows around them, whatever their day.
2. Existing effective links reserve both sides; rejected pairs are left out; open proposals of the
   scope's allocations are dropped and recomputed. Links and manual decisions are never changed.
3. Pass 1, then pass 2 (`MatchPlanner`, pure). Within a pass all claims are computed first; a claim
   ≥ auto-accept becomes a link unless another allocation also reaches it for the same visit (then all
   such claims become proposals with `conflict` and nothing is reserved). A pair proposed in pass 1 keeps
   its pass-1 result.
4. Proposals touching a side that is now linked are removed.

**Triggers** (`MatchEncountersMessage`, queue `low`):

| Event | Days |
|---|---|
| `EncountersImported` (encounter import with new visits) | the visits' anchor days, each widened by one day on both sides |
| `ImportCompleted` of an allocation import, if the hospital has encounter data | the arrival days of its allocations |
| Deletion of an allocation or encounter import, reprocess of an encounter import (`EncounterMatchDataRemover`) | the arrival days of its allocations and the days around its visits; the import's rows are left out and the run waits 30 s for the deletion to commit |
| Restore after a rerun or deduplication of an allocation import (`RestoreMatchDecisionsListener`) | the arrival days of the allocations whose decisions were kept, after the restore |

Deleting an allocation import removes the links and manual decisions of its allocations (ADR 030, as ADR 029
does for encounter imports). Reprocessing or requeueing it, and the deduplication after an import, carry the manual
decisions over to the new or kept allocations ([carry-over](#carry-over-on-reprocess)); the next run links the rest
automatically.

**Proposals across runs**: open proposals are not kept; each run recomputes those of its allocations. A
pair proposed in pass 1 keeps its pass-1 score when pass 2 sees it again, and proposals touching a side
that is linked at the end of the run are removed. Exception: a proposal marked "previously confirmed"
(`previously_confirmed`, [carry-over](#carry-over-on-reprocess)) is kept and reserves its allocation and visit like a
link until a person decides; a decision ends the mark.

## Carry-over on reprocess

ADR 050, #2108. Manual work survives reprocessing, requeueing and the deduplication; deletion still removes
everything.

**Allocation imports.** The carry-over key of an allocation is the deduplication key (`AllocationIdentityKey`):
hospital, `case_id_hash` and the event fingerprint (created and arrival time, age, gender, urgency, speciality,
department, assignment, dispatch area, raw indication).

1. Before a rerun removes the import's allocations (`ImportRerunParticipantInterface::beforeRerun()`), and before the
   deduplication after a run deletes duplicates of other imports (`beforeDuplicatesRemoved()`),
   `MatchDecisionSnapshot` keeps their `confirmed` and `rejected` pairs and their match validation items (with or
   without verdict) under the key, in `encounter_match_carry_over` (one row per import) and its item tables. During a
   rerun cleanup `EncounterMatchDataRemover` queues no matcher run.
2. After the next successful run (`ImportCompleted`, before the matcher) `MatchDecisionRestorer` writes them for the one
   allocation of the hospital with the key: decisions with their original person, time, score and matcher version,
   validation items in their sample and position with their verdict. Under the encounter hospital lock and the audit
   intent `encounter.match.carried_over`. Then a matcher run covers the kept days; automatic links are recreated.
3. Outcomes, counted separately for decisions and validation items: **restored**; **dropped** (no allocation with the
   key, visit or sample gone, the pair decided differently since, a side linked elsewhere, or the position taken);
   **ambiguous** (several allocations with the key, or two kept links claiming one allocation or visit).
4. A failed run restores nothing; the carry-over stays pending and is added to by the next attempt. Pending
   carry-overs older than `ed_visit.matching.carry_over_retention_days` (90) end, counted as dropped, the next time
   a carry-over is kept or restored.

**ED visit imports.** A visit whose fingerprint changed takes over its encounter when it is the only replacement
within its `case_key` (see [Reprocess](../../../docs/04-features/encounter/README.md#import)). Its confirmed links become proposals marked "previously
confirmed" that keep the earlier person and time; its rejected pairs are dropped and counted; validation items stay as
the history of their samples. With several visits on one side the case is ambiguous.

**Report.** The detail page of the import shows the counts of its last carry-over (allocation import) or of its last
reprocess with replaced visits (ED visit import) to people with `EncounterAttribute::REVIEW` on the hospital, with a
link to the match review ([extension point](../../../docs/02-architecture/extension-points.md#import-detail-sections)).
Numbers: only the share of linked visits and what derives from links changes, by keeping links that were lost before;
a "previously confirmed" proposal counts as unlinked until confirmed.

**Manual run**: `php bin/console app:encounter:match --hospital=<id> --from=YYYY-MM-DD [--to=YYYY-MM-DD] --apply` (without `--to` through yesterday; without `--apply` it only checks the options)
prints counts only (including the new links and proposals the plausibility bonus decided). Synthetic encounters
loaded by the fixtures are not matched until it runs.

**Configuration** (`ed_visit.matching`): `auto_accept_threshold` (0.90), `proposal_threshold`
(0.50), `pass1` and `pass2` with `minutes_before`, `minutes_after`, `max_age_difference` (20/45/2 and
30/90/5). A change applies from the next run; existing links stay.

**Read model**: `EncounterKeyChangeSummaryQuery` counts links and decisions per hospital;
`EncounterOverviewQuery` and `HospitalCourseQuery` read them for the pages of #1055; `MatchReviewQuery` reads
the review (below).
