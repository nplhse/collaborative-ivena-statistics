# Match review and validation

## Match review

Implemented in #1054. Pages under `/tools/encounter-review` (Tools card "ED match review"): beta role + encounter
grant `REVIEW` on the hospital, or `ROLE_ADMIN`. The entry page shows the data pool as a table, one row per
reviewable hospital with its linked and open allocations for the month of its latest visit, next to an overall
status donut and the related encounter tools, also for a single hospital (#1402,
[tools.md](../../../docs/04-features/tools.md#differences-between-the-tools)); administrators see every hospital with encounter data. Another hospital's page answers 403, an allocation
of another hospital under one's own hospital 404.

**Period**: `from`/`to` (whole days, at most 92); by default the calendar month of the hospital's latest
visit. Allocations count by expected IVENA arrival, visits by matching anchor (ED admission, else first
assessment contact), both on the stored local wall clock.

**Layout** follows the indication review ([indication-normalization.md](../../../docs/04-features/allocation/indication-normalization.md#review-worklist)):

- **Worklist** `/tools/encounter-review/{hospital}`: one DataTable with three tabs and their counts (below), the
  period and the tab's filter in a filter drawer, sortable by arrival, agreement and time difference
  ("to review" and "done"), a "Review" action per row and mobile cards. "Start review" opens the first
  allocation of the tab. Above the table the progress of the period (#1402): "x of y allocations decided", decided
  meaning linked automatically or by confirmation, or without link and open proposal after a person rejected a pair
  (`MatchReviewReaderInterface::progress()`; example in `MatchReviewControllerTest`: 1 of 3, after a rejection 2 of 3).
- **Allocation page**: the comparison on the left, the candidate visits stacked in a narrower column on the
  right, actions at the bottom (see below).
  "Leave open" skips to the next allocation; confirm, change, reject and swaps continue with the next one
  too (`MatchReviewNavigator`, same order as the list); at the end of the tab the list opens again.
  Tab, filter, period and sort order travel in the query string (`ReviewContext`).
- **Overview** `/tools/encounter-review/{hospital}/overview`: the counts with denominators below, each linked to its
  tab and filter.
- **Unlinked visits** `/tools/encounter-review/{hospital}/visits`: visits without link, optionally by arrival route
  (`route=ems|self|unknown`), reached from the overview's counts. Nothing is decided there; a visit with an
  open proposal links to the review of that allocation.

| Tab (`segment`) | Rows | Filter |
|---|---|---|
| To review (`open`) | one per allocation that needs a person: no link and an open proposal (with the best one and the number of proposals), or a swap proposal (with its automatic link); conflict, swap and "previously confirmed" (a link confirmed before the visit's times changed on a reprocess, [carry-over](matching.md#carry-over-on-reprocess)) shown as badges (`OpenReviewItems`) | `kind=conflicts` or `kind=swaps` |
| Without proposal (`no_proposal`) | one per allocation without link and without proposal | – |
| Done (`done`) | one per decided pair: automatic or confirmed link, rejected pair | `status=auto_accepted`, `confirmed` or `rejected` |

**Overview with denominators** (`MatchReviewQuery::summary()`):

| Count | Population and rule |
|---|---|
| Allocations in the period | denominator of the next four rows; each allocation counts once |
| Linked automatically | has an `auto_accepted` row |
| Linked by confirmation | has a `confirmed` row |
| Open proposal, not linked | no effective link, at least one `proposed` row; *of which in conflict*: one of them is an open conflict |
| Not linked, no proposal | neither |
| Rejected pairs | `rejected` rows of the period's allocations (pairs, not allocations) |
| Swap proposals | see below |
| Visits by arrival route | per route: total, linked (effective link), unlinked; a self-presenter without link is not an error |

A proposal is in **open conflict** while it carries `conflict` and another allocation's conflict proposal
for the same visit is still open; once one side is decided, the rest counts as an ordinary proposal.

**Allocation page** (`/tools/encounter-review/{hospital}/allocations/{allocation}`). A swap proposal, if any, is
shown above. The candidate column lists every candidate visit of the **review window**
(`MatchingSettings::reviewWindow()`: widest bounds of all passes, every arrival route, −30 … +90 min, age
±5 by default) as a choice, with the visit's anchor time, time difference, agreement among all candidates of
that window, the stored score of the pass that found the pair, and its status or link to another allocation.
The comparison column sets the chosen candidate against the allocation: expected IVENA arrival and ED admission (or the
marked substitute, first assessment contact) side by side with the agreement between them, then per feature
both compared values and the contribution (for, against, neutral or missing) and the total points (on phones each
feature takes its own line above its two values and points, class `comparison-table`, #2426), and other
allocations proposed for the same visit. The total is coloured by what it would mean for a sole candidate
(`MatchPlanner::agreementAlone()`): "fits well" (green) reaches the auto-accept threshold (8 points and more
by default), "fits partly" (yellow) the proposal threshold (4–7), "hardly fits" (red) neither. It rates the
features only; the agreement beside it also accounts for competing candidates. A section "Extended information (MTS, IVENA)" adds, for
unclear cases, IVENA urgency and normalized indication beside MTS category, diagram and indicator of the visit
(`MatchReviewQuery::extendedInfo()`). They are no matching features (ADR 030) and the page says so: later
analyses compare exactly these between IVENA and the ED. The only exception is the plausibility row of the
comparison (since `1.2.0`, "PZC × MTS diagram"): the PZC and the visit's diagram with the bonus of the active
snapshot, the way pass 2 scores the pair. It is collapsed for a clear candidate and opens by
itself when the candidate's agreement among all candidates stays below the auto-accept threshold. Decisions
made with this section open are deliberately not marked. The card header names the current link and its origin (automatic:
score and pass). The linked visit is chosen first, else the open proposal with the highest stored score, else
the candidate with the most points. The Stimulus controller `encounter-match-review` switches the comparison
and enables only the decisions that apply to the chosen visit; the server checks again. The score is labelled
"agreement" ("Übereinstimmung") and explained as a ranking, not a probability (ADR 030).

**Case file link** (#1177): the page header has a button "View allocation" ("Zuweisung ansehen"; in the "More"
menu below `xl`, #2359); it opens the allocation case file in Explore (`app_explore_allocation_show`), with the
[hospital course card](statistics-and-pages.md#case-card-hospital-course) and the full IVENA data, in a new tab, so the review
keeps its choice and position. It is shown only with `ROLE_PARTICIPANT` and access to the hospital, which the case file requires
(`AllocationVoter`, ADR 044) and the review does not; the case file applies its own rules to the card. The link
from the visit list to the allocation follows the same rule (#1566). The
validation item page has the same button before "Open in review"; for a visit without link each offered
allocation links to its case file in its comparison instead.

**Decisions** (form `MatchReviewDecisionType` on the allocation page; `MatchDecider`, one transaction under
the matcher's per-hospital lock):

| Action | Effect |
|---|---|
| Confirm | the pair becomes `confirmed` (created from its review-window scoring if the matcher had not stored it; `pass` empty) |
| Change | confirming another candidate while the allocation is linked: the old pair becomes `rejected`, the new one `confirmed` |
| Reject | a stored pair (proposal, automatic or confirmed link) becomes `rejected`; it is never proposed again; a candidate without stored pair cannot be rejected |
| Leave open | writes nothing; continues with the next allocation of the segment |

A visit linked to another allocation cannot be confirmed (one-to-one); the page says so and points to
swaps. After a link is made, open proposals touching either side are removed, as at the end of a run,
which resolves a conflict. Every decision sets `decided_by`/`decided_at` and is audited with intent
`encounter.match.decided` (`decision` confirm/change/reject, previous status, replaced visit); manual
decisions are sticky for later runs. A rejected link frees both sides; the review does not start a run,
the next triggered run fills the gap.

**Swap proposals** (`SwapPlanner`, pure; `MatchSwapFinder` loads the period with a margin). Only
automatic links are considered; confirmed links stay as a person decided them. For an automatic link A–W
and an unlinked visit V in A's review window (A–V not rejected):

1. *Chain*: an unlinked allocation B has W in its review window (B–W not rejected): link A–V and B–W, one
   link more. Among several B the one with most points.
2. *Replacement*: otherwise, if A–V has more points than A–W: link A–V, W becomes unlinked.

Every new pair must reach the proposal threshold as the only candidate (2^points / (2^points + 2^4) ≥
0.50, i.e. at least 4 points). Per allocation the best proposal is kept (chain first, then points gain);
overlapping proposals are dropped. Applying a swap is a person's decision: A–W becomes `rejected`, the new
pairs `confirmed`; audited with intent `encounter.match.swapped`. A swap that no longer matches the
current links is refused.

Example (tested in `MatchReviewControllerTest`): A at 10:00 is linked automatically to W at 10:10
(9 points). B at 10:05, age 72, would score 7 with W; the self-presenter V at 10:05 scores 6 with A. The
chain A–V + B–W gives one link more and 6 + 7 − 9 = 4 points more.

## Match validation

Implemented in #1057 (ADR 030, "Quality check"). Pages under `/tools/encounter-review/{hospital}/validation`,
linked from the review overview and from the entry page `/tools/encounter-review?mode=validation`, which
lists the samples and the judged and open cases of each reviewable hospital (#1402); access as the review
(beta role + encounter grant `REVIEW`, or `ROLE_ADMIN`). The hospital page has two columns (#1402): left the
samples (DataTable) and the two reports below; right the overall status (donut of judged and open cases of all
samples, the same counts as the hospital's row in the data pool) and the related tools. Drawing a sample is the
page's primary action and has its own page (`/tools/encounter-review/{hospital}/validation/new`, route
`app_tools_encounter_validation_new`; a `from`/`to` query carries over as the default period); after drawing, the
new sample opens. The sample page shows its progress above the cases ("x of y cases judged", any verdict including
unclear; skipped cases stay open) and lists its cases in a DataTable (position, stratum with band and score, case,
verdict). On the right a donut counts every case of the sample once by outcome (correct, wrong with another visit,
wrong without partner, missed, without counterpart, unclear, open; `ValidationReport::breakdown()`), and in the
summary below each stratum and band has a stacked bar of the same outcomes in the same colours, above its share and
interval.

**Sample** (`MatchValidator::draw()`, populations from `ValidationSampleQuery`): for a period (whole days,
at most 92, period rules as in the review) up to *n* cases per cell (default 20,
`ed_visit.validation.sample_size`):

| Stratum | Population | Cells |
|---|---|---|
| Automatic link | `auto_accepted` pairs of the period's allocations | per score band |
| Proposal | `proposed` pairs of the period's allocations | per score band |
| Allocation without link | no effective link and no open proposal | one |
| Visit without link | EMS or unknown arrival route, no effective link and no open proposal; self-presenters are left out, their missing link is expected | one |

Score bands come from `ed_visit.validation.score_bands` (lower bounds, default 0.50, 0.70, 0.90,
0.99; the last band includes 1.0, labels like `0.90–0.99`). Within a cell the cases are ordered by
`md5(seed, stratum, id)` and the first *n* are drawn, so the same seed on the same data draws the same
sample. The sample stores period, *n*, seed, score bands, the current matcher version and the population
of every cell; each item keeps the pair as sampled (status, score, band, points, pass, matcher version, and since
#1156 the plausibility snapshot of its pass-2 bonus and whether the bonus was decisive; for items drawn before, the
flag is empty: "not recorded").
Drawing changes no link: automatic links stay effective while they are validated, and their origin stays
visible on the item. Tables `encounter_validation_sample` and `encounter_validation_item`; samples go with
their hospital, items with their sample, allocation or visit (`ON DELETE CASCADE`).

**Verdicts** (item page: one item, one question, one decision; laid out like the review's allocation page,
#1402): the case and the comparison on the left, the candidates on the right as a choice (agreement and points,
time and difference, gender/age/route marks, badges for a swap, a refusal or a link elsewhere), the verdicts in the
decision bar below with their notes. Choosing a candidate shows its comparison on the left and turns the bar's link
button to it; it sends `verdict=link` with the candidate as `partner`, and any other verdict ignores a chosen
candidate.

| Stratum | Candidates | Decisions (bar, left to right) |
|---|---|---|
| Automatic link, proposal | the sampled visit first ("sampled pair", selected), then the other candidate visits of the review window by points | unclear · wrong, no matching visit · correct; with an alternative chosen "link instead" (wrong, another visit fits) instead of "correct" |
| Allocation without link | every candidate visit of the review window | unclear · no partner · "link this visit" (partner missed) |
| Visit without link | every allocation whose review window contains the visit, compared as in that allocation's review | unclear · no partner · "link this allocation" (partner missed) |

A verdict and its link decisions are written in one transaction under one audit intent
(`encounter.validation.verdict_recorded`; the review decider joins it and lists its decisions as
`decisions` in the intent metadata), through the review's decider (same lock, sticky for later runs):

- "Correct" confirms an automatic link or open proposal (it becomes `confirmed`), unless a person decided
  the pair already, a rerun dropped it, or a link elsewhere stands in the way; then the verdict alone.
- "Wrong" rejects the pair unless it is already rejected or no longer stored; a rejected automatic link
  stops being effective.
- "Link instead" / "link this visit" / "link this allocation" (`ValidationLinkPlanner`) confirms the chosen
  pair; for a pair the sampled pair is rejected first, so for an automatic link this acts like a review
  "change". A link is never moved silently: if the chosen visit is linked to another allocation, or the
  allocation is linked to another visit, only the review's swap proposal that makes the pair applies
  ("link with swap"); otherwise the candidate cannot be linked here and points to that allocation's review,
  and a request is refused with nothing written.
- A pair item judged "wrong, another visit fits" keeps that visit (`replacement_encounter_id`, set null if
  the visit is deleted); the item's sampled state stays as drawn.
- Changing a verdict later undoes no link (links are manual decisions now; change them in the review); the
  replacement follows the latest verdict.

Every item page also offers "skip" on the left of the decision bar, like "Leave open" in the review (#1402): a
link to the next item without verdict after this one (wrapping
around; the sample page when no other item is open) that records nothing and leaves the item open.
"Unclear" is a verdict (the reviewer looked and cannot decide; it counts as judged and is left out of the
share); "skip" is not.

Every verdict sets `decided_by`/`decided_at`; drawing is audited with `encounter.validation.sample_drawn`.

**Report** (`ValidationReport`, pure): per stratum and band the population when drawn, sampled, open,
correct or missed, wrong or no partner (pairs: split into "another visit fits" and "no partner"; the
split shows whether errors are mix-ups between candidates, a matter of the time and age weights, or false
links, a matter of the thresholds), unclear, and the observed share correct (pairs) or missed
(unlinked cases) among the decisive verdicts with its Wilson 95 % interval. Per pair stratum an estimate
weighted by the band populations, Σ N_b × share_b / Σ N_b, given only when every band with cases has a
decisive verdict. The overview adds up the verdicts of all samples per matcher version, without population
and weighting, because samples can overlap. Its table groups the columns (#1402): stratum (with the score band),
judged ("x of y judged" with a bar), the verdicts in one line (pairs: correct, wrong with another visit, wrong
with no partner; unlinked cases: missed, no partner; unclear when there is one) and the share with its interval.

**By plausibility snapshot** (#1156, `PlausibilityValidationReport`, pure; ADR 033): the overview also groups the
verdicts on sampled pairs (automatic links, proposals) by the matcher version of the pair as sampled, its plausibility
snapshot and whether the bonus was decisive. Groups: "not recorded" (drawn before #1156; nothing is guessed), "no
snapshot" (pass 1, versions before `1.2.0`, runs without an active snapshot), a snapshot whose bonus did not decide
the pair, and a snapshot whose bonus decided it (highlighted).
Each group shows, in the same grouped columns as the overview (matcher version and snapshot with the bonus group
below them, stratum, judged, verdicts), the share correct with its
Wilson interval, without score bands, population or weighting (samples can overlap). A share correct of the
bonus-decided pairs clearly below that of the other pairs of the same snapshot means the bonus causes wrong links;
the drawn sample is stratified by score band, not by bonus, so with few decisive pairs the interval stays wide. The
item page does not show the flag, so the verdict is not influenced by it. Example (tested in
`PlausibilityValidationReportTest`): decisive automatic links with 1 correct, 1 wrong (another visit fits), 1 unclear
and 1 open give 1 / 2 = 50 %; non-decisive ones of the same snapshot with 3 correct and 1 wrong 3 / 4 = 75 %.

Example (tested in `ValidationReportTest`): automatic links with 100 cases in band 0.99–1.00 (3 correct,
1 wrong: 0.75) and 20 in 0.90–0.99 (2 correct: 1.0) give (100 × 0.75 + 20 × 1.0) / 120 = 0.79.

**Calibration**: the shares are observations that calibrate the score; no calibration is stored yet, so the
score stays "agreement" and is never shown as a hit probability (ADR 030). Real numbers come from the pilot
hospital's data, not from synthetic data.

**Tuning** (`php bin/console app:encounter:evaluate-matcher --hospital=<id> --from=YYYY-MM-DD [--to=…]`):
replays the planner on the stored allocations and visits of the period as a clean run (no existing links or
decisions) and writes nothing. `--weights=<version>` picks the matcher version the replay starts from
(default: the production matcher; `1.0.0` reproduces v1). Options change the thresholds (`--auto-accept`,
`--proposal`), the "no match" weight (`--no-match-points`) and single points (`--points=time.near=1`,
repeatable; keys as in `MatchWeights`). `--snapshot=<id>` replays the plausibility bonus of pass 2 with any snapshot,
also a draft or a retired one; `--snapshot=none` without bonus; the default is the active snapshot (matchers before
`1.2.0` have no bonus whatever the snapshot). A table compares the allocations linked automatically, with a proposal
and with neither, with and without the bonus, counts the automatic links and proposals the bonus decided, and counts
the allocations whose outcome is worse with the bonus (automatic → proposal, automatic → none, proposal → none). The
command prints counts only, never a pair. It reports pairs, correct, wrong and unknown per status and band against the validation
verdicts of the hospital, or with `--truth=<truth.json>` (from `app:generate:encounter-files`) against the
synthetic truth, then also the recall: true pairs linked automatically, and linked or proposed. Introducing
a new matcher version stays a code change: a new `MatchWeights` set, `MatchPlanner::VERSION` and the docs.
