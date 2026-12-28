# Tools

**Audience:** Developers and domain experts who add a tool or change one.

**Purpose:** Inventory of the Tools section (`/tools`): what each tool is for, who sees it, where it starts, and
the naming rules for tools. The registry and the `Tool` definition are described in
[extension-points.md](../02-architecture/extension-points.md#tools) and
[ADR 031](../02-architecture/decisions/031-tools-section-and-tool-registry.md).

## Inventory

State after #1201. Names are the same on the Tools card, the page title and the breadcrumb.

| Tool (EN / DE) | Category | Topics | Provider (context) | Visible for | Entry |
|---|---|---|---|---|---|
| Indication review / Indikations-Review | Matching and review | Indications, Allocations | `IndicationReviewToolProvider` (Allocation) | `IndicationRawReviewVoter::VIEW` (participants) | `/tools/indication-review` |
| Vehicle review / Fahrzeug-Review | Matching and review | Allocations | `VehicleReviewToolProvider` (Allocation) | `VehicleReviewAttribute::VIEW` (administrators and hospital owners) | `/tools/vehicle-review` |
| Referring hospital review / Abgebende Klinik prüfen | Matching and review | Allocations | `ReferringReviewToolProvider` (Allocation) | `ReferringReviewAttribute::VIEW` (administrators and hospital owners) | `/tools/referring-review` |
| ED match review / Abgleichsprüfung Notaufnahme | Matching and review | Allocations, Encounter data | `EncounterToolProvider` (ED visit plugin) | `ROLE_ENCOUNTER_BETA`; pages also need encounter grant `REVIEW` or `ROLE_ADMIN` | `/tools/encounter-review` (data pool per hospital) |
| ED match validation / Abgleichsvalidierung Notaufnahme | Matching and review | Allocations, Encounter data | `EncounterToolProvider` (ED visit plugin) | as the match review | `/tools/encounter-review?mode=validation` (data pool per hospital) |
| PZC × MTS plausibility table / Plausibilitätstabelle PZC × MTS | Matching and review | Indications, Encounter data | `EncounterToolProvider` (ED visit plugin) | `ROLE_ENCOUNTER_BETA` and `ROLE_ENCOUNTER_CATALOG_REVIEWER` | `/tools/encounter-plausibility` |
| Assignment conflicts / Zuordnungskonflikte | Matching and review | Encounter data | `AssignmentConflictToolProvider` (Encounter) | `ROLE_ENCOUNTER_BETA`; pages also need encounter grant `REVIEW` or `ROLE_ADMIN` | `/tools/encounter-assignments` (data pool per hospital) |
| Export allocations / Zuweisungen exportieren | Export data | Allocations | `AllocationExportToolProvider` (Allocation) | `ExportVoter::EXPORT` (owner or grant with the export permission, administrators) | `/tools/allocation-export` (old `/hospitals/export/allocations` answers 404 since v0.4-beta) |
| Encounter data preparation / Aufbereitung der Behandlungsdaten | Data preparation | Encounter data, Imports | `DataPrepToolProvider` (Encounter) | `ROLE_ENCOUNTER_BETA`, only while a schema contributes to the tool | `/tools/data-prep` (guide and download) |

All encounter tools carry the beta badge. Details of each workflow:
[indication-normalization.md](allocation/indication-normalization.md),
[encounter README](encounter/README.md#tools-section) (match review, validation, plausibility table,
assignment conflicts) and [data-preparation-tool.md](encounter/data-preparation-tool.md).

## Topics

Each tool names the topics it is about (`ToolTopic`: Allocations / Zuweisungen, Encounter data /
Behandlungsdaten, Indications / Indikationen, Imports / Importe; [ADR 031](../02-architecture/decisions/031-tools-section-and-tool-registry.md#amendment-november-2026-1201-topics)).
The card shows them as badges that link to `/tools?topic=<topic>`; the dropdown "Topic" in the page header
lists the topics of the user's tools in the order of the enum and appears once there are at least two.
An unknown topic, or one none of the user's tools has, shows all tools. Name the main subject first, and
only topics a user would search the tool by.

## Naming rules

- A tool name says what users do with it, as a noun phrase, without a source system (no ORBIS, no product
  names). Add the subject ("Notaufnahme", "ED", "Behandlungsdaten", "Indikation") where two tools would
  otherwise read the same.
- The card title, the page title of the entry page and the breadcrumb item use the same text. Keep the
  card key (`tools.<key>.title`) and the page title key in step, or let both point to one key.
- The card description is one sentence that starts with the action and names the result. Domain terms follow the
  glossaries ([glossary.md](../06-reference/glossary.md),
  [glossary-i18n-de.md](../06-reference/glossary-i18n-de.md)), for example "Indikation (PZC)".
- Pages inside a tool keep the tool as the first breadcrumb item after "Tools", followed by the hospital
  where the tool works per hospital.

## Differences between the tools

Recorded in #1201 as input for #1402 (shared review components, v0.4-beta); #1402 updates a bullet once
that part is the same in every tool.

- **Entry page (#1402):** the match review, the validation and the assignment conflicts open on their data
  pool, in two columns. There is no redirect when the user may review only one hospital. The indication
  review and the plausibility table work across hospitals.
  - Left (two thirds): a DataTable with one row per hospital the user may review, a few grouped columns,
    search by name and sorting. The hospital name opens that hospital's page.
  - Right (one third): an "Overall status" card with a small donut over the rows of the table
    (`@Shared/tools/_status_card.html.twig`, Stimulus controller `tool-status-chart`), and "Related tools", the
    other encounter tools of the user with their descriptions (`ToolRegistry::relatedTools()`,
    `@Shared/tools/_related_tools.html.twig`).

  | Tool | Columns | Donut |
  |---|---|---|
  | Match review | hospital (with the month of its latest ED visit, the same default as its worklist), linked ("x of y" allocations, automatic and confirmed), open (with and without proposal, conflicts as a badge), no allocation (ED visits without a linked allocation) | linked automatically, by confirmation, open proposal, without proposal |
  | Validation | hospital (with the date of its newest sample), samples, judged ("x of y" cases), open cases | judged, open |
  | Assignment conflicts | hospital (with its newest open conflict), open conflicts, left unassigned for now | open, left unassigned for now |

  The match review counts come from the same summary as the review overview; allocations stay the unit of
  the table and of the worklist behind it.
- **Lists (#1402):** the indication worklist, the match review, the assignment conflicts of a hospital (tabs "Open"
  and "Left unassigned for now", each the newest 200 records), the validation samples and the cases of a sample use the DataTable; the
  plausibility table is a PZC × MTS matrix and keeps its own tables.
- **Page header:** every entry page uses `<twig:PageHeader>`, except the single raw indication page, which
  builds its header by hand.
- **Decisions:** each tool has its own set of actions and labels (indication review: match and approve,
  reject, not matchable, ignore, reopen; vehicle review: confirm, reject; match review: confirm, reject, change, leave open, plus swap proposals; assignment conflicts: assign,
  defer; validation: a verdict per sample item).
  Since #1402 the decision pages (indication review, vehicle review, match review, validation, and the detail page of an
  assignment conflict) share one layout: the case
  on the left (two thirds), the candidates or alternatives on the right (one third, below the case on phones; choosing
  one shows its comparison or fills the target), and the decisions only in the shared
  [`ReviewActionBar`](../03-development/twig-components.md#reviewactionbar-and-reviewskiplink) below: approving on
  the right in green, rejecting left of it in red, deciding nothing leftmost in grey, with notes on what they do
  underneath, and "Leave open" (match review) or "Skip" (indication review, vehicle review, validation) on the left of the bar
  instead of a "Cancel". The page header carries only context links and "Reopen", in its "More" menu below `xl`.
- **Details pages (#3241):** the title of a row in the indication, vehicle and referring worklists opens a
  read-only details page in the layout of the Explore details pages
  (`@Allocation/review_details/_detail.html.twig`), the row action "Review" opens the decision page.
- **Sample allocations (#3260):** the details and review pages of the indication, vehicle and referring worklists show up
  to five sample allocations in one shared table (`@Allocation/sample_allocations/_table.html.twig`, rows from
  `SampleAllocationRows`): time and hospital, indication, department, gender and age, urgency. The time opens the
  allocation in Explore. The table never shows free text.
- **Status badges (#1402):** every status in the tools is a `<twig:Badge>` with one colour per status. The review
  status of a raw indication (`@Allocation/indications/_review_status_badge.html.twig`) is yellow for "needs review",
  green for "matched" and grey otherwise, on the review page, in the worklist and in the Explore list; the
  plausibility snapshot status is yellow (draft), green (active) or grey (retired). A vehicle spelling
  (`@Allocation/vehicles/_review_status_badge.html.twig`) is yellow while open, green when confirmed, grey when rejected. PZC codes and diagram rules in
  the plausibility table are labels, not statuses, and keep their plain badges.
- **Score (#1402):** the ED match review and the validation show the agreement of a pair and its points the same
  way (`@EdVisit/review/_score.html.twig`): agreement with two decimals, then the points with their sign
  ("0.89 · +7 points"); the comparison shows it as its large headline, with the points on their own line. The list of the match review adds the
  matcher pass below it.
- **Feedback (#1402):** the pages use `<twig:Alert>` for notices, also for the swap proposal on the allocation page of
  the match review (info, without icon), and `<twig:EmptyState>` for empty lists (no snapshot and no problem area in
  the plausibility table); the DataTable lists, such as the assignment conflicts, use the DataTable's own empty state.
- **Progress (#1402):** the worklists of the match review, the indication review and the vehicle review show above their table how much
  is done (`@Shared/tools/_progress.html.twig`: "x of y …" with a bar and the share). Match review: allocations of
  the period decided, that is linked automatically or by confirmation, or without link and open proposal after a
  person rejected a pair (`MatchReviewReaderInterface::progress()`). Indication review: raw indications reviewed,
  that is matched, not matchable or ignored; unreviewed ones and proposals waiting for approval are open
  (`IndicationRawOccurrenceQuery::reviewProgress()`). Vehicle review: spellings confirmed or rejected, counted
  for the viewer's scope (`VehicleReviewQuery::countsByStatus()`). Validation: cases of the sample judged, any verdict including
  unclear, above the sample's cases. Assignment conflicts: conflicts of the hospital decided, that is records with a
  decision in `encounter_assignment_decision` (assigned or left unassigned for now) that are not open again; the total
  adds the open conflicts, and conflicts the import resolved by itself do not count
  (`AssignmentConflictReaderInterface::progressOf()`). All four use the same card; what counts as done is not
  written on it but shows on mouseover (and keyboard focus) of an info icon next to the label.
