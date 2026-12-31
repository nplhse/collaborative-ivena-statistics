# MTS glossary

Implemented in #1056. Help → Glossary → Manchester Triage System (`/help/glossary/mts`, one page
per diagram under `/help/glossary/mts/diagram/{code}`), contributed through the glossary
extension point ([explore-glossary.md](../../../docs/04-features/allocation/explore-glossary.md)); Allocation does not depend
on Encounter. The sections link to the triage and retriage variables of the data catalog that store their
codes and back (#1507). Every registered user reads the definitions (#1541); counts follow encounter access, and
the links to the data catalog need the participant role.

- **Catalog in the database.** Implemented in #1082 as decided in
  [ADR 032](../../../docs/02-architecture/decisions/032-mts-catalog-as-maintained-data.md). Tables of the Encounter
  context: `encounter_mts_diagram` and `encounter_mts_indicator` (stable code, German name, optional English
  name, source `orbis_export` / `mts_edition` / `manual` / `first_seen`, status `curated` / `provisional` /
  `merged`, first seen), `encounter_mts_alias` (kind, alias code, label, target code) and
  `encounter_mts_diagram_indicator` (assignments as definitions). The migration seeds the content of
  `mts-de.json` (40 diagrams, 70 indicators, `curated`, `orbis_export`) and the English diagram names that were
  translations before; the values are carried in the migration, and again in `Version20261206161347` of the plugin
  for a database without these tables. `encounter` keeps storing plain codes without a foreign key, and the import keeps storing the source code unchanged, so every stored code stays valid.
  Development fixtures do not purge these tables.
- **Resolution.** `MtsCatalog` reads the tables (`MtsCatalogQuery`) and resolves a code in one step: an active
  entry (`curated` or `provisional`) to itself, a merged entry or other alias code to its active target; a code
  that resolves to nothing is shown as a code. `diagrams()` and `indicators()` list active entries only. The
  glossary sums the counts of a code and its aliases (`codesResolvingTo()`), and a diagram page called with an
  alias code shows its target. `MtsCatalog::code()` derives codes exactly as the tool's `catalogCode()`.
- **Maintenance.** Administrators (`ROLE_ADMIN`) curate the catalog in the back office, Admin → Data → MTS
  catalog (EasyAdmin pages of the Encounter context under `/admin/encounter/mts-*`), through
  `MtsCatalogCuration`; every change is audited (`encounter.mts_catalog.*` intents):
  - Diagrams and indicators: German and English name, source, status `curated` / `provisional`. The code is
    derived from the German name on creation and never changes; entries are not deleted.
  - Creating an entry or alias whose code already exists is refused on the form: as a duplicate when the
    label is the same (ignoring case), as a **code collision** naming the existing label when it differs.
    Codes are unique per kind across entries and aliases.
  - Aliases: kind and label are set on creation (the alias code is derived from the label), the target is an
    active entry of the same kind and can be changed. The alias of a merge cannot be edited or deleted.
  - Merge (detail page of a provisional entry): it becomes `merged` and an alias from its code to the chosen
    active entry is created, in one transaction. Refused while aliases point to the entry, it has
    assignments or curated rules of the [plausibility table](plausibility.md) name it. Undo removes the alias and makes the entry `provisional` again. Encounter rows are never
    touched.
  - Diagram–indicator assignments between active entries, created and removed.
- **Provisional entries (#1157).** The import creates an entry for every MTS code of a stored visit (initial
  triage and retriage, diagram and indicator) that resolves to nothing: no entry of the kind with that code, in
  any status, and no alias code. Status `provisional`, source `first_seen`, the code as German name (the
  exchange file carries codes, not labels), `first_seen_at` the time of the import; which hospital sent it is
  not stored. Known visits, rejected rows and rejected files create nothing; a failed import rolls the entries
  back with its commit. `MtsCatalogFirstSeenWriter` inserts with `ON CONFLICT (code) DO NOTHING` in code order,
  so parallel imports of the same code create one entry and never fail, and writes one audit entry per created
  row (`create`, intent `encounter.mts_catalog.first_seen_created` with kind, code and import id). They appear in the
  back office lists (Admin → Data → MTS catalog) with status `provisional` and their first-seen time, to name,
  merge or curate.
- **Backfill.** `php bin/console app:encounter:mts-catalog:backfill-first-seen --apply` creates the same entries for
  codes already stored in `encounter` (first seen = creation time of the oldest encounter with the code);
  safe to run again. Run it once when releasing #1157.
- **Catalog for the tool (#1157).** `GET /data-prep/mts-catalog.json` (public, read only) serves the curated
  entries and the aliases to them (provisional entries stay off the public endpoint until a person curates them); the tool keeps `plugins/ed-visit/src/Application/Catalog/mts-de.json` as offline
  fallback and writes the code of the source label, also for an alias
  ([data-preparation.md](data-preparation.md#mts-catalog)).
- **Transfer to another instance (#1198).** `app:encounter:curation:export` / `app:encounter:curation:import`
  carry the curated entries, aliases (a former merge as its alias) and assignments, together with the problem
  areas, in one [curation package](curation-package.md). The import only adds; differences such as another name
  under the same code or a provisional entry on the target are conflicts, resolved here in the back office.
- **Categories:** `MtsCategory` with the target time from the first assessment contact to the first
  physician contact (`physicianContactTargetMinutes()`: red 0, orange 10, yellow 30, green 90, blue
  120 minutes), colour and name in EN and DE.
- **Names only.** No discriminator texts and no flowcharts (copyright). The German name is the source.
  English: an entry shows its English name from the catalog when one is set, with the German name below.
  The seed has the well-known English chart names of 39 of 40 diagrams (`Generelle Indikatoren` keeps its
  German name) and no English indicator names, as there is no generally known English name for most of them
  and a translation of our own would invent terms. Administrators can add English names in the back office.
- **Visibility.** Definitions are shown to every participant (`^/explore` rule). Counts are shown only
  to users with `VIEW_CASES` or `VIEW_AGGREGATES` on a hospital (`EncounterVoter`), summed over exactly
  those hospitals (`EncounterCountScopeResolver`); administrators with the beta role count all
  hospitals, as ADR 028 gives them every action. Other hospitals are never counted.
- **What is counted.** Encounters by the initial triage (`mts_category`, `mts_diagram`,
  `mts_indicator`), all key generations, no period filter; retriage values are not counted. Population:
  every stored encounter of the hospitals in scope; encounters without a value are not counted for that
  code. A diagram page counts all encounters with the diagram (total) and per indicator; encounters of
  the diagram without an indicator are one extra row.
- **Small counts.** Every count is shown exactly; 0 is shown as a dash. The counts come only from hospitals the
  viewer has encounter access to, so no small-cell rule applies (#2876).
- **Diagram page.** Lists the indicators assigned to the diagram in the catalog (diagram–indicator
  assignments between active entries, definitions, #1157) to every participant, without counts. Users with
  encounter access also see the indicators seen with the diagram in the encounters they may see, all rows
  with counts; seen indicators that are not assigned are marked "not assigned in the catalog" when the diagram
  has assignments, and seen codes that resolve to nothing are marked "not in the catalog". Filter on name and
  code (`?q=`). Without assignments and without encounter access the page explains that the observed list
  needs encounter access: listing all catalog indicators would suggest pairs that the MTS does not have, and
  pairs from other hospitals' data are not shared. Counts are unchanged.
