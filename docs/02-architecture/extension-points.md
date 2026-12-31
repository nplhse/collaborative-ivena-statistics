# Extension points

The application uses Symfony tagged service registries for extensibility. Implement the interface, add the tag in `config/services.yaml` (or via `#[AutoconfigureTag]`), and the registry picks up the implementation automatically.

Each section names its scope. **Plugin API:** a hook of `PluginApiSurface::HOOKS` that a plugin may implement, under the
compatibility rules of [plugin-api.md](plugin-api.md). **Internal:** only the application adds to it; it is not part of the
plugin API. **Fixture API:** experimental, for synthetic data. [Write a plugin](../03-development/write-a-plugin.md) shows
how a plugin uses the hooks.

## Import row processors

**Scope:** internal

**Tag:** `import.allocation_row_processor`

**Interface:** `AllocationRowProcessorInterface`

**Registry:** `AllocationRowProcessorRegistry`

**Implementations:** `AllocationRowProcessor`, `MciCaseRowProcessor`

To add a new CSV row type inside an allocation file, extend `AllocationRowType` and implement `AllocationRowProcessorInterface`.

Closure lists are a separate `ImportType`, not another row type in the allocation detector. They use `ClosureRowMapper`, the reason/care-level/facility catalogs, `ClosureImportFactory`, and `ClosureImporter`. A renamed header is a mapper change. A new shared label is a catalog entry.

## Import resolvers

**Scope:** internal

**Tag:** `allocation.import_resolver`

**Interface:** `AllocationEntityResolverInterface`

**Consumer:** `AllocationImportFactory`

**Implementations:** indication, speciality, dispatch area, infection, occasion, secondary transport, assignment resolvers under `src/Import/Infrastructure/Resolver/`.

## Statistics top lists

**Scope:** internal

**Tag:** `app.statistics.top_list_definition`

**Interface:** `TopListDefinitionInterface`

**Registry:** `TopListDefinitionRegistry`

**Implementations:** TopDiagnoses, TopAssignments, TopDepartments, TopInfections, TopOccasions, TopSecondaryDiagnoses, TopSecondaryTransports, TopSpecialities.

Definitions expose `icon()` for the hub catalog (same Tabler names as Explore), `catalogDimension()` for Explore catalogue cross-references, `fetchRanking()` for reusable ranked datasets (single table, ranking depth, page size, and comparison). `build()` remains the table widget used by the Top Lists page.

`TopListCatalogCrossReference` maps catalogue dimensions to top-list keys and row destinations (Explore show pages for diagnoses, secondary diagnoses, departments, specialities, assignments, occasions, infections, and secondary transports, plus Insight dashboards for the same entity dimensions). Secondary diagnoses share the indication catalogue; the catalogue action opens `top_diagnoses`. There is no top list for indication groups, hospitals, states, dispatch areas, glossary terms, users, or cases.

## Statistics pages

**Scope:** plugin API (page API below)

**Not a registry:** a page of another context or a plugin that looks and behaves like a statistics page (#1300).

**Implementations:** `EncounterAnalyticsController` of the ED visit plugin (`plugins/ed-visit/`); in the `test`
environment `InpatientStayStatisticsController` of the test bundle

**Page API** (the classes such a page may use; `PluginBoundaryTest::ALLOWED`, Deptrac layers
`Statistics_PageApiApplication` and `Statistics_PageApiUi`):

- the filter from the URL: `StatisticsFilter` through `#[ValueResolver(StatisticsFilterValueResolver::class)]`,
  `StatisticsFilterScope`, `StatisticsQueryKeys` for the query parameters;
- the period: `StatisticsPeriodResolver::resolve()` (half-open bounds), `TimeSeriesGrainResolver` and
  `TimeSeriesAxisFiller` for the same time axis as every statistics time series;
- the scope and period picker: `AnalysisContextViewModelFactory::create()` (passed as `statsAnalysisContext`;
  `AnalysisContextScopeMode::AssignedHospital` with the page's own hospitals for one-hospital pages) and
  `OverviewPeriodViewModelFactory` for the heading;
- in the template: `PageHeader` with `@Statistics/_header_primary_actions.html.twig` in `actions`,
  `@Statistics/_header_secondary_actions.html.twig` in `secondaryActions`,
  `@Statistics/_header_utility_actions.html.twig` in `utilityActions` and
  `@Statistics/_header_scope_actions.html.twig` in `trailingActions` (or `@Statistics/_header_controls.html.twig` on pages
  that have not moved to `PageHeader`), and the statistics sidebar
  (`<twig:Navigation:Sidebar menu="statistics" />`).

The sidebar entry comes from the page's own [navigation provider](#navigation-tree): encounter schema pages go
into the group `Menu::STATISTICS_GROUP_CLINICAL`, which Statistics defines and drops while it has no visible entry.
Texts are in the page's own translation domain.

## Encounter data preparation contributions

**Scope:** plugin API

**Tag:** `encounter.data_prep_contribution`

**Interface:** `DataPrepContributionInterface` (`src/Encounter/Contract/DataPrep/`), value objects `DataPrepCatalog`,
`DataPrepLocalMap`, `DataPrepReview`

**Registry:** `DataPrepContributions` (`src/Encounter/UI/DataPrep/`), used by the tool renderer, the guide (which links the
local map page of the contribution, `DataPrepLocalMap::$helpRoute`, and the review page of every contribution that
has one, `review()`, #2464), the local map downloads, `DataPrepToolProvider` and `HideDataPrepWithoutContributionsListener`

**Implementations:** `EdVisitDataPrepContribution` of the ED visit plugin; in the `test` environment
`InpatientStayDataPrepContribution` and `TestVisitDataPrepContribution` of the test bundle

Lets an encounter schema join the offline data preparation tool (#1301): schema file (fields only; the key rules come
from `EncounterDimensionInterface::keyRules()`), source profiles, an optional script module with its texts (`messages()`, #2743), catalogs and an optional
local map, and an optional review page for the imported records. Contributions are ordered by schema name; without
one the tool is hidden. Details:
[data-preparation-tool.md](../04-features/encounter/data-preparation-tool.md#schema-contributions).

## DBAL-managed tables

**Scope:** internal

**Tag:** `app.dbal_managed_tables`

**Interface:** `DbalManagedTablesInterface` (`src/Shared/Application/Database/`)

**Consumer:** `DbalManagedTablesSchemaFilter` (`doctrine.dbal.schema_filter` of the default connection)

**Implementations:** `ClosureAnalysisDbalTables` (Statistics), `MessengerMonitoringDbalTables` (Shared),
`GenerationRunDbalTables` (DataFixtures, dev/test/demo)

Lists tables a context creates in its migrations and uses with DBAL only. The schema filter hides them and their
sequences from `doctrine:migrations:diff` and `doctrine:schema:update`, so a generated migration does not drop them
(#1372). Never list a table an entity maps: its mapping changes would no longer reach generated migrations.
`SchemaDiffDropsNoTableTest` checks that every table the filter shows is mapped.

## Fixture purge participants

**Scope:** fixture API (experimental)

**Tag:** `app.fixtures.purge_participant` (tag the service yourself: `src/DataFixtures` is no autoconfigured resource)

**Interface:** `FixturePurgeParticipantInterface` (`src/DataFixtures/Purger/`)

**Consumer:** `MaterializedViewAwareOrmPurgerFactory` and `MaterializedViewAwareOrmPurger` (dev, test, demo)

**Implementations:** `EdVisitFixturePurge` of the ED visit plugin (MTS catalog and plausibility areas, seed draft)

Lets a plugin keep the tables it maintains in the app when fixtures are loaded (`keptTables()`) and rebuild data
derived from them after the purge (`afterPurge()`, in the executor's transaction, before the materialized views are
installed again). See [fixtures](../03-development/fixtures.md#purging-in-development).

## Sample data of plugins

**Scope:** fixture API (experimental)

**Event:** `SampleDataGenerated` (`src/DataFixtures/SampleData/Application/Event/`), a Symfony event; listen with
`#[AsEventListener]`

**Dispatched by:** `app:fixtures:load-plugins` (dev, test, demo), which `app:fixtures:load` runs as its last step

**Implementations:** in the test environment `AddSampleNotes` (`tests/Fixtures/Plugin/HospitalNotes/`) and
`AddSampleStays` (`tests/Fixtures/Plugin/InpatientStay/`)

Lets a plugin add its own sample data to the sample data of the application (ADR 061). The event names the hospitals,
the first and the last day, the configured profile and seed, and an output for messages. The command dispatches it once
and updates the statistics after all listeners. An exception of a listener stops the command. The rules for a listener:
[Write a plugin](../03-development/write-a-plugin.md#sample-data).

## Statistics Insights

**Scope:** internal

**Tag:** `app.statistics.insight_dimension`

**Interface:** `InsightDimensionProviderInterface`

**Registry:** `InsightDimensionRegistry`

**Implementations:** Indications, Indication groups, Specialities, Assignments, Departments, Occasions, Infections, Secondary transports.

To add a dimension, follow [../04-features/statistics/insights.md](../04-features/statistics/insights.md). Do not invent grouping models; nested groups require existing domain membership.

## Statistics summarized reports

**Scope:** internal

**Tag:** `app.statistics.report_type`

**Interface:** `ReportTypeInterface`

**Registry:** `ReportTypeRegistry`

**Implementations:** `MonthlyReportType` (previous completed calendar month summary), `TransportTimeProfileReportType` (allocation composition across transport-time buckets).

Catalog: `GET /statistics/reports`. Detail: `GET /statistics/reports/{type}`.

To add another predefined report (e.g. quarterly), implement `ReportTypeInterface` under `src/Statistics/Application/SummarizedReport/`.

## Analysis Explorer query mappers

**Scope:** internal

**Tag:** `app.analysis_explorer.query_mapper`

**Interface:** `ExplorerAnalysisQueryMapperInterface`

**Registry:** `ExplorerQueryMapperRegistry`

**Implementations:** `ExplorerAllocationQueryMapper`, `ExplorerHospitalQueryMapper`

To add a new data source, also implement `DataSourceCapabilitiesProviderInterface`.

## Tabular exporters

**Scope:** internal

**Tag:** `statistics.tabular_exporter`

**Registry:** `TabularExporterRegistry`

**Implementations:** `CsvTabularExporter`

## Notification types

**Scope:** internal

**Attribute:** `#[NotificationDefinition]` on a subclass of `AppNotification`

**Registry:** `NotificationRegistry` (filled by `NotificationDefinitionPass`, which also validates every definition)

**Parameters:** stored raw (numbers, Unix timestamps, select keys), never formatted text. The texts format numbers and
dates with ICU in the reader's locale (`{count, number}`, `{date, date, ::yMMMd}`). For a value ICU cannot format, the
type overrides the static `AppNotification::displayParameters(array $parameters, string $locale)`; inbox, toasts and
email call it before they translate (example: the storage types format byte sizes, #2742).

See [../04-features/notification/README.md](../04-features/notification/README.md).

## Hospital edit sections

**Scope:** internal

**Tag:** `allocation.hospital_edit_section`

**Interface:** `HospitalEditSectionProviderInterface` (`src/Allocation/Application/Hospital/EditSection/`)

**Registry:** `HospitalEditSectionRegistry`, rendered by the Twig function `hospital_edit_sections(hospital)` in
`@Allocation/hospitals/_edit_shell.html.twig`

**Implementations:** `EncounterHospitalEditSectionProvider` (encounter access grants, #1046)

Lets other contexts add a sidebar group with links to the hospital edit pages without a dependency from
`Allocation` on them. Providers check access themselves and return no section for users who may not open
the page. A page that wants its link highlighted passes `activeSection: '<section key>.<link key>'` to the
edit shell.

## Explore glossary entries

**Scope:** plugin API

**Tag:** `allocation.catalog_glossary_entry`

**Interface:** `CatalogGlossaryEntryProviderInterface` (`src/Allocation/Application/Explore/Catalog/`)

**Registry:** `CatalogGlossaryEntryRegistry`, rendered on the glossary hub `@Allocation/glossary/index.html.twig`

**Implementations:** `EncounterGlossaryEntryProvider` (MTS glossary, #1056); in the `test` environment `InpatientStayGlossaryEntries` of the test bundle (#2891)

Lets other contexts add a card to the glossary hub in the help that links to a glossary page on their own
route, without a dependency from `Allocation` on them. Route names start with `app_help_glossary_` and
paths with `/help/glossary/`; the entry's `route` and `detailRoutes` belong to the glossary entry of the
navigation tree ([ADR 042](decisions/042-glossary-and-data-catalog-in-help.md)). Rules for such pages:
[explore-glossary.md](../04-features/allocation/explore-glossary.md).

## Explore data catalog

**Scope:** plugin API

**Tag:** `allocation.data_catalog_object`

**Interface:** `DataCatalogContributorInterface` (`src/Allocation/Application/Explore/DataCatalog/`)

**Registry:** `DataCatalogRegistry` (rejects duplicate object and variable keys); `DataCatalog` resolves the
visible objects for `/help/data-catalog`

**Implementations:** `AllocationDataCatalogContributor` (allocation, MCI case, hospital, dispatch area, state and the other
reference objects),
`EncounterDataCatalogContributor` (encounter base data), `EdVisitDataCatalogContributor` (ed-visit plugin), both
gated by `ENCOUNTER_VIEW_CASES_IN_ANY_HOSPITAL`, #1415; contributors live in
`Application/DataCatalog/` (tag-only wiring); in the `test` environment `InpatientStayDataCatalog` of the test bundle (#2891)

Each context documents the stored fields of its data objects through the same interface, the core
included. A `DataObjectDefinition` names the entity, translation domain, icon, groups of
`VariableDefinition`s (stable key, mapped property, optional range, code labels and code-set enum), whether a plugin
contributes it, and an optional granted attribute. Table, column, type, nullability, enum codes and
reference targets come from the Doctrine mapping. Rules and translation keys:
[data-catalog.md](../04-features/allocation/data-catalog.md).

## Explore overview tiles

**Scope:** plugin API

**Tag:** `allocation.explore_entry`

**Interface:** `ExploreEntryProviderInterface` (`src/Allocation/Application/Explore/Overview/`)

**Registry:** `ExploreEntryRegistry` (by `ExploreGroup`), passed by `ExploreController` to
`@Allocation/explore.html.twig`, which renders the tiles of a group after its fixed ones
(`_explore_contributed_tiles.html.twig`)

**Implementations:** `EncounterExploreEntryProvider` of the ED visit plugin (ED visit list, #1178) and
`SchemaExploreEntryForwarder` of Encounter (the tiles of encounter schemas, ADR 037, #1274); in the `test` environment `InpatientStayOverviewEntries` of the test bundle (#2891)

Lets other contexts add a tile (title, description, Tabler icon, route, beta badge) to the groups `cases`,
`organisation`, `structure` or `features` of the Explore overview without a dependency from `Allocation` on them.
Explore decides the visibility: a tile is shown when `is_granted($grantedAttribute)` holds, checked without a
subject; the target page checks its access itself. Tiles of a group are ordered by weight, then key; a key may be
contributed once. Providers run on every request of the overview and must not query the database. Name target
routes `app_explore_…`, so that the Explore entry of the navigation is active.

## Allocation case file sections

**Scope:** internal

**Tag:** `allocation.case_section`

**Interface:** `AllocationCaseSectionProviderInterface` (`src/Allocation/Application/CaseFile/`)

**Registry:** `AllocationCaseSectionRegistry`, rendered by the Twig function `allocation_case_sections(allocation)` in
`@Allocation/allocations/show.html.twig` (main column, below origin and destination)

**Implementations:** `HospitalCourseCaseSectionProvider` (encounter card "Hospital course", #1055)

Lets other contexts add a card with case-level data to the allocation case file without a dependency from
`Allocation` on them. A section names a Twig template of the providing context and its variables; the
template renders the whole card. Providers check access themselves (the page itself only needs
`AllocationVoter::VIEW`) and return no section for users who may not see it. Keep the check free of
database queries for ordinary participants (check roles before grants): the case file has a query
budget (`ShowAllocationControllerTest`).

## Allocation list filters and columns

**Scope:** internal

**Tag:** `allocation.list_extension`

**Interface:** `AllocationListExtensionInterface` (`src/Allocation/Application/ListExtension/`)

**Registry:** `AllocationListExtensionRegistry`, used by `ListAllocationsController`, `ListAllocationsQuery`,
`AllocationListResultCountQuery` and `AllocationListColumns`

**Implementations:** `EncounterAllocationListExtension` (filter "Linked encounter", column "Encounter" and the columns of encounter schemas, #1203)

Lets other contexts add one select filter and one or more columns to the Explore allocation list
(`/explore/allocation`) without a dependency from `Allocation` on them. An extension owns a key, the query parameter of
its filter; its columns have their own keys, unique across the list, which are also the row values their cell
templates read.

- **Access per row.** The list spans hospitals. `isAvailableFor()` decides whether a user sees filter and column at
  all; `applyFilter()` must also exclude rows of hospitals the user may not see when that data decides the filter,
  and `cellsFor()` returns no value for those rows. One grant for one hospital never reveals data of another.
- **Filter.** `filter()` describes a select (label, "all" label, choices, translation domain, help, optional section heading). The drawer gets
  one accordion section per extension; the active filter count, the active filter badges, paging and the filter reset
  handle it like the built-in filters. Unknown values and values of unavailable extensions are ignored.
- **Columns.** `columns()` are DataTable columns (usually `DataTableColumns::configurable(..., 'visible' => false)`).
  Every extension column is part of the preference schema, so a saved choice survives, but only available users get
  them in the picker. `columnsShownFor()` can show columns while a filter value is active, without saving them.
  `cellsFor()` runs once per page with the ids and hospitals of the visible rows and the extension's visible columns;
  a few queries, never one per row.
- **Count.** `dataTables()` names the tables a filter reads; their writes start a new cached result count
  ([explore-allocation-list.md](../04-features/allocation/explore-allocation-list.md#result-count)).

The export of the own hospital's allocations does not apply extension filters.

## Import data removers

**Scope:** plugin API

**Tag:** `import.data_remover`

**Interface:** `ImportDataRemoverInterface` (`src/Import/Application/Contracts/`)

**Consumer:** `ImportRelatedDataCleanupService::removeRows()`, used by import deletion and by the cleanup
before a reprocess or a redelivered run (there after the [rerun participants](#import-rerun-participants))

**Implementations:** `EncounterImportDataRemover` (the records every encounter schema handler created for the
import, their pending assignments and decisions, #1047, #1274, #1307; encounters with other records stay, #1300;
for an encounter import, the encounters left without records go with their assignment, #1644),
`EncounterMatchDataRemover` (links, proposals and decisions of the import's allocations or
visits, then a matcher rerun for the freed hospital-days, #1053; priority 10, so it runs while the visits
still exist; before a rerun of an allocation import it queues no rerun, the restore of ADR 050 does); in the `test` environment `InpatientStayImportDataRemover` of the test bundle (#2891)

Lets a context that stores rows per import remove them together with the import's own rows, in the same
transaction, without a dependency from `Import` on that context. `key()` names the count in the cleanup
log (`import.<key>.cleared`). Removers run before the allocation rows are deleted, in descending priority
(`#[AsTaggedItem(priority: …)]`).

A remover may refuse with `ImportDeletionRefusedException` (`src/Import/Application/Contracts/`): before it
removed anything, or while the removal transaction can still roll back. The import then stays complete, and
the exception's `reason` (a translatable message of the refusing context) is shown to the user: the import
page and the administration show it as a flash message, a bulk deletion counts the import as skipped
(`import.bulk_delete.refused`), and the deletion after an encounter key change skips it
(`encounter.key_change.import_refused`). Callers reset the entity manager after a refusal, because the
rolled-back transaction closes it.

## Account removal participants

**Scope:** plugin API (#2894)

**Tag:** `app.account_removal_participant`

**Interface:** `AccountRemovalParticipantInterface` (`src/Shared/Application/AccountRemoval/`)

**Consumer:** `AccountRemover::remove()` (`src/User/Infrastructure/AccountRemoval/`), used by the admin action
"Remove account" and the self-service removal in the account settings (#1575)

**Implementations:** one `<Context>AccountRemovalParticipant` per context that stores personal data or personal
state of an account (Allocation, Analytics, Content, Encounter, Engagement, Feedback, Import, Notification,
Onboarding, Research, Shared, Statistics, User); what each removes or clears is listed in the
[personal data inventory](../04-features/user/personal-data-inventory.md)

Lets every context remove or clear its data of an account when the account is removed by pseudonymisation in place
(ADR 052), without a dependency from `User` on that context. The participants run in one transaction before the
account row is pseudonymised, in descending priority (`#[AsTaggedItem(priority: …)]`; Research runs last with
`-100` among the participants that change data). After it,
`AuditConnectionMetadataAccountRemovalParticipant` (Shared, `-1000`, step `audit`) removes IP address and user agent
from every audit entry of the account, so entries a participant writes during the removal are covered too; a new
participant needs a priority above it. The participants receive a `RemovedAccount` with the id and the old
username and e-mail address, so they can find copies of them. `key()` names the step in the removal's audit entry
(`user.account_removed`), `removeForAccount()` returns the rows per item. A participant that throws rolls the whole
removal back; the failed step is recorded. Work that must not happen inside the transaction, such as removing files, goes into
`AccountRemovalAfterCommitInterface`: the removal and the hard delete of an account call `afterCommit()` after their
commit and `discard()` after a rollback (#2504; Research removes the export archives of the withdrawn requests there). A new personal field or reference to `user` needs an entry in the
inventory and, where it holds personal data, a participant (raise `AccountRemover::ROUTINE_VERSION`).

A plugin implements a participant only for personal values of its own, such as a name or a free text that it copied,
or rows it must delete. Its foreign keys to `user` need none, because the account row stays (ADR 052). The plugin uses
its plugin key as `key()` and the default priority, which is above the `audit` step (`HospitalNotesAccountRemover` in
the test bundle `HospitalNotesTestBundle`).

## Plugin data tables

**Scope:** plugin API

**Method:** `PluginBundleInterface::dataTables()` (`src/Plugin/Contract/`), a list of `PluginDataTable`

**Consumers:** `PluginDataTables` (`src/Plugin/Infrastructure/`), behind `PluginDataTablesInterface`
(`src/Shared/Application/Plugin/`); `PersonalDataReferences` (`src/User/Application/PersonalData/`), used by
`PersonalDataOverviewQuery` and `PersonalDataReferenceCheck`; `app:plugin:status`, which stores the list with the
plugin key and checks it with `PluginDataTableCheck` (#2888)

**Implementations:** `EdVisitBundle` of the ED visit plugin; in the `test` environment `InpatientStayTestBundle` and
`HospitalNotesTestBundle`

Lets a plugin list its tables with hospital or personal data
([plugin-api.md](plugin-api.md#data-tables)). The person columns of the list are the plugin's foreign keys to `user`:
the personal data overview (#1576) counts them, and the application names no table of the plugin (ADR 052, amendment
of #2464). Each person column maps to a `PersonalDataKind`: a decision in data preparation or an entry in the plugin. The
overview counts per kind and names the plugin (#3266). A duplicate fails when the list is read. Data that the removal must delete or clear goes into an
[account removal participant](#account-removal-participants). The plugin also documents these tables and their
treatment on account removal in a personal data section of its own docs; the
[personal data inventory](../04-features/user/personal-data-inventory.md) of the application covers only the
application.

## Plugin roles

**Scope:** plugin API (#2887)

**Interface:** `PluginRolesInterface` (`src/Plugin/Contract/`) on the plugin bundle, a list of `PluginRole`

**Consumers:** `PluginRolesPass` (`src/Plugin/Infrastructure/DependencyInjection/`): checks the names and adds the
roles with `inheritedByAdmin` to `ROLE_ADMIN` in the role hierarchy; `PluginRoles` (`src/Plugin/Infrastructure/`),
behind `PluginRoleLabelsInterface` (`src/Shared/Application/Plugin/`), for the user form in the administration and the
personal data overview

**Implementations:** `EdVisitBundle` of the ED visit plugin; in the `test` environment `InpatientStayTestBundle`

Lets a plugin declare roles for its own pages ([plugin-api.md](plugin-api.md#roles)). A bundle cannot extend
`ROLE_ADMIN` with its own configuration, because the entry in `config/packages/security.yaml` replaces it.

## Hospital data removal participants

**Scope:** plugin API (#2894)

**Tag:** `app.hospital_data_removal_participant`

**Interface:** `HospitalDataRemovalParticipantInterface` (`src/Shared/Application/HospitalDataRemoval/`)

**Consumer:** `RemoveHospitalDataMessageHandler` and `HospitalDataRemover::preview()`
(`src/Allocation/`), started by `app:hospital:remove-data` (#1539)

**Implementations, in order:** Plugin (`300`: the stored data tables of plugins removed with their data kept, #2888),
Encounter (`200`: encounter imports, plugin data, encounters, key state, encounter grants), Import (`100`: every remaining import with its allocations, closures, projection rows, rejects and files),
Allocation (`50`: leftover allocations, MCI cases and closures, hospital grants, assignment requests), Engagement,
Notification, Statistics (projection and closure rows, then the overview views are refreshed), User (upload
authority confirmations), KPI (`-100`: recomputes the affected days)

Lets every context remove its data of one hospital when the hospital's data is removed (ADR 052, section 9), without
a dependency from `Allocation` on that context. The hospital row itself stays. The participants run in a background
job in descending priority (`#[AsTaggedItem(priority: …)]`); the steps are not one transaction, so every participant
must find nothing left when it runs again. A participant that must wait (a running import) throws
`RecoverableMessageHandlingException`; any other exception marks the step as failed and fails the job, which
Messenger retries. Once no retry follows, the failed step is recorded in the audit entry `hospital.data_removed`.
`countForHospital()` feeds the preview, `removeForHospital()` returns the rows per item for the report. A participant that deletes audited entities clears their audit `changes`
(`AuditPersonalValueEraser`): `clearChangesOfEntities()` with ids collected before the deletion, or
`clearChangesOfEntitiesSelectedBy()` with a query of the ids, run before the deletion, for large tables and for rows
that go with others (an import's rows, `ON DELETE CASCADE`). A new table with a hospital id needs a participant (raise
`RemoveHospitalDataMessageHandler::ROUTINE_VERSION`) and an entry in
[hospital-data-removal.md](../05-operations/hospital-data-removal.md).

### Plugins without encounter schema

A plugin without encounter schema whose `dataTables()` lists tables removes them with a participant of its own
(#2894). It uses its plugin key as `key()` and the default priority `0`, or a priority above `200` when its tables
refer to `import` or `encounter` without `ON DELETE CASCADE`. It empties the audit `changes` of its audited rows
before it deletes them, and it finds nothing left when it runs again. The removal pages name the step with its
`label()`, a text of the plugin's own translation domain in English and German (#3267). A stored run shows the key of a
step whose plugin was removed.
`app:plugin:status --strict` (`EncounterHospitalDataRemoverCheck`) fails for such a plugin without a participant in
the namespace of its bundle. `HospitalNotesTestBundle` is the example in the test environment.

### Encounter plugins

**Tag:** `encounter.hospital_data_remover`, **interface:** `EncounterHospitalDataRemoverInterface`
(`src/Encounter/Contract/Plugin/`), **consumer:** the Encounter participant above: `clearAuditChangesForHospital()`
before any import of the hospital is deleted, `removeForHospital()` between the deletion of the encounter imports and
that of the encounters.

Every encounter plugin provides one for what it keeps about a hospital beyond its imports (ED visit: validation
samples, matches, carry-overs, visits); a plugin without such data returns an empty array.
`clearAuditChangesForHospital()` empties the audit `changes` of the plugin's audited rows of the hospital (ED visit:
matches, validation samples and items), before deleting the imports and allocations takes some of them; a plugin
without audited entities does nothing.
`app:plugin:status --strict` (`EncounterHospitalDataRemoverCheck`, #2893) fails for an installed encounter plugin
without one, in every installation.

## Import rerun participants

**Scope:** plugin API

**Tag:** `import.rerun_participant`

**Interface:** `ImportRerunParticipantInterface` (`src/Import/Application/Contracts/`)

**Consumers:** `ImportPreviousRunCleanupService::cleanup()` calls `beforeRerun(int $importId)`, i.e. the cleanup before
a run replaces the data of an earlier run or attempt of the same import: reprocess, batch requeue, redelivery and the
resume of a failed run. `ImportAllocationDeduplicationService` calls `beforeDuplicatesRemoved(int $importId, array
$allocationIds)` with the allocations the deduplication after a run is about to delete (mostly rows of older imports
that the new import replaces), in the deleting transaction. Deletion calls neither.

**Implementations:** `MatchDecisionSnapshot` (ED visit plugin): keeps the manual match decisions and the match
validation items of an allocation import's allocations, or of the duplicates about to be deleted, under their
carry-over key (`AllocationIdentityKey`); `RestoreMatchDecisionsListener` writes them for the new or kept allocations
on `ImportCompleted`
([ADR 050](decisions/050-carry-over-of-match-decisions-on-reprocess.md), #2108); in the `test` environment `InpatientStayRerunParticipant` of the test bundle (#2891)

Lets a context keep what it needs from an import's earlier run before the [data removers](#import-data-removers)
remove it, without a dependency from `Import` on that context. `beforeRerun(int $importId)` runs for every import
type in the same transaction as the removers and before them, so the import's rows still exist. A participant that
throws stops the cleanup: nothing is removed, and the exception reaches the run. Restoring is up to the participant, for example in a
listener on `ImportCompleted`; Import keeps nothing for it. A participant checks the import type itself and returns
when the import is not its concern.

## Import detail sections

**Scope:** plugin API

**Tag:** `import.detail_section`

**Interface:** `ImportDetailSectionProviderInterface` (`src/Import/Application/Contracts/`), takes the import id and
returns an `ImportDetailSection` (template and context) or null

**Consumer:** `ImportDetailViewFactory` (import detail page, imports of every type)

**Implementations:** `MatchCarryOverImportSection` (ED visit plugin): on an allocation import, the match decisions its
last reprocess restored, dropped or found ambiguous (link decisions and validation items), for people with `EncounterAttribute::REVIEW` on the hospital
([ADR 050](decisions/050-carry-over-of-match-decisions-on-reprocess.md), #2108); in the `test` environment `InpatientStayImportSection` of the test bundle (#2891)

Lets a context show something about an import it did not create, without a dependency from `Import` on that
context. The page only checks that the user may view the import; the provider returns null when its section is
empty or the current user may not see it. Sections appear below the type section, in provider order. The section of
the import's own type (encounter imports) stays with [import type extensions](#import-type-extensions).

## Import workflow dispatchers

**Scope:** internal

**Tag:** `import.workflow_dispatcher`

**Interface:** `ImportTypeWorkflowDispatcherInterface` (`src/Import/Application/Contracts/`), keyed by
`importType()`

**Consumer:** `ImportStartDispatcher` (reprocess, `app:import:start`, batch requeue)

**Implementations:** `ImportEncountersDispatcher` (`ImportType::ENCOUNTER`, #1048)

Lets a context that processes its own import type register and queue runs of it without a dependency from
`Import` on that context. Allocation and closure imports keep their direct dispatchers. The type itself is a
case of `ImportType`; the processing context owns message, handler, pages and access checks.

## Import type extensions

**Scope:** internal

**Tag:** `import.type_extension`

**Interface:** `ImportTypeExtensionInterface` (`src/Import/Application/Contracts/`)

**Registry:** `ImportTypeExtensionRegistry`; consumers `ImportUploadTargets` (who may upload which type where, #1351),
`ImportCreateType` / `NewImportController` (upload form), `ImportVoter`, `ListImportsQuery`, `ImportDetailViewFactory` (`detail.typeSection` on the detail page) and the admin `ImportCrudController` (`adminDetails()` on its detail page, #1563)

**Implementations:** `EncounterImportTypeExtension` (`ImportType::ENCOUNTER`, #1048)

Lets an import type of another context use the generic import pages: whether the user may choose the
type, the hospitals they may upload it for and see it on, extra unmapped form fields with their checks,
own state created with the import, the decision for every `ImportVoter` attribute, a section on the
detail page and plain-text lines for the operator on the admin backend's import detail page (in a fieldset named
after the type; the admin page escapes the values). The section can also set the headline count of imported records
(`ImportTypeDetailSection::$importedRecordCount`) when the type counts them differently from the rows that
passed validation: encounter imports count inserted visits, not the known visits they skip (#1463). The type
also needs a workflow dispatcher (above) for its runs.

## Plugin API version

**Scope:** plugin API

**Version:** `Kernel::PLUGIN_API_VERSION` (`src/Kernel.php`), the same version as the virtual package
`nplhse/cois-plugin-api` in `provide` of the root `composer.json`

**Check:** `PluginApiCheck` (`src/Plugin/Infrastructure/`), called by `Kernel::build()`

The extension points that plugins use have their own version, independent of the application version (ADR 057,
"Plugin API version"). [plugin-api.md](plugin-api.md) lists what belongs to the plugin API and records its changes. A plugin is every package that requires `nplhse/cois-plugin-api` with the range it supports,
for example `"nplhse/cois-plugin-api": "^1.0"` (the ED visit plugin). Composer refuses a plugin whose range does not
include the provided version. When the container is built, `PluginApiCheck` reads `vendor/composer/installed.json`
and stops the build with a message that names the plugin, its range and the API version; this covers installations
that bypass Composer. An incompatible change of the plugin API raises the major version, a compatible new hook the
minor version. `PluginApiCheckTest` keeps the constant and `composer.json` equal, `PluginApiComposerTest` lets
Composer resolve a plugin against the provided version.

## Encounter schemas

**Scope:** plugin API

**Tag:** `encounter.dimension`

**Interface:** `EncounterDimensionInterface` (`src/Encounter/Contract/Schema/`)

**Registry:** `EncounterDimensionRegistry` (by schema name)

**Implementations:** `EdVisitDimension` (`ed_visit` v1, #1047)

Each schema of the canonical exchange format (`ed_visit`; later `inpatient_stay`, `diagnosis`,
`procedure`) provides its label (`label()`, shown in the upload form and the import report), its
supported versions and, per version, the field contract in header order: name, type
(`EncounterFieldType`), required flag, code list and range, plus the accepted fingerprint rules per
version (`fingerprintRules()`). The encounter import (#1048) validates files against the contract
(`EncounterFileValidator`); the schema's handler maps and writes the rows (below). Vendor formats are not
server extensions; they are source profiles of the data preparation tool. See
[ADR 026](decisions/026-encounter-data-context-and-exchange-format.md).

## Encounter assignments

**Scope:** plugin API

**Service:** `EncounterAssignmentsInterface` (`src/Encounter/Contract/Assignment/`), implemented by
`EncounterAssignments`; injected by schema handlers of attaching schemas

Finds the encounter of a record of a schema that attaches to existing encounters
([ADR 037](decisions/037-encounter-case-hub-and-schema-plugins.md#finding-the-encounter)). An
`AssignmentRequest` names hospital and key generation of the import and optionally an allocation, a case
pseudonym and a time; candidates come only from that hospital and key generation:

- by allocation: the encounter with an effective link (auto-accepted or confirmed) to the allocation;
- by case pseudonym: every encounter with the pseudonym.

The `AssignmentResult` is `assigned` (the allocation's encounter when the pseudonym finds nothing or agrees,
otherwise exactly one pseudonym match), `no_candidate`, `ambiguous` (several pseudonym matches) or
`contradictory` (the allocation's encounter and the pseudonym's encounters differ), with every candidate and
its `CandidateReason`. Nothing is guessed, and there is no time rule yet. `recordPending()` keeps an
unassigned record with its request and candidates in `encounter_pending_assignment`, inside the import's
transaction. Reviewers decide conflicts on the detail page of each conflict (#1307, #1402): the core then calls the handler's
`attach($recordId, $encounterId)`, which must update only an existing record of the schema that is still
without encounter and return whether it did; the pending record is removed only after that. Automatic
retries after encounter imports use the same method (`AssignmentRetrier`). Writes that decide the encounter
of a record take `EncounterHospitalLockInterface` (one lock per hospital, inside the transaction): the
decisions, retries, the encounter import write and the matcher (#1300). The effective assignment of an
encounter to an IVENA allocation is `encounter.allocation_id`; a schema that keeps its own matching history
writes it through `EncounterAllocationAssignmentsInterface` in the same transaction (the ED matching does).
A handler that implements `ReprocessingSchemaHandlerInterface` reconciles its records when the import is
reprocessed (keeps unchanged ones); others are removed and written again in the same transaction.
Handlers count their results with
`AssignmentCounts` and return them in `SchemaWriteResult::$assignments`: the import report shows assigned,
unassigned (no candidate) and conflicts (ambiguous or contradictory). Record tables reference `encounter`
with ON DELETE RESTRICT (or no action, as `ed_visit`), so an encounter is never removed while a record
references it; removing an import removes only its records.

## Encounter record sections

**Scope:** plugin API

**Tag:** `encounter.record_section`

**Interface:** `RecordSectionProviderInterface` (`src/Encounter/Contract/Display/`)

**Registry:** `RecordSectionRegistry`, used by `HospitalCourseCaseSectionProvider`; the ED visit detail page
(`ShowVisitController`, section "Further clinical data", #1401) reads the tagged providers through the contract

**Course:** `EncounterCourseProviderInterface` (tag `encounter.course`, same directory), implemented by
`EdVisitCourseProvider` of the ED visit plugin; in the `test` environment `InpatientStayCourse` of the test bundle (#2891)

**Implementations:** in the `test` environment `InpatientStayRecordSections` of the test bundle
(`tests/Fixtures/Plugin/InpatientStay/`)

Lets an encounter schema show its records of an encounter in the hospital course card of the allocation case
file (ADR 037). The card asks only after it checked `VIEW_CASES` and found the effective link; a provider returns
`RecordSection`s (key, Twig template of the schema, variables) or none, with one query at most (query budget of the
case file). The schema whose records decide the assignment (the ED visit with its match review) contributes the
course at the top of the card instead: `courseForEncounter()` returns an `EncounterCourse` (template and variables,
or none when it has a record but nothing to show) or null without a record. While a course provider has a record,
the card offers no "Remove assignment", and `UnassignEncounterController` refuses the removal by the same rule
(#1375).

## Encounter pending record details

**Scope:** plugin API

**Tag:** `encounter.pending_record_details`

**Interface:** `PendingRecordDetailsProviderInterface` (`src/Encounter/Contract/Display/`), with
`PendingRecordDetails` and `PendingRecordField`

**Registry:** `PendingRecordDetailsRegistry`, used by `ShowAssignmentConflictController`

**Implementations:** in the `test` environment `InpatientStayPendingDetails` of the test bundle
(`tests/Fixtures/Plugin/InpatientStay/`); no production schema attaches to encounters yet

Lets an attaching schema show a pending record on the detail page of an assignment conflict (#1402). The record
lives in the schema's own table and `encounter_pending_assignment` keeps only its id, so only the schema can read
it back. `supports($schema)` picks the provider; `detailsFor($schema, $recordId)` returns the values compared
row by row with the candidate encounters (`at`, `age`, `gender` as `M`, `F` or `X`; null when the schema does not
have them) and further `PendingRecordField`s (label of a translation domain, formatted value), or null when the
record is gone. The page asks after it checked `REVIEW` on the hospital, with one query per call. Without a
provider the page compares only what the import asked for (case key, allocation, time) and says that there are no
details for this kind of data. The candidates' other values come from the existing extension points: list columns
(`encounter.list_column`) and record sections (`encounter.record_section`).

## Encounter key change figures

**Scope:** plugin API

**Tag:** `encounter.key_change_figures`

**Interface:** `KeyChangeFiguresProviderInterface` (`src/Encounter/Contract/KeyChange/`)

**Consumer:** `EncounterKeyChangeSummaryQuery` (the key change page, ADR 027)

**Implementations:** `KeyChangeFiguresQuery` of the ED visit plugin (links and decisions of the match review); in the `test` environment `InpatientStayKeyChangeFigures` of the test bundle (#2891)

The key change page tells what a key change with "delete" removes. The core counts the hospital's encounters
(table `encounter`) and encounter imports; a schema adds what it keeps of its own, as `KeyChangeFigures` (effective
IVENA links, review decisions). The core adds the figures of all providers up; without a provider they are 0 and the
page text leaves them out (#1375).

## Encounter record page links

**Scope:** plugin API

**Tag:** `encounter.link`

**Interface:** `EncounterLinkProviderInterface` (`src/Encounter/Contract/Display/`)

**Registry:** `EncounterLinkRegistry`, used by `AssignmentConflictQuery` (the assignment conflict page) and
`EncounterCrudController` (detail page of the encounter list in the back office, #2698)

**Implementations:** `EdVisitEncounterLinkProvider` of the ED visit plugin (link to the visit page); in the `test`
environment `TestVisitEncounterLinks` of the test bundle

Lets an encounter schema link encounters to its own record page on core pages that list encounters (#1300). The
core asks once per page with the encounter ids, after it checked access to their hospital; the provider returns a
URL for the encounters it has a page for, in one query, and the first link wins. Without a provider the conflict
page shows the encounters' anchor without a link; they can still be assigned.

## Encounter record counts

**Scope:** plugin API

**Tag:** `encounter.record_count`

**Interface:** `EncounterRecordCountProviderInterface` (`src/Encounter/Contract/Display/`)

**Registry:** `EncounterRecordCountRegistry`, used by `EncounterCrudController` (the encounter list of the back
office, `/admin/encounters`)

**Implementations:** `EdVisitRecordCounts` of the ED visit plugin; in the `test` environment
`InpatientStayRecordCounts` of the test bundle

Lets an encounter schema say how many of its records each encounter has (#2698). The back office asks once per list
or detail page with the encounter ids of that page; the provider returns a count per encounter in one query and
leaves out encounters without records. The list shows one badge per schema with a count above 0, labelled with the
schema's dimension label and ordered by schema name. Without a provider the encounters of that schema show no badge.
The filter "Without records" does not use this hook: it reads the foreign keys to `encounter` like the cleanup
(`NoRecordCondition`), so it also finds records of schemas without a provider.

## Encounter list columns

**Scope:** plugin API

**Tag:** `encounter.list_column`

**Interface:** `EncounterListColumnProviderInterface` (`src/Encounter/Contract/Display/`)

**Registry:** `EncounterListColumnRegistry`, used by `EncounterAllocationListExtension` (columns) and
`EncounterListCellsController` (`GET /explore/allocation/encounter-cells`)

**Implementations:** `EdVisitListColumnProvider` of the ED visit plugin: "Triage category" (MTS colour badge with its
name), "MTS diagram", "MTS indicator"; in the `test` environment `InpatientStayEncounterListColumn` of the test bundle (#2891)

Lets an encounter schema add picker columns to the Explore allocation list (#1203). `columns()` declares
`EncounterListColumn`s (key unique across schemas and prefixed with the schema, label, translation domain); the
encounter list extension turns each into a column of the [allocation list](#allocation-list-filters-and-columns), not
shown by default and not by the encounter filter. A visible cell of a linked encounter holds a placeholder; the
Stimulus controller `encounter-list-cell` collects the encounter ids and columns of all placeholders of a page and
loads them with one request (at most 100 ids). The endpoint checks `VIEW_CASES` per encounter by its own hospital,
drops ids the user may not see and unknown columns, then asks each provider once for its requested columns.
`cellsForEncounters()` answers an `EncounterListCell` (Twig template of the schema and its variables) per column and
encounter with a value, with one query per call, and checks no access itself. The answer is
`{"cells": {"<id>": {"<column>": "<html>"}}}` with `Cache-Control: no-store, private`; without a value the
placeholder is removed and the cell stays empty.

## Encounter import record links

**Scope:** plugin API

**Tag:** `encounter.import_records_link`

**Interface:** `ImportRecordsLinkProviderInterface` (`src/Encounter/Contract/Display/`)

**Consumer:** `EncounterImportTypeExtension::detailSection()`, which passes the link to the import detail page as
a record action (`ImportTypeDetailSection::$recordActions`)

**Implementations:** `EdVisitImportRecordsLinkProvider` of the ED visit plugin (visit list filtered to the import); in
the `test` environment `TestVisitImportRecordsLink` of the test bundle

Lets an encounter schema link an import of its schema to the records it brought in, as a button in the actions of
the import detail page (#1413). The core asks only with `VIEW_CASES` on the import's hospital, passing the schema,
the import id and the hospital's public id; a provider returns a link for its own schema only, and the first link
wins. Imports of a schema without a provider show no button.

## Encounter Explore tiles

**Scope:** plugin API

**Tag:** `encounter.explore_entry`

**Interface:** `ExploreEntryProviderInterface` (`src/Encounter/Contract/Display/`)

**Consumer:** `SchemaExploreEntryForwarder` (`src/Encounter/UI/Navigation/`), which forwards the tiles to the
[Explore overview](#explore-overview-tiles) in the group `cases`, after the ED visit list; it is part of the core,
so the tiles stay without the ED visit plugin (#1300)

**Implementations:** in the `test` environment `InpatientStayExploreEntries` of the test bundle

Lets an encounter schema add a tile to the Explore overview. Explore shows it to users who may view cases of at least
one hospital (`EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL`, `EncounterCasesAnywhereVoter`: beta role and grant
action `VIEW_CASES` or `REVIEW` somewhere, or `ROLE_ADMIN`); the target page checks `VIEW_CASES` per hospital.

## Plugin bundles

**Scope:** plugin API

**Marker:** `PluginBundleInterface` (`src/Plugin/Contract/`) on a Symfony bundle

**Consumer:** `PluginRouteLoader` (`src/Plugin/Infrastructure/Routing/`, route type `plugins`,
`config/routes/plugins.php`): imports `config/routes.php` of every enabled marked bundle

**Implementations:** through `EncounterPluginBundleInterface`, the bundles below

A plugin is a Composer package that requires `nplhse/cois-plugin-api` ([Plugin API version](#plugin-api-version))
and ships a bundle with this marker (ADR 057, "Plugins in general"). What it adds follows from the extension points
it implements; there is no plugin type. A plugin without an encounter schema implements `PluginBundleInterface`
directly. The marker has three static methods:

- `pluginKey()` returns the permanent plugin key ([Plugin key](plugin-api.md#plugin-key)). `PluginKeyCheck` validates the
  keys in `Kernel::build()`.
- `displayName()` returns the name of the plugin shown to users.
- `dataTables()` lists the tables of the plugin with hospital or personal data.

## Plugin components

**Scope:** internal

**Tag:** `app.plugin_component_provider` (`PluginComponentProviderInterface`, `src/Plugin/Application/`)

**Consumer:** `PluginStatusReader` (`src/Plugin/Infrastructure/`) for the page "Plugins" and `app:plugin:status`

**Implementations:** `EncounterSchemaComponents` (`src/Encounter/Infrastructure/Plugin/`, encounter schemas)

A context that plugins extend says which of its components a plugin contributes and which have data without an
installed plugin (ADR 057, "Admin page Plugins"), so the plugin context does not depend on it. `componentsIn()` gets
the real path of a plugin package's installation folder and returns the identifiers whose code lies in it (for
encounter schemas: the class file of the registered schema). `withoutPlugin()` returns identifiers with data but
without a registered component, each with a short description (for encounter schemas: the number of imports in
`encounter_import`). Not part of the plugin API: only the application implements it, so it lives in
`App\Plugin\Application`, not in the plugin contract.

## Plugin database checks

**Tag:** `app.plugin_database_check` (`PluginDatabaseCheckInterface`, `src/Plugin/Application/`)

**Consumer:** `PluginStatusReader` (`src/Plugin/Infrastructure/`) for `app:plugin:status`

**Implementations:** `EncounterFactSourceDatabaseCheck` (`src/Statistics/Infrastructure/Plugin/`)

A context that reads database objects of plugins checks them after the migrations (ADR 059, "Lifecycle, performance
and validation"). Each problem names the plugin and the object; `app:plugin:status --strict` fails on it. Not part of
the plugin API: only the application implements it.

## Encounter fact sources

**Tag:** `app.statistics.encounter_fact_source_provider` (`EncounterFactSourceProviderInterface`,
`src/Statistics/Contract/FactSource/`)

**Consumers:** `EncounterFactSourcePass` (validation in `Kernel::build()`), `EncounterFactSourceRegistry`,
`EncounterFactSourceDatabaseCheck`, `DimensionRegistry` through `PluginDimensions`, `ExplorerPluginDimensions` (#2845)

**Implementations:** `EdVisitFactSources` (`plugins/ed-visit/`), `InpatientStayFactSources` (test bundle)

A plugin describes a table or view with at most one row per encounter (ADR 059, "Fact sources and matching"): its
column `encounter_id`, its dimensions (a column with one bucket key per row, the buckets in display order) and its
measures (a column with minutes). The core builds every query and joins the fact source through the encounter's
assignment; the plugin supplies no SQL. The static `factSources()` lets the container check the definitions when it is
built: keys `<plugin key>.<name>`, a registered plugin key, plain table and column names, buckets that exist, are unique
and are not `missing` or `unavailable`, the policy `OwnHospitals`, and at most one fact source per plugin marked as the
plugin record. A table needs a primary or unique key on `encounter_id` alone, which `app:plugin:status --strict` checks;
for a view the database cannot prove it, so it rests on the view's construction, its review and a contract test.

Every dimension of a fact source becomes an analysis dimension with the same key. An allocation has a value when its
assigned encounter belongs to the same hospital, the fact source has a row for that encounter and the row holds one of
the dimension's bucket keys; otherwise the value is missing, and an analysis by that dimension leaves the allocation
out. The fact source marked as the plugin record also gives the plugin its linkage dimension `<plugin key>.linkage`
with the buckets "linked" and "not linked". It counts every allocation of the population, so the key is reserved and
no fact source may use it.

The Analysis Explorer offers the dimensions of a plugin only for a scope of the user's own hospitals ("my hospitals" or
one hospital) and only when the user holds `ENCOUNTER_VIEW_AGGREGATES` for that plugin at every hospital of the scope
(policy `OwnHospitals`). Statistics asks `PluginAggregateAccessInterface`, which the Encounter context answers with its
voter. For any other scope or user the dimensions are not in the choice lists. A saved view with such a row
dimension runs over time instead, and a column by such a dimension is dropped, as for any dimension the user may not
use. A filter by such a dimension is left out without a notice. The dimensions of a plugin form a group of their
own, named by the plugin's display name (`PluginBundleInterface::displayName()`); their buckets keep the order the plugin gives them. The assistant
offers core dimensions only.

Every dimension of a plugin, its linkage dimension included, is also a filter with one value in the filter drawer, in a
group named by the plugin. The filter keeps the allocations whose value is the chosen bucket; allocations without a value
are left out. Result, cases per hospital and box plots use the same filtered population.

The measures of a plugin follow the same rule. Each measure is a choice of its own in the metric list, in the group of
its plugin, and shows the distribution of its minutes as a box plot like the transport time. The box plot counts an
allocation when its assigned encounter belongs to the same hospital and the fact source holds a value of at least 0
for it; an allocation without an encounter, without a row or with an empty or negative value is left out. The core
sets no upper limit: a plugin that knows implausible values leaves them out of its fact source. A saved view with a
measure the user may not use shows the default metric instead. The assistant offers no measures.

One case is one IVENA allocation to one hospital, and clinical records add to it. As a rule a case has one record of a
plugin, but the core does not rely on that: a plugin may store several records for one encounter. Statistics still
count one row per encounter, so a plugin whose records can repeat decides in its fact source how it handles them. It
either picks one record with a fixed rule (the test bundle takes the earliest stay, then the lowest id) or combines the
records into one row, for example their number or the longest duration. The plugin documents the rule, and a contract
test with two records of one encounter checks that the fact source returns one row. A plugin whose records create the
encounter, like the ED visit plugin, has one record per encounter by construction.

## Statistics widgets

**Scope:** plugin API

**Tag:** `app.statistics.widget_provider` (`StatisticsWidgetProviderInterface`, `src/Statistics/Contract/Widget/`)

**Consumers:** `StatisticsWidgetPass` (validation in `Kernel::build()`); the statistics overview through
`StatisticsWidgetRegistry`, `OfferedWidgets` and `OverviewWidgetsController`

**Implementations:** `EdVisitWidgets` of the [ED visit plugin](../../plugins/ed-visit/README.md); in the `test`
environment `InpatientStayWidgets` (`tests/Fixtures/Plugin/InpatientStay/`)

A plugin describes cards for the statistics overview (ADR 059, "Privacy"). It has at most one provider, which lists its
widgets (`StatisticsWidget`) in display order and returns the result of one widget for a scope and a period
(`WidgetQuery`). A widget shows exactly one result; a plugin with two statistics declares two widgets. The provider
returns null when it has no data.

| Form (`WidgetForm`) | Result | The plugin returns |
|---|---|---|
| `Figure` | `FigureResult` | the value; cases per hospital |
| `Distribution` | `DistributionResult` | cases and contributing hospital ids per bucket; cases per hospital |
| `Ranking` | `RankingResult` | as `Distribution`, with the name of every ranked value |
| `Statistic` | `StatisticResult` | median, quartiles, further percentiles; valid observations per hospital |
| `GroupedStatistic` | `GroupedStatisticResult` | one `StatisticResult` per bucket |

- A widget with the policy `Shared` also returns the cases or observations per hospital in all assignments, for the
  remainder check (ADR 058). A widget from encounter data uses `OwnHospitals`; the container cannot check this.
- The buckets of a distribution or a grouped statistic form one partition. Missing values are a bucket of their own when
  the plugin counts them.
- A ranking is for a list of values that is known only at runtime, for example a catalog in the database. The core sorts
  the values by cases (equal ones by key), keeps the first ones up to `limit` and adds up the others in the row "Other".
  The declared buckets of the widget, for example "not documented", have no rank and follow after it.
- The core renders `Figure` and `Statistic` as a KPI card, so that all single numbers look the same. These forms take no
  template (#3326). Every other form needs one: the core renders a statistics card, and the template renders its body.
- The KPI card of a `Statistic` shows the median and below it the quartiles as a badge ("IQR 52 – 79"). The card does not
  say "median", so the label of the widget should. A duration is a `Figure` with the mean (#3285). The container checks
  neither.
- The container build stops when a definition is invalid: a key other than `<plugin key>.<name>`, a duplicate key, an
  unregistered plugin key, a second provider of the plugin, missing, invalid or duplicate buckets, a ranking
  without a limit, a limit on another form, a missing template, a template on a `Figure` or `Statistic`, or a template
  without a namespace.

`WidgetResultGate` (`src/Statistics/Application/Widget/`) checks every result before display and computes the shares:

| Policy | What the viewer sees |
|---|---|
| `OwnHospitals` | exact figures, down to a single case. The permission for every hospital of the scope is checked before. |
| `Shared` | the whole result must pass the comparison rule, the remainder check (ADR 058) and the minimum of 10 cases, otherwise it is withheld. Each bucket must pass the cell rule with secondary suppression, otherwise its numbers are hidden. Administrators see every figure. |

- The denominator of a share is all cases of the result, including hidden buckets and "not documented".
- The rest of a ranking is judged as one cell, after its values are added up. A hidden row of a ranking keeps its place and
  its name. A `Shared` ranking therefore must not use names that point to a hospital.
- A statistic without observations has no values. A statistic with one observation has only its median.
- A result that breaks the contract is refused with an exception that names the widget and the problem, also for
  administrators: a result of another form, a hospital outside the scope, a negative count, a bucket that is not
  declared and has no name in the ranking, buckets
  that do not add up to the cases per hospital, or missing counts in all assignments with `Shared`.
- The core cannot check whether the counts themselves are correct. The tests of the plugin have to secure that.

The overview shows the widgets of each plugin in a section of their own, between "Patients and care" and the top lists:

- Every plugin has one lazy frame (`/statistics/overview/widgets/{pluginKey}`). The page itself calculates no widget. The
  heading, the display name of the plugin, comes with the frame, so a plugin without data leaves no empty section.
- `OfferedWidgets` decides for the page and for the frame which widgets a viewer gets. `OwnHospitals` needs the scope "My
  hospitals" or one hospital and the permission for the plugin at every hospital of it. `Shared` needs a scope with
  hospitals. A request without an allowed widget gets 403, an unknown plugin key 404.
- The widgets do not know the filter drawer. While it is active, the overview leaves them out. It also leaves them out
  when the comparison rule withholds the figures of the page, and when the selection has no allocations.
- The core renders the card, its title and the number of cases ("n = 1,240 from 1 of 3 hospitals"). A ranking and a
  grouped statistic show no number of cases, like the top lists and box plots of the application, and a KPI card shows
  only its value, unit and quartiles. A withheld result, a result without cases and an error have a text of the core.
  An error is logged with the key of the widget and does not affect the other cards.
- The template of a widget renders only the body of the card. It receives `widget` (`StatisticsWidget`) and `result`:

| Form | Fields of `result` |
|---|---|
| `Distribution`, `Ranking` | `rows` (each with `key`, `label`, `rank`, `cases`, `share` in percent, `hidden`), `cases`, `hospitals` |
| `GroupedStatistic` | `groups` (each with `key`, `label`, `statistic`, `hidden`), `observations`, `hospitals`; a `statistic` has `median`, `q1`, `q3`, `percentiles`, `observations`, `hospitals` |

- The numbers of a hidden row or group are null, and the template must show it without a number. The core adds the notice
  about hidden values below the body. The row "Other" has no `key`. A template may
  leave out the rows without a rank.
- Rankings stand on the right, and their body has no padding, so that a table reaches the edge of the card. The other cards on the left. A grouped statistic takes the full width.

## Encounter schema bundles

**Scope:** plugin API

**Marker:** `EncounterPluginBundleInterface` (`src/Encounter/Contract/Plugin/`), which extends `PluginBundleInterface`

**Consumers:** `PluginRouteLoader` through the general marker; `EncounterHospitalDataRemoverCheck` checks in
`app:plugin:status --strict` that every encounter plugin removes its data of a hospital (#2893). `TimestampMigrationComparator` (`src/Shared/Infrastructure/Doctrine/`,
registered in `doctrine_migrations.yaml`) orders the migrations of every bundle with the core ones.

**Implementations:** `EdVisitBundle` (`plugins/ed-visit/`, schema `ed_visit`, #1300); in the `test` environment
`InpatientStayTestBundle` (`tests/Fixtures/Plugin/InpatientStay/`, schemas `inpatient_stay`, #1274, and `test_visit`,
#2714)

How a Composer-installed bundle contributes an encounter schema without changes to the application
([ADR 037](decisions/037-encounter-case-hub-and-schema-plugins.md)); enabling it in `config/bundles.php` and running
the migrations is all a deployment needs:

- An `AbstractBundle` that implements `EncounterPluginBundleInterface`. `prependExtension()` adds its Doctrine
  mapping and its own migrations path (the application keeps its path `DoctrineMigrations` first, so a diff without
  `--namespace` still goes to `migrations/`, #1725, #2895), and, with assets, its AssetMapper path and Stimulus controller path (the
  application lists its own in `config/packages/stimulus.yaml`, so both apply); `loadExtension()` loads its services (autowired and autoconfigured, so the tags of
  the contract interfaces apply).
- `config/routes.php` of the bundle, imported by `PluginRouteLoader` for every enabled plugin bundle.
  Name pages under Explore `app_explore_…`.
- Templates in `templates/` (namespace `@<Bundle>` without the `Bundle` suffix) and translations in
  `translations/` (own domain named after the bundle without the `Bundle` suffix, EN and DE), registered by Symfony.
  General labels and the labels of core data come from the domains of the application, not as copies; the plugin
  checks in a test that every key it names exists in EN and DE.
- Migrations named `Version<YYYYMMDDHHMMSS>`, ordered by timestamp with the core ones; record tables reference
  `encounter` with ON DELETE RESTRICT and their import with ON DELETE CASCADE.
- From the application above all `App\Encounter\Contract\…`: schema (`EncounterDimensionInterface`), handler
  (`EncounterSchemaHandlerInterface`), assignment (`EncounterAssignmentsInterface`), access for its pages
  (`EncounterAccessInterface`: `canViewCases()`, `hospitalsWithViewCases()`), record sections, the course and
  Explore tiles (`Display`), the key rules of its dimension (`EncounterKeyRules`) and its part of the data
  preparation tool (`DataPrep`, [contributions](#encounter-data-preparation-contributions)). Besides that (ADR 037 amendment, #1300): the `Encounter` entity, `EncounterAttribute`,
  the enums `EncounterGrantAction` and `Gender`,
  `EncounterAccessGrantRepositoryInterface`, `DepartmentCatalogInterface`, `EncountersImported`; the entities and
  enums of Allocation, Import and User, `UserRole`, `ImportCompleted`, `ImportDataRemoverInterface`,
  `ImportRerunParticipantInterface`, `ImportDetailSectionProviderInterface` with `ImportDetailSection`,
  `AllocationIdentityKey` (ADR 050); and the
  extension points for navigation, tools, DataTable and audit (Shared), Explore and My Hospitals (Allocation),
  `DayRange` for the `--from`/`--to`/`--days` options of console commands (#953), `HospitalLookupInterface`, the [Statistics page API](#statistics-pages), and for synthetic data (dev, test and
  demo only) a fixture API: `FixtureHospitals`, `PatternAllocationFixture`, `FixtureVolumeResolver`,
  `ImportBatchPlanner`, `RandomStreams`, [`FixturePurgeParticipantInterface`](#fixture-purge-participants),
  [`SampleDataGenerated`](#sample-data-of-plugins),
  `EncounterAccessGrant`, `EncounterImport`, `ImportDataCoverage`. A bundle loads its fixture services only in the
  environments with the fixtures bundle, as `EdVisitBundle` does with `config/services_fixtures.php`.
  The exact list is `App\Plugin\Contract\PluginApiSurface`, described in [plugin-api.md](plugin-api.md#hooks);
  `PluginBoundaryTest` checks the plugins against it and fails CI, and it also checks that `src/` names no plugin.
  Deptrac reports the same rule (layers `Encounter_PluginApi`, `Encounter_Plugin`), and `DeptracPluginApiTest` keeps
  it equal to the class.
- A message class that moves into a plugin after a release keeps its old name as an alias in the plugin until no
  transport holds it any more (PHP-serialized messages name their class).

## Encounter schema handlers

**Scope:** plugin API

**Tag:** `encounter.schema_handler`

**Interface:** `EncounterSchemaHandlerInterface` (`src/Encounter/Contract/Import/`)

**Registry:** `EncounterSchemaHandlerRegistry` (by schema name); consumers `EncounterFileImporter`,
`EncounterImportDataRemover` and the upload form (`EncounterImportTypeExtension`)

**Implementations:** `EdVisitSchemaHandler` of the ED visit plugin (`ed_visit`); in the `test` environment the test bundle's `InpatientStayHandler` and `TestVisitHandler` (creates
encounters, #2714) and the probe schema `probe`
(`tests/Support/Encounter/Probe/`, `config/services/encounter_probe_test.yaml`, only the import seam)

Processes the rows of one schema inside the shared encounter import workflow
([ADR 037](decisions/037-encounter-case-hub-and-schema-plugins.md)). The core reads the file, validates
manifest and header against the schema's field contract, checks key generation and key check value,
records rejects, counts, coverage and file rejections, and owns the transaction. The handler:

- `mapRow()` maps one row to an `EncounterRecordRow` (`coverageAt()` for the data coverage), a
  rejected row (`RowError` with an `EncounterRowError` code, never the cell value) or a skipped row
  (`RowMappingResult`);
- `write()` writes the valid rows of the file inside the core's commit and returns a `SchemaWriteResult`
  (inserted records; valid rows not inserted count as duplicates; `insertedDays` for matching after the
  commit);
- `removeForImport()` removes the records an import created (deletion, cleanup before a reprocess);
- `createsEncounters()` tells whether the schema creates encounters (`ed_visit`) or attaches records to
  existing ones; the deletion after an encounter key change deletes imports of attaching schemas first.

A handler reports the records it flagged as possible duplicates as a count
(`SchemaWriteResult::$suspectedDuplicates`, `ed_visit`, ADR 029); the import detail page shows only that count
(#1622).

A schema can be uploaded only when it has a field contract and a handler; without any such schema the
encounter import type is not offered. A file whose schema has no handler (for example after its bundle
was removed) is rejected as `schema_unsupported`. Plugins only use the types under
`src/Encounter/Contract/` (Deptrac layer `Encounter_Contract`).

## Tools

**Scope:** plugin API

**Tag:** `shared.tool`

**Interface:** `ToolProviderInterface` (`src/Shared/Application/Navigation/Tool/`)

**Registry:** `ToolRegistry`; consumers the Tools landing page `GET /tools` (`@Shared/tools/index.html.twig`),
the main navigation entry (`SharedNavigationProvider`), the Tools section of the sitemap and the "Related tools" box
on the entry pages of the encounter tools (`relatedTools()`, `@Shared/tools/_related_tools.html.twig`, #1402)

**Implementations:** `IndicationReviewToolProvider` (Allocation, indication matching review),
`AllocationExportToolProvider` (Allocation, export of the own hospitals' allocations, #1633),
`EncounterToolProvider` (ED visit plugin: match review, match validation, plausibility table; beta),
`AssignmentConflictToolProvider` and `DataPrepToolProvider` (Encounter: assignment conflicts, data preparation tool;
beta); in the `test` environment `InpatientStayTools` of the test bundle (#2891)

Lets a context add an interactive workflow (review, validation, data preparation) to the Tools section
without a dependency from `Shared` on it ([ADR 031](decisions/031-tools-section-and-tool-registry.md)).
A `Tool` names its title and description keys with their translation domain, the route, a Tabler icon,
a `ToolCategory`, an optional beta flag and its topics (`ToolTopic`, #1201: badges on the card and the topic
filter `/tools?topic=`; choose from the enum, a new topic is a change in `Shared`). Tool keys are unique. The landing page lists the categories
in the order of `ToolCategory` and the tools inside a category alphabetically by their translated title in
the current locale (`\Collator`). Providers check access themselves and return no tool for users who may
not open it; the main navigation asks the providers (`ToolRegistry::hasTools()`) on every page, so decide
from roles and voters without database queries. Exception: the allocation export asks `ExportVoter`, which
reads the user's hospitals with the export permission, as the former Export entry of the header did (#1633).
Routes of a tool are named `app_tools_*` and live under `/tools/…`, so the area prefix `app_tools` of the
Tools entry marks it as active.
Path `access_control` on `/tools` only requires `ROLE_USER`; every tool route needs its own guard
(`#[IsGranted]` or a voter) for anything stricter.

## My requests

**Scope:** internal

**Tag:** `shared.my_requests`

**Interface:** `MyRequestsProviderInterface` (`src/Shared/Application/MyRequests/`)

**Consumer:** `MyRequestsController` (`GET /requests`, `@Shared/my_requests/index.html.twig`), linked from the user menu

**Implementations:** `HospitalAssignmentMyRequestsProvider` (Allocation, hospital assignment requests),
`DataRequestMyRequestsProvider` (Research, data extract requests, #1635)

Lets a context list the requests the signed-in participant made there on one "My requests" page without a
dependency from `Shared` on it. A provider returns one `MyRequestsSection` (title key and domain, icon, weight for
the order, optional routes for a new request and an overview) with `MyRequestEntry` rows (title as entered,
translated status, badge variant, date, link). It reads the current user itself and returns null when the user
may not make that kind of request. The page is the only caller, so providers may query the database. Actions such
as withdrawing stay on the context's own pages.

## Navigation tree

**Scope:** plugin API

**Tag:** `shared.navigation`

**Interface:** `NavigationProviderInterface` (`src/Shared/Application/Navigation/Menu/`)

**Builder:** `NavigationBuilder`; consumers: the top navbar (`<twig:Navigation:Primary />` in
`@Shared/_embeds/header.html.twig`), the footer (`<twig:Navigation:Footer />` in
`@Shared/_includes/footer.html.twig`) and the sidebars of Statistics and Explore
(`<twig:Navigation:Sidebar menu="statistics|explore" />` in the `header_after` block of every page of the
area; [ADR 035](decisions/035-navigation-tree-and-contextual-sidebar.md)), the HTML sitemap
(`SitemapProvider`, `/sitemap`, see below) and parts of the back office menu (`ContributedAdminMenu`, see below)

**Implementations:** `SharedNavigationProvider` (Shared: primary group, Tools; footer columns `project`,
`help`, `legal`, `more` with sitemap and cookie settings), `AllocationNavigationProvider` (Explore;
the explore sidebar with its groups, glossary routes from `CatalogGlossaryEntryRegistry`),
`UserNavigationProvider` (Users in the explore group `Menu::EXPLORE_GROUP_ORGANISATION`),
`EncounterNavigationProvider` of the ED visit plugin (ED visits in the explore group `Menu::EXPLORE_GROUP_CASES`,
beta role, #1178; encounter analytics in the statistics group `Menu::STATISTICS_GROUP_CLINICAL`, #1300),
`StatisticsNavigationProvider` (Statistics entry and the statistics sidebar with its groups; Insights
dimensions from `InsightDimensionRegistry`), `ImportNavigationProvider` (Import), `ContentNavigationProvider`
(Blog and CMS header pages; footer: CMS pages, blog, activity), `AdminNavigationProvider` (the groups of the back
office menu), `EncounterAdminNavigation` (the encounter list in the back office, #2698)

Lets a context add groups and entries to the named menus of `Menu` (`primary`, `footer`, `statistics`,
`explore`, `admin`) without a dependency from `Shared` on it. A provider returns `NavGroup`s and `NavItem`s per menu:

- The context that owns a menu defines its groups (`NavGroup`: id, optional label, weight, optional icon);
  other contexts attach items to a group by its id. Top-level items name a group as `parentId`, nested
  items name another item; an unknown parent, a parent cycle or a duplicate id makes the builder throw.
- A `NavItem` with a route, or with a ready `url` (CMS pages; label as `LiteralLabel`), is a link; one
  without both groups its children and is shown only while one of them is visible. URL entries never
  become active. Access is the item's `grantedAttribute` (checked with `is_granted`); a hidden item hides
  its children. Providers run on every page with a navigation, so they must not query the database.
- Order on every level: `weight` ascending (default 0, negative moves up, steps of ten), then the
  translated label in the current locale (`\Collator`), then the id.
- Active entry: the current route name equals the item's `route` or one of its `detailRoutes`, and every
  parameter of the item's `routeParameters` that the current route also has carries the same value (the
  Insights dimensions share one route); there is no prefix matching. The builder marks the path from the group down to that entry. In the primary menu,
  when no own entry matches: a route of a sidebar menu, then the sidebar menu of the page (`$area`), marks
  that menu's primary entry (`Menu::primaryEntryId()`); then the entry with the longest `areaRoutePrefix`
  the route starts with. Primary entries attach to `Menu::PRIMARY_GROUP` and use weights in steps of ten
  (Explore 10, Statistics 20, Import 30, Tools 50, Blog 60, CMS pages from 70; 40 was Export until #1633).
- A route name may mark at most one entry per menu, and area prefixes must not overlap:
  `AssertsUniqueNavigationRoutes` (`tests/Shared/Support/`) checks both; `PrimaryNavigationTest` runs it
  with all real providers.
- Sidebar links carry the query parameters of `Menu::carriedQueryKeys()` (statistics: scope and period
  with their dependent parameters); links between the children of an item with `sharedFilterState` (the
  parts of one analysis, for example Closures) keep the whole query except `comparison_*` and `page`.
- Badges (`NavBadge`) take a translatable label and a `NavBadgeColor` (Tabler colour names, rendered as
  `badge bg-{colour}-lt`; default `azure`).
- The HTML sitemap (`SitemapProvider`, #1247) has no route list of its own. It builds the menus for the
  current user without a current route and arranges them as tiles: one per primary entry in its order
  (Statistics and Explore with their sidebar groups and nested entries, Tools with the tools of
  `ToolRegistry` by category, the other areas as plain links), one per footer column, and the published CMS
  pages that no menu links to (`NavigationPageLinksProviderInterface::visiblePublishedPageTree()`). Links
  carry no query parameters. Every URL is listed once, in that order; a later entry with a listed URL keeps
  only its children. A new entry in a provider therefore appears in the sitemap without further changes.
  Pages outside the menus (account and settings, My hospitals, login, registration, password reset, the
  administration) are deliberately not listed: the header and the user menu reach them.
- Merging and visibility are in `NavigationContributions`, the order in `NavigationOrder`; the builder
  uses both and says in `NavigationMenu::$activeRule` which rule chose the active entry
  (`NavigationActiveRule`).
- The HTTP error pages read no database (#1684), so they cannot build a menu. Normal pages keep a copy of
  the rendered primary and footer menus in `cache.app` (`NavigationSnapshotExtension`, per language, built
  as for a visitor who is not signed in, renewed at most once an hour); the error pages show that copy, or no
  links when there is none (after `cache:clear`). A change to a menu reaches the error pages within an hour.

- The back office (`Menu::Admin`, #2698) is an EasyAdmin menu; `DashboardController` keeps its own entries and
  takes two places from the navigation tree through `ContributedAdminMenu`. The submenu "Encounter data"
  (`Menu::ADMIN_GROUP_ENCOUNTER_DATA`, #2719) sits in the section "Data", below the submenu "Data" and above
  "Imports". It lists the encounter list first (weight -100), then the MTS diagrams and indicators of the ED visit
  plugin (weight -50, from the plugin's `EncounterNavigationProvider`), then the entries of other contexts and encounter schema plugins in alphabetical order.
  It is left out while it has no visible entry. All entries are flat links, because EasyAdmin renders two levels: an
  item with children adds its own link, if it has a route, and then the links of its children. Links in
  `Menu::ADMIN_GROUP_DATA` are added at the end of the "Data" submenu. Icons of this menu are Font Awesome classes
  (`fas fa-…`), as in the rest of the back office. The whole back office needs `ROLE_ADMIN`; an entry can ask for more
  with its `grantedAttribute`.

**Debugging:** **Admin → System → Configuration → Navigation tree** (`/admin/operations/navigation`, `ROLE_ADMIN`, #1237)
shows every group and entry of every menu with its provider, label source, route data, permission and
visibility (with the reason a hidden entry is hidden), the problems the builder would throw for as warnings,
duplicate route claims, overlapping area prefixes, route names the router does not know, and the GET routes
of an area that no entry claims. A route check shows the active path and rule per menu, and permissions can
be evaluated for another user. The page reads through `NavigationInspector`
(`src/Shared/Application/Navigation/Menu/Inspection/`). It takes the route names and their methods from
`RouteMethodCatalog`, which caches them in `var/cache/<env>/navigation/` like the router caches itself: with debug
the list is rebuilt when a routing resource changes, without debug it stays until the cache is cleared, which every
deploy does (#1343).

## My Hospitals actions

**Scope:** plugin API

**Tag:** `allocation.my_hospital_action`

**Interface:** `MyHospitalActionProviderInterface` (`src/Allocation/Application/Hospital/MyHospitals/Action/`)

**Registry:** `MyHospitalActionRegistry`, called once by `ListOwnedHospitalsController` with the ids of all listed
hospitals; `_my_hospitals_card.html.twig` renders the actions between *View statistics* and *View imports*

**Implementations:** `EncounterMyHospitalActionProvider` ("Encounter data", link to the encounter analysis, #1128; "ED visits", link to the visit list, #1178); in the `test` environment `InpatientStayHospitalActions` of the test bundle (#2891)

Lets other contexts add a quick action per hospital to the My Hospitals cards without a dependency from
`Allocation` on them. Providers receive all hospital ids of the page at once, check access themselves and
return actions only where the user may open the target, with a constant number of queries per page.
Details: [my-hospitals.md](../04-features/allocation/my-hospitals.md#page).

## Explore detail pages: open by ID

**Scope:** internal

**Not a registry:** an attribute on the controller method (#1354).

**Attribute:** `App\Shared\UI\Http\Routing\OpensById(entity)`

**Consumer:** `OpenObjectByIdController` (`/explore/{type}/{id}`, `app_explore_object_by_id`) through `OpensByIdTargets` (both in `src/Shared/UI/Http/Controller/`)

**Implementations:** the Explore detail pages of allocation, assignment, department, dispatch area, hospital, indication, indication group, infection, MCI case, occasion, secondary transport, speciality, state and user.

Administrators can open these pages by the internal numeric ID, for example `/explore/hospital/40`, and are redirected (302) to the canonical URL. A detail route takes part when its controller method has `#[OpensById(Entity::class)]` and its path is `/explore/{type}/{parameter}` with exactly one variable. The controller loads the entity by ID and fills the variable from the entity property of the same name (`publicId`, `username`). New detail pages only need the attribute and `<twig:AdminObjectId>` in the header ([Twig components](../03-development/twig-components.md#adminobjectid)); `OpenObjectByIdControllerTest` lists the expected pages. Who may use it: [permission model](permission-model.md#explore-visibility).

`OpensByIdTargets` reads the routes once and keeps the type map in the config cache file `opens_by_id_targets.php` in the cache directory, because loading the route collection on every request is slow (#1601). Like the compiled router, the file is rebuilt in debug mode when a route resource changes, for example when a controller gains or loses the attribute. In prod it is rebuilt after `cache:clear`.

## Reaction targets

**Scope:** internal

**Tag:** `app.content.reaction_target` (set by `#[AutoconfigureTag]` on the interface)

**Interface:** `ReactionTargetProviderInterface` (`src/Content/Application/Contract/`)

**Registry:** `ReactionTargetRegistry`

**Implementations:** `PostReactionTarget`, `CommentReactionTarget`, `ActivityReactionTarget` (`src/Content/Infrastructure/Reaction/`)

A kind of content that can receive reactions (#467). The provider says which ids a viewer may see (reactions follow
the visibility of their target) and which ids still exist (for the daily cleanup). A new target, for example help
articles, needs a case in `ReactionTargetType`, a provider and the reaction placeholder in its template; the
`reaction` table stays as it is. Its `notificationTarget()` names the owner and link for reaction notifications. Details: [reactions.md](../04-features/content/reactions.md).

## Related documentation

- [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md)
- [../04-features/statistics/analysis-explorer.md](../04-features/statistics/analysis-explorer.md)
- [../04-features/notification/README.md](../04-features/notification/README.md)
