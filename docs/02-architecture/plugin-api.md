# Plugin API

The plugin API is everything of the application a plugin may use. This page lists it, says what is not part of it,
how a plugin connects to the application and how the API changes. [Write a plugin](../03-development/write-a-plugin.md)
walks through the steps for a new plugin. The reasons are in
[ADR 057](decisions/057-plugins-as-separate-packages.md#plugin-api); how each hook works is in
[extension-points.md](extension-points.md).

The source of the lists on this page is the class `App\Plugin\Contract\PluginApiSurface`. The architecture tests
check the plugins against that class (`PluginBoundaryTest`, `PluginIntegrationSurfaceTest`) and check that
`deptrac.yaml` allows the same parts (`DeptracPluginApiTest`). A plugin that uses something of the application that
is not listed fails these tests. Change the class and this page together ([Change the API](#change-the-api)).

## Version

The plugin API has its own version, independent of the application version and of the plugin versions:
`Kernel::PLUGIN_API_VERSION` and the virtual package `nplhse/cois-plugin-api` in `provide` of `composer.json`
(see [Plugin API version](extension-points.md#plugin-api-version)). The version follows Semantic Versioning:

- An incompatible change of a part on this page raises the major version, for example a removed or renamed class,
  method, template, Twig component property, route or parameter, or a changed meaning.
- A compatible addition raises the minor version, for example a new hook, a new entry on a list or a new optional
  property of a Twig component.
- A fix that changes no part of the API raises the patch version, if it is relevant for plugins at all.

A plugin also depends on the application, which has its own version: `Kernel::APP_VERSION` and `version` in
`composer.json` of the application package `nplhse/collaborative-ivena-statistics` (ADR 057, #2884). Both name the
same version; `composer.json` writes it without the `v` and with three numbers and an optional pre-release `-alpha`,
`-beta` or `-rc`, for example `0.5.0-beta`. `PluginApiCheckTest` checks both rules.

## Connect a plugin

1. The plugin is a Composer package that requires `nplhse/cois-plugin-api` with the range it supports, for example
   `"nplhse/cois-plugin-api": "^1.0"`. Every package with this requirement counts as a plugin. If the requirement is missing, nothing checks
   the compatibility, and `app:plugin:status --strict` fails (#3278). It also requires the
   application versions it works with, for example `"nplhse/collaborative-ivena-statistics": "~0.5.0"`. Composer
   refuses a combination outside one of the two ranges.
2. It ships a Symfony bundle that implements `App\Plugin\Contract\PluginBundleInterface`, or
   `App\Encounter\Contract\Plugin\EncounterPluginBundleInterface` for an encounter schema
   ([Plugin bundles](extension-points.md#plugin-bundles)). The bundle declares its [plugin key](#plugin-key).
3. The bundle is registered in `config/bundles.php`. Its `config/routes.php` is imported through the route type
   `plugins`. Every controller of the plugin checks access with `#[IsGranted]` on its class or method. The URL
   prefixes of `access_control` in the application do not count: a plugin route outside them would be public.
   The plugin tests who may open its pages itself; no test of the application checks it (#2907, #3103).
4. It implements the extension points it needs. What a plugin adds follows from these hooks; there is no plugin type.
5. When the container is built, `PluginApiCheck` stops the build if the plugin's range does not include the API
   version. The page "Plugins" and `app:plugin:status` show the result.

The [ED visit plugin](https://github.com/nplhse/cois-ed-visit) and the test bundle in `tests/Fixtures/Plugin/InpatientStay` are examples.

## Trust and obligations

A plugin has the same trust as the application. It runs in the application process with the application's database
connection, so it can read and change every table, including the user accounts, the audit log and the pseudonymised
clinical data. No check of the application limits this. Operators therefore install only plugins whose code they have
reviewed, and they review every update the same way ([Plugins](../05-operations/plugins.md)).

The rules on this page and the checks of the application keep a plugin to its own part of the data. They find
mistakes in a plugin. They do not stop a plugin that breaks the rules on purpose.

A plugin keeps these obligations (#2892):

- **Access.** Every controller checks access with `#[IsGranted]` ([Connect a plugin](#connect-a-plugin), #2907).
  Hospital data is checked with the voters and `HospitalPermissionAccess` of the application, encounter data with the
  plugin's own key (`EncounterGrantSubject`), as the [permission model](permission-model.md) describes.
- **Privacy of statistics.** Everything a plugin shows with aggregated numbers follows the comparison rule and the
  rules for small numbers of [ADR 059](decisions/059-plugin-contributions-to-statistics.md)
  ([Privacy of statistics](#privacy-of-statistics), #2843).
- **Removal of data.** The plugin takes part in the removal of hospital data and lists its tables with hospital or
  personal data, with every column that refers to user accounts ([Data tables](#data-tables),
  [Operations contract](#operations-contract); `app:plugin:status --strict` checks both, #2893, #2888). An encounter
  plugin does this with an `EncounterHospitalDataRemoverInterface`, any other plugin with a
  `HospitalDataRemovalParticipantInterface`; personal values of its own are cleared with an
  `AccountRemovalParticipantInterface` ([extension points](extension-points.md#hospital-data-removal-participants),
  #2894).
- **Core tables.** The plugin reads core tables only in its query classes and writes them only through services of
  the application ([Not part of the API](#not-part-of-the-api), #2882).
- **Audit.** Changes of the plugin's own data are recorded in the audit log with the audit attributes of the
  application (`App\Shared\Infrastructure\Audit\Attribute\`), as for the application's own entities. `PluginAuditInterface` groups
  changes under a named action, acts in the name of a user and records rows written with SQL (#3265).

The security of a plugin page depends on the application in these places:

- The sign-in, the firewall, the roles (`UserRole`) and the voters of the application. Changes to the listed parts
  follow the [compatibility rules](#compatibility-rules).
- The URL prefixes of `access_control` in `config/packages/security.yaml` are not part of the API. A plugin does not
  rely on them, because a change of a prefix would change the access to its pages without a change in the plugin.

## Privacy of statistics

Who applies the privacy rules depends on where the numbers are shown:

| Where | Who applies the rules |
|---|---|
| Dimensions and measures of the Analysis Explorer | The application. It builds every query and checks the result before it is shown or exported; a plugin cannot skip this. |
| Pages of the plugin | The plugin. The application cannot check these pages: they are only as correct as the counts the plugin supplies. The tests and the review of the plugin secure them. |

A plugin page uses the rule classes of the application and does not write the thresholds itself:

- `App\Statistics\Application\CellSuppression\CellSuppressionViewer`: the viewer's own hospitals; null for
  administrators, who are exempt from the rules.
- `App\Statistics\Application\ComparisonPrivacyRule`: whether a result may be shown, from its cases per hospital
  (`isShown()`). `isShownWithRemainder()` also checks the remainder against all assignments (ADR 058).
- `App\Statistics\Application\CellSuppression\CellSuppression` with `CellSuppressionReason`: which cells are hidden.
- `App\Statistics\Application\ScopePrivacyPolicy`: the thresholds.

A page keeps to these points:

- It checks the comparison rule before it computes the result, and does not compute a withheld result.
- `isShown()` returns true for an empty list, because a result without cases discloses nothing. A page that has values
  but no cases per hospital withholds the result itself (fail closed).
- Values derived from a hidden cell, such as shares and medians, are hidden too.
- A page that only shows hospitals for which the viewer holds every required permission has nothing to hide. Encounter
  data is limited to such hospitals (policy `OwnHospitals`, ADR 059).

## Plugin key

Every plugin bundle declares a permanent key with the static method `PluginBundleInterface::pluginKey()`
(ADR 059, "Plugin keys are permanent and unique", added to the repository with #2889). The ED visit
plugin uses `ed_visit`, the test bundle `inpatient_stay`. Permissions per plugin, the plugin's statistics keys (prefix
`<key>.`) and saved analyses depend on the key.

- The key matches `^[a-z][a-z0-9_]{1,31}$`. `app`, `core` and `all` are reserved.
- No two registered bundles have the same key.
- A key never changes and is never used by another plugin.

The first two rules are checked when the container is built (`PluginKeyCheck`); a violation stops the build. For the
third, `app:plugin:status` records each key with the Composer package of its bundle when it sees the key for the first
time (table `plugin`). The record stays when the plugin is removed. A bundle whose key is recorded for another
package is a problem: `app:plugin:status --strict` fails, and the page "Plugins" marks the key. A bundle outside every
installed package, such as the test bundle, belongs to the application package.

## Display name

Every plugin bundle names itself for users with the static method `PluginBundleInterface::displayName()`, a message
in the plugin's own translation domain (#2845). The ED visit plugin is "ED visits (MTS)", the test bundle "Inpatient
stays (test)". The encounter grants and the plugin groups of the Analysis Explorer show this name for the plugin;
unlike the key it may change.

## Roles

A plugin whose pages need a role of their own declares it: the bundle also implements
`App\Plugin\Contract\PluginRolesInterface`, whose static method `roles()` returns a list of
`App\Plugin\Contract\PluginRole` (#2887). A plugin without roles does not implement the interface. The ED visit plugin
declares `ROLE_ENCOUNTER_CATALOG_REVIEWER`.

- The name matches `^ROLE_[A-Z][A-Z0-9_]*$`. It is no role of the application (`UserRole::ALL`) and no two plugins
  declare the same name. `PluginRolesPass` checks this when the container is built; a violation stops the build.
- The label is a message in the plugin's own translation domain. The user administration and the personal data
  overview show it.
- With `inheritedByAdmin: true`, `ROLE_ADMIN` inherits the role. The default is `false`: the role is assigned only.
- The user accounts store the role name, so a released name does not change.

The accounts keep the role when the plugin is removed, and it takes effect again when the plugin is installed again. A
role of a removed plugin is not visible in the user administration and cannot be removed there; saving the user keeps
it. The personal data overview shows its name. The application does not remember which plugin declared a role: a later
plugin that declares the same name gives the role to these accounts.

## Data tables

Every plugin bundle lists its tables with hospital or personal data with the static method
`PluginBundleInterface::dataTables()`, as `App\Plugin\Contract\PluginDataTable` (#2888). The application keeps the
list with the plugin key, so that it knows the plugin's data also after the plugin's code was removed. A plugin without
such tables returns an empty list.

- The list is in the order the tables are deleted: a table before its parent.
- A table has its own hospital column (`PluginDataTable::withHospital()`, by default `hospital_id`), or hangs on a
  parent by a foreign key with `ON DELETE CASCADE` (`PluginDataTable::onParent()`). The parent is a table of the plugin
  later in the list, or one of the core tables `import` and `encounter` (`PluginDataTable::CORE_PARENTS`), which the
  application removes for a hospital itself. A parent of the plugin has the key column `id`, by which the application
  joins it.
- The parent `encounter` is only for derived rows, such as a matching history. A table of clinical records refers to
  `encounter` with `ON DELETE RESTRICT` or no action: with a cascade, the cleanup of encounters without records would
  delete the records ([ADR 057](decisions/057-plugins-as-separate-packages.md), "Foreign keys and database objects on
  core tables").
- `personColumns` names the columns with a foreign key to `user` and a `PersonalDataKind` for each:
  `DataPreparationDecision` or `PluginEntry`. The personal data overview counts them per kind and shows the display name
  of the plugin (#1576, #3266). Both kinds say that the rows stay without the person's name when the account is removed.
- `auditedEntity` names the plugin's audited entity of the table, so that the application can empty the audit changes
  of removed rows (ADR 052, section 9).

Every deploy stores the list: `app:plugin:status` writes it with the plugin key (table `plugin`, column `data_tables`),
and the row of a removed plugin keeps its last list. `app:plugin:status --strict` checks the list against the database:
the tables and columns exist with the foreign keys the list names, a parent has the column `id`, and every table of the
plugin's entities that refers to `hospital`, `user`, `import` or `encounter` is listed.

The application uses the stored list for a plugin that was removed with its data kept: the removal of a hospital's data
deletes the hospital's rows of the listed tables in batches and empties their audit changes, and the personal data
overview counts the person columns ([hospital data removal](../05-operations/hospital-data-removal.md), #2888). An
installed plugin keeps removing its data itself.

## Extension contracts

The interfaces, classes and enums a plugin may use in its PHP code. [extension-points.md](extension-points.md)
describes the hooks among them. Beyond the PHP code, the extension contracts include the module format of the data
preparation tool: the JavaScript hooks a schema module registers (rule types, report lines, catalog summaries, local
map editors) and the texts from `messages()` ([Encounter data preparation contributions](extension-points.md#encounter-data-preparation-contributions)).
Of the global object `EncounterDataPrep`, the promised parts are `registerSchema()`, `helpers` and the hooks of a schema
module. `GENERIC_MODULE` in `src/Encounter/UI/DataPrep/js/data-prep-core.js` lists these hooks with their defaults. All
other exports of the object are internal.

### Hooks

The plugin API in the strict sense: the hooks a plugin uses to add itself to the application, and the parts it passes
through them ([extension-points.md](extension-points.md) describes how each hook works). Semantic Versioning of the
plugin API from 1.0.0 and the [compatibility rules](#compatibility-rules) apply. `PluginApiSurface::HOOKS`.

An entry that ends with `\` covers every class in that namespace.

- `App\Plugin\Contract\`
- `App\Encounter\Contract\`
- `App\Statistics\Contract\` – encounter fact sources for the Analysis Explorer, widgets for the statistics overview and
  the statistics policy (ADR 059)
- `App\Shared\Application\Navigation\Menu\NavigationProviderInterface`
- `App\Shared\Application\Navigation\Menu\Menu`
- `App\Shared\Application\Navigation\Menu\NavGroup`
- `App\Shared\Application\Navigation\Menu\NavItem`
- `App\Shared\Application\Navigation\Menu\NavBadge`
- `App\Shared\Application\Navigation\Menu\NavBadgeColor`
- `App\Shared\Application\Navigation\Tool\ToolProviderInterface`
- `App\Shared\Application\Navigation\Tool\Tool`
- `App\Shared\Application\Navigation\Tool\ToolCategory`
- `App\Shared\Application\Navigation\Tool\ToolTopic`
- `App\Allocation\Application\Explore\Overview\ExploreEntryProviderInterface`
- `App\Allocation\Application\Explore\Overview\ExploreEntry`
- `App\Allocation\Application\Explore\Overview\ExploreGroup`
- `App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntryProviderInterface`
- `App\Allocation\Application\Explore\Catalog\CatalogGlossaryEntry`
- `App\Allocation\Application\Explore\DataCatalog\DataCatalogContributorInterface`
- `App\Allocation\Application\Explore\DataCatalog\DataObjectDefinition`
- `App\Allocation\Application\Explore\DataCatalog\VariableGroupDefinition`
- `App\Allocation\Application\Explore\DataCatalog\VariableDefinition`
- `App\Allocation\Application\Explore\DataCatalog\GlossaryReference`
- `App\Allocation\Application\Explore\DataCatalog\CodeLabels`
- `App\Allocation\Application\DTO\DataCatalog\ValueRange`
- `App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalActionProviderInterface`
- `App\Allocation\Application\Hospital\MyHospitals\Action\MyHospitalAction`
- `App\Import\Application\Contracts\ImportDataRemoverInterface`
- `App\Import\Application\Contracts\ImportRerunParticipantInterface`
- `App\Import\Application\Contracts\ImportDetailSectionProviderInterface`
- `App\Import\Application\DTO\ImportDetailSection`
- `App\Shared\Application\DataTable\DataTablePreferenceDefinitionInterface`
- `App\Shared\Application\DataTable\DataTablePreferenceSchema`
- `App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface`
- `App\Shared\Application\AccountRemoval\AccountRemovalParticipantInterface`
- `App\Shared\Application\AccountRemoval\RemovedAccount`
- `App\Shared\Application\Audit\PluginAuditInterface`
- `App\Shared\Infrastructure\Audit\Attribute\`

### Application

What a plugin may use without adding itself: entities, enums, events and services of the application. The
application promise of [ADR 057](decisions/057-plugins-as-separate-packages.md) applies from application 1.0, not the
plugin API version. `PluginApiSurface::APPLICATION`.

The rule: a plugin may use the layers `Domain` and `Application` of Allocation, Import and Statistics, and every layer
of Shared. Statistics adds the classes of its page API in `UI`. Two contexts are released only in part:

- **Encounter**: only the classes listed below. Keys, assignments and grants change only through the core (ADR 028,
  ADR 029); the hooks of the encounter pages are in `App\Encounter\Contract\` above.
- **User**: only `User` and `UserRole`. The rest of the context is sign-in and security.

Other contexts are not released. A class marked `@internal` is not part of the API, also in a released layer.
The same applies to the classes in `PluginApiSurface::EXCLUDED_CLASSES`: `AuditContext`, `AuditEntry` and `PluginAudit` in
`App\Shared\Infrastructure\Audit\`. Plugins use `PluginAuditInterface` instead (#3265).

- `App\Allocation\Domain\`
- `App\Allocation\Application\`
- `App\Import\Domain\`
- `App\Import\Application\`
- `App\Statistics\Domain\`
- `App\Statistics\Application\`
- `App\Statistics\UI\Http\Controller\AnalysisContextScopeMode`
- `App\Statistics\UI\Http\Controller\AnalysisContextViewModelFactory`
- `App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory`
- `App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver`
- `App\Shared\Domain\`
- `App\Shared\Application\`
- `App\Shared\Infrastructure\`
- `App\Shared\UI\`
- `App\Encounter\Domain\Entity\Encounter`
- `App\Encounter\Domain\Entity\EncounterAccessGrant`
- `App\Encounter\Domain\Entity\EncounterImport`
- `App\Encounter\Application\Security\EncounterAttribute`
- `App\Encounter\Application\Security\EncounterGrantSubject`
- `App\Encounter\Domain\Enum\EncounterGrantAction`
- `App\Encounter\Domain\Enum\Gender`
- `App\Encounter\Application\Contract\DepartmentCatalogInterface`
- `App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface`
- `App\Encounter\Application\Event\EncountersImported`
- `App\User\Domain\Entity\User`
- `App\User\Domain\Security\UserRole`

### Fixture API

Classes for a plugin's synthetic data (dev, test and demo only, #1300). Experimental: listed so that a plugin may use
them, without a compatibility promise. `PluginApiSurface::FIXTURES`.

- `App\DataFixtures\Allocation\FixtureHospitals`
- `App\DataFixtures\Allocation\PatternAllocationFixture`
- `App\DataFixtures\FixtureVolumeResolver`
- `App\DataFixtures\Generator\Application\ImportBatchPlanner`
- `App\DataFixtures\Generator\Infrastructure\Random\RandomStreams`
- `App\DataFixtures\Purger\FixturePurgeParticipantInterface`
- `App\DataFixtures\SampleData\Application\Event\SampleDataGenerated`

### Test support

What a plugin's tests may use of the application besides the lists above (#2897). Experimental, like the fixture
API: listed so that the plugin's tests may use it, without a compatibility promise. `PluginApiSurface::TEST_SUPPORT`.

The plugin's tests run in a checkout of the application ([ADR 057](decisions/057-plugins-as-separate-packages.md),
"Versions, CI and release order"), so these classes are there. A change of the application can break them; the plugin
CI against `develop` shows it first. `PluginBoundaryTest` checks that the plugin's tests import only the plugin API, the
fixture API, this list and the test bundles under `tests/Fixtures/Plugin`.

- `App\Allocation\Infrastructure\Factory\` – the Foundry factories of Allocation
- `App\User\Domain\Factory\UserFactory`
- `App\Shared\Infrastructure\Audit\Entity\AuditEntry`
- `App\Tests\Support\DataFixtures\LoadsFixtureGroups`
- `App\Tests\Support\Encounter\` – encounter fixtures, file builders and the import runner
- `App\Tests\Support\Foundry\DatabaseKernelTestCase`
- `App\Tests\Support\Statistics\PluginAnalysisSupport` – counts allocations by the dimensions of a fact source, checks
  who may open a saved analysis
- `App\Tests\Support\Translation\AssertsNoMissingTranslations`
- Core classes the plugin's integration tests check: `EncounterCleanupInterface`,
  `EncounterKeyChangeSummaryReaderInterface`, `EncounterRecordCountRegistry`, `EncounterSchemaHandlerRegistry`,
  `EncounterKeyState`, `EncounterHospitalDataRemovalParticipant`, `DataPrepToolRenderer` and
  `UnassignEncounterController` (all in `App\Encounter\`).

A new use is added to the list first.

## Integration surface

What a plugin may use in its templates and controllers. A plugin's own templates, components, routes and parameters
are not affected by these lists.

No test reliably finds a listed template, Twig function, parameter or route that was renamed or removed. Before you
rename, move or remove one of these parts, or a block, variable or required route parameter of it, look at the lists
below. If it is listed, the change is incompatible ([Compatibility rules](#compatibility-rules)).

### Templates

A `*` stands for any part of the path.

- `@Shared/_layout_*.html.twig` – page layouts
- `@Shared/_embeds/*`
- `@Shared/_macros/*`
- `@Shared/components/*` – templates of the Shared Twig components and the DataTable parts
- `@Shared/tools/*` – parts of a tool page
- `@Statistics/_header_*.html.twig` – header parts of a statistics page
- `@Allocation/glossary/_catalog_usages.html.twig`

### Twig components

Every Twig component of the Shared context (`src/Shared/UI/Twig/Components`, for example `Card`, `KpiCard`,
`DataTable`, `Navigation:Sidebar`) is part of the API, except those in
`PluginApiSurface::EXCLUDED_COMPONENTS` and their templates: `ChoiceSwitch` (#3164), `Navigation:Primary`,
`Navigation:Footer`, `LocaleSwitcher` and `AdminObjectId` (#3269). A plugin page gets the navigation, the footer and the
locale switcher from the page layout. Components of other contexts are not part of the API; a component that becomes
part of it gets a list in `PluginApiSurface` and here.

### Twig functions and filters

Functions and filters of the application. Those of Symfony, Twig and the Symfony UX packages are not affected.

- `data_table_view_query`
- `explore_entity_link`
- `format_share`
- `help_breadcrumbs`
- `user_display_name`

### Routes

- `app_data_table_preferences_save`
- `app_explore_allocation_show`
- `app_explore_index`
- `app_help_glossary_index`
- `app_stats_dashboard`
- `app_tools_data_prep`
- `app_tools_data_prep_local_map`
- `app_tools_index`

### Container parameters

Parameters of the application. Those of Symfony (`kernel.*`) are not affected.

- `app.version`
- `app.encounter.data_prep.version`

### Texts

A plugin brings its own texts in its own translation domain, named after the bundle (the ED visit plugin: `EdVisit`).
Texts the application has for itself, such as general labels and the labels of core data, it takes from the domains
of the application instead of copying them ([translations.md](../03-development/translations.md)). The keys of the
application a plugin translates are part of the API. The plugin's `TranslationKeysTest` checks that every literal key
exists in EN and DE.

### Navigation

The plugin adds its pages through the navigation tree ([Navigation tree](extension-points.md#navigation-tree)) and the
admin navigation groups (`Menu::ADMIN_GROUP_ENCOUNTER_DATA`, `Menu::ADMIN_GROUP_DATA`).

## Operations contract

What the application provides for running a plugin. The plugin CI checks it (`lint:container`, `asset-map:compile`,
migrations on an empty and on a migrated database, `app:plugin:status --strict`).

In return a plugin keeps these obligations. `app:plugin:status --strict` checks them in every installation after the
migrations, so a deploy stops when one is broken (#2893):

- An encounter plugin provides an `EncounterHospitalDataRemoverInterface`.
- Every column of a plugin table that refers to user accounts is a person column of the plugin's `dataTables()`.
- The plugin's `dataTables()` match the database ([Data tables](#data-tables)).

The plugin also makes sure that its route names are not used by the application or by another plugin. No check covers
this (#3103): of two routes with the same name, Symfony keeps the one loaded last.

- Registration of the plugin bundle in `config/bundles.php` and the import of its routes through the route type
  `plugins`.
- The Messenger transports of the application and their routing by `#[AsMessage]`, for example `async_priority_low`.
- In the test environment, the asynchronous transports of the application are `in-memory`, so a test never sends to a
  worker. A plugin that wants a message handled synchronously in its tests routes it to `sync` itself.
- Doctrine mapping and migrations through `prependExtension()`. A plugin adds only its own migrations path; the
  application keeps its path `DoctrineMigrations` first, so `doctrine:migrations:diff` without `--namespace` writes
  into `migrations/`. Migration class names never change.
- AssetMapper paths of the bundle, Stimulus controllers of the plugin, and these importmap entries of the
  application: `@hotwired/stimulus`, `app/lib/load-apexcharts`.
- The colours of the urgency ([domain colours](../03-development/domain-colours.md)), with the value of
  `AllocationUrgency` (1 to 3) as number: the classes `bg-urgency-1` (bar, legend dot), `badge-urgency-1` and
  `badge-urgency-1-lt` (solid and light badge), and the custom property `--app-urgency-1`. The names are fixed, the
  colour values are not.
- The colours of the gender: the classes `bg-gender-male`, `bg-gender-female` and `bg-gender-other` (bar, legend dot) and
  the custom properties `--app-gender-male`, `--app-gender-female` and `--app-gender-other`. The names are fixed, the
  colour values are not.
- The PHP, Symfony and PostgreSQL versions of [ADR 053](decisions/053-platform-support-policy.md).

## Not part of the API

- Classes, templates, Twig components of other contexts, functions, routes and parameters that are not on a list.
- Classes marked `@internal`, also in a released layer. `PluginBoundaryTest` fails when a plugin imports one.
- Texts of the application a plugin does not use.
- The test helpers in `tests/Support/` that are not on the [test support](#test-support) list.
- The database schema of the core, except as the application promise of
  [ADR 057](decisions/057-plugins-as-separate-packages.md) describes it. A plugin reads core tables with SQL only in its
  `Infrastructure` layer and writes them only through services of the application. Analytical reads belong in query
  classes (`Infrastructure/Query/`, ADR 009).
  Read-only entities describe the columns of the statistics projection, its materialized views and the closure
  analysis tables (`src/Statistics/Infrastructure/Entity/`, `src/Statistics/ClosureAnalytics/Infrastructure/Entity/`,
  #2867); the columns follow the application version.
- CSS classes of Tabler, and those of the application that are not on a list above. Plugin templates may use them, but
  an update of Tabler or of the application styles can change how they look. The application checks the plugin pages in
  the browser after such an update, as it does with its own pages.

## Compatibility rules

How to tell whether a change of a part on this page is compatible (minor version) or incompatible (major version).
Only the plugin API follows these rules; the rest of the application follows the application promise of
[ADR 057](decisions/057-plugins-as-separate-packages.md).

- **Implement or use.** A plugin implements some interfaces (the hooks) and only uses others. A new required method
  in an interface that plugins implement is incompatible. A new method in an interface or class that only the
  application implements is compatible.
- **New capabilities** come as a new optional interface or as a new optional property with a default, so that
  existing plugins keep working without a change.
- **Method signatures.** Removing or renaming a method or adding a required parameter is incompatible. Adding an
  optional parameter at the end is compatible in a method that only the application implements. Changing a parameter
  type or a return type is incompatible, except in a method that only the application implements: there a wider
  parameter type or a narrower return type is compatible.
- **Parameter names** of public methods and constructors are part of the API, because plugins may use named
  arguments. Renaming one is incompatible.
- **Enums.** A new case is compatible. A plugin therefore never matches an enum of the application exhaustively
  without a default branch. Removing or renaming a case, or changing its value, is incompatible.
- **Twig components.** A new optional property is compatible. Removing or renaming a property, making it required or
  changing its meaning is incompatible.
- **Templates.** A new block or variable is compatible. Removing or renaming a block or a variable a template passes
  to the blocks it offers is incompatible.
- **Tags and priorities.** The tag names of the hooks and the meaning of their priorities (which order a higher
  priority gives) are part of the API. A plugin relies on the order only through the priority it sets, not on the
  priorities of the application's own entries.
- **Routes.** Removing or renaming a listed route, or a required route parameter, is incompatible. A new optional
  query parameter is compatible.
- **Deprecation.** A part that will be removed gets `@deprecated` with the replacement and a call of
  `trigger_deprecation()` (`symfony/deprecation-contracts`), and an entry in the [changelog](#changelog). It is
  removed only in the next major version.

## Change the API

When a change touches a part on this page:

1. Decide whether it is incompatible (major), a compatible addition (minor) or neither.
2. Change `PluginApiSurface` and the lists on this page together, and add an entry to the [changelog](#changelog)
   below under "Unreleased", stating whether it is minor or major. The tests read the class, not this page, so
   nothing checks the page.
3. Write the signature snapshot again: `PLUGIN_API_SNAPSHOT_UPDATE=1 make test PATH_ARG=tests/Plugin/Unit/Architecture`.
   `PluginApiSnapshotTest` compares the signatures of the hooks and of the Shared Twig components with
   `tests/Plugin/Unit/Architecture/plugin-api.snapshot` and fails on every difference, also on an addition. The
   snapshot does not decide whether a change is compatible: the same added line can be minor (a method in a class
   only the application implements) or major (a method in an interface plugins implement). It sees the PHP types,
   not types from PHPDoc such as `list<NavItem>`, and not what a method does.
4. A new hook is used by the test bundle first, then by a plugin.

The version is raised once per release of the application, on the release branch: to the next major version if an
entry under "Unreleased" is major, otherwise to the next minor version, and not at all without entries. Raise
`Kernel::PLUGIN_API_VERSION` and `provide` in `composer.json` together; `PluginApiCheckTest` keeps both equal. The
changes of a release are the diff of the snapshot since the last release tag
(`git diff <tag> -- tests/Plugin/Unit/Architecture/plugin-api.snapshot`).

With v0.5.0-beta the plugin API is set to 1.0.0, and counting starts from there.

## Changelog

### Unreleased

- Event `SampleDataGenerated` in the fixture API (#2757): a plugin can listen to it and add its own
  [sample data](extension-points.md#sample-data-of-plugins) to the sample data of the application (minor).

### 1.0.0

The state of application 0.5.0-beta: the lists on this page as of that release. The entries below describe the changes
while the API was being built.

- `@Statistics/_header_scope_actions.html.twig` (#1403) also prints scope and period below the page title. A page that compares
  two sides switches the line off with the variable `statsHidePrintContext` (minor).
- `app:plugin:status --strict` fails for a registered plugin whose package does not require `nplhse/cois-plugin-api`
  (#3278), and the page "Plugins" marks it. The requirement itself is not new (minor).
- `DataTable` (#3296): the default text of an empty table is neutral and no longer mentions search and filters. A table with
  `emptyTitle` and without `emptyDescription` shows no description (minor).
- Twig components `CoverageMonthGrid`, `CoverageGaps` and `CoverageLegend` (#3247), with `CoverageState` and `CoverageGap`
  in `App\Shared\Application\DataCoverage`: the [data coverage of a period](../03-development/design-guidelines.md#data-coverage-of-a-period)
  in the same form as on the pages of the application (minor).
- Twig filter `format_share` (#3173): a share in percent in the language of the page, with the
  [rounding limits](../03-development/design-guidelines.md#rounding-limits) (minor).
- `FactDimension::$glossaryRoute` and `$glossarySection` (#1531), both optional: the glossary page that explains the values
  of a plugin dimension. The Analysis Explorer links to it (minor).
- `PluginBundleInterface::pluginKey()`: the permanent key of a plugin, checked when the container is built and recorded
  with its package by `app:plugin:status` (#2899).
- A plugin bundle extends `Symfony\Component\DependencyInjection\Kernel\AbstractBundle` (#3085). The plugin key of such
  a bundle is checked when the container is built; before, the check skipped it. A bundle that extends the class of the
  HttpKernel component still works.
- `PluginBundleInterface::displayName()`: the name of a plugin shown to users, a message in the plugin's translation
  domain (#2845). The encounter grants show it; before, they named a plugin by its schemas. Every plugin bundle
  implements it (major).
- `PluginRolesInterface` with `PluginRole` (#2887): a plugin bundle declares its own roles, optional. The constant
  `UserRole::ENCOUNTER_CATALOG_REVIEWER` is removed; the ED visit plugin declares the role, and its name stays.
  `UserRole::ALL` lists the roles of the application.
- Privacy of statistics (#2843): the obligation covers everything a plugin shows with aggregated numbers. The section
  "Privacy of statistics" names the rule classes and says what the application enforces and what the plugin secures
  itself. No class changes.
- Encounter grants per plugin (#2900): `EncounterAccessGrant` has an optional plugin key (`getPluginKey()`,
  `coversAllPlugins()`, `appliesTo()`; null means all plugins), `EncounterAccessGrantRepositoryInterface::
  findForUserAndHospital()` returns a list, and the new voter subject `EncounterGrantSubject` limits a check to one
  plugin. A check with the `Hospital` alone passes with a grant for any plugin of the hospital.
- Statistics filter values (#2699): `StatisticsQueryValue::positiveInt()` and `parsePositiveInt()` read ids and other
  numbers above zero; `text()`, `parseText()`, `parseDate()`, `oneOf()`, `intOneOf()` and `sortDirection()` read the
  other kinds of values; `StatisticsDrawerFilterFactory::acceptsValue()` says whether a drawer value sets a filter.
  `StatisticsFilterFactory` now drops an invalid number such as `12abc`, a number with more than nine digits and a year
  above 9998; before, it read `12abc` as 12, and the others failed.
  `ComparisonFilterInputFactory` and `InsightCompareSubjectRequestParser` follow the same rules.
- Plugins check their own key (#2900): `EncounterAccessInterface::canViewCases()` and `hospitalsWithViewCases()` take
  the plugin key as a required argument; `VIEW_CASES_IN_ANY_HOSPITAL` takes a plugin key as optional subject; the new
  `App\Encounter\Contract\Display\RecordSectionReaderInterface` returns the record sections of one encounter that
  the viewer may see. A plugin page passes `EncounterGrantSubject` with its key to every encounter permission check.
- The application package `nplhse/collaborative-ivena-statistics` declares its version in `composer.json`; a plugin
  requires a range of it next to the plugin API range (#2884).
- Encounters name the patient's gender like allocations (#2934): `App\Encounter\Domain\Enum\Sex` is renamed to
  `Gender` (same values), `EncounterBaseData::$sex` to `$gender`, and the column `encounter.sex` to `gender`. Exchange
  files name the column `gender`; the old name `sex` is still read until v1.0.0-rc.1 (#2935).
- Every plugin controller checks access with `#[IsGranted]` on its class or method (#2907).
- Plugins without an encounter schema take part in the removal of data (#2894): `HospitalDataRemovalParticipantInterface`,
  `AccountRemovalParticipantInterface` and `RemovedAccount` are hooks. `app:plugin:status --strict` reports a plugin
  without an encounter schema whose `dataTables()` is not empty and that has no hospital data removal participant.
- Page structure (#2999): the base layout writes one `<main id="main-content">` around the content and a skip link to
  it for screen readers.
  A plugin template does not add its own `<main>`. The name of the application in the navigation bar is no heading.
- `PageHeader` (#2999): the component writes the page title as the only `h1`. The slot `title` now holds the content of
  this `h1`. A plugin template that writes a heading into the slot removes it, and moves lines below the title into the
  slot `context`.
- `Card`, `ChartCard`, `DataTable` (#2999): the title is an `h2` instead of an `h3`. The optional `headingLevel` (2, 3 or
  4) sets another level, for example 3 inside a section. The look does not change. The title of `Modal` is an `h2`, and
  the titles of `Alert`, popovers and menu groups are no headings.
- Record sections (#2999): the title of the hospital course card is an `h2` instead of an `h3`. A heading in the template
  of a `RecordSection` is therefore an `h3`.
- `KpiCard` (#2998): the optional `format="share"` shows a numeric value as a share by the rules of the design
  guidelines, with its percent sign; a whole share has no decimal.
- `ChartCard` (#2996): the optional `allHidden` replaces a chart whose values are all hidden by a placeholder with a
  visible text.
- `ChartCard`, `Placeholder` (#3090, minor): the optional block `hiddenActions` of `ChartCard` holds buttons for the
  reader when all values are hidden. `chart` takes the new shape `bar-horizontal`.
- `DataTable` (#3001): an `actions` column takes the optional `actionNameProperty`, the row value that names the record
  in the accessible name of the icon link. Icon links and `boolean` cells have a visually hidden text.
- `DataTable` (#3034, minor): the optional `rowLink` makes the whole row open the record. The cell template marks the
  title link with the class `data-table-title-link`.
- `DataTable` (#3034, minor): the optional `rowActions` adds a fixed last column with one primary action and a "more"
  menu, `rowNameProperty` completes the accessible names. The entries take the parameters of
  `App\Shared\UI\Twig\DataTable\DataTableRowAction`. The `actions` column type and `mobileAction` stay.
- Plugin data tables (#2888): `PluginBundleInterface::dataTables()` lists the plugin's tables with hospital or personal
  data as `App\Plugin\Contract\PluginDataTable`, and the application stores the list with the plugin key and uses it
  for removed plugins. A parent of the plugin needs the key column `id`. The person
  columns replace `App\Shared\Application\PersonalData\PersonalDataReferenceProviderInterface`, which is removed.
- The rule for foreign keys to core tables in ADR 057 distinguishes clinical records and derived rows (#2991). It
  describes the foreign keys the plugins already have; no migration is needed. `PluginDataTable::onParent()` with the
  parent `encounter` is only for derived rows.
- The trust model, the obligations of a plugin and the parts of the application its security depends on are stated
  (#2892). This adds no new rule; it collects the existing ones.
- Plugin obligations are checked in every installation by `app:plugin:status --strict` (#2893): hospital data remover
  of an encounter plugin, and personal data references for every column that refers to user accounts. The rules are the
  same as before; only the place of the check changes. Unique route names stay a rule, but no check covers them (#3103).
- `App\Encounter\Contract\Import\EncounterWriterInterface` (#2885): creates (`create()`) and changes (`update()`) the
  encounters of a schema's records from `EncounterBaseData`. Plugins write the table `encounter` only through it.
- Removed from the list before 1.0.0: the enums `AnchorSource`, `CaseStatus` and `EncounterInsertOutcome`, which only the
  ED visit plugin uses. They moved into the plugin (`Cois\Plugin\EdVisit\Domain\Enum\`, #2886).
- Operations contract: the application keeps its migrations path first, and a plugin no longer adds it (#2895). The
  contract also names the test transports.
- Compatibility rules for the plugin API (#2882): implement or use, signatures, parameter names, enums, Twig components,
  templates, tags, routes and deprecation. The fixture API is marked experimental, and the rule for core tables is
  stated.
- `App\Statistics\Contract\`: encounter fact sources (`EncounterFactSourceProviderInterface`, `EncounterFactSource`,
  `FactDimension`, `FactBucket`, `FactMeasure`) and `StatisticsPolicy` (ADR 059, #2845). The Analysis Explorer
  offers their dimensions as axes and filters, and their measures as box plots, for the user's own hospitals when the user may see the
  plugin's aggregates there. A fact source returns one row per encounter; a
  plugin with several records per encounter picks or combines them in its fact source. The key `<plugin key>.linkage` is
  reserved for the linkage dimension that the core derives from the plugin record.
- A signature snapshot of the hooks and the Shared Twig components finds changes of the plugin API (#2883). The
  tests also check that every listed template and Twig function exists.
- The lists move into the class `App\Plugin\Contract\PluginApiSurface` (#2882). The PHP classes are split into the
  hooks (plugin API), the application (released layers of Allocation, Import, Statistics and Shared; Encounter and User
  in part) and the fixture API. Newly released: `Statistics\Domain\`, `Statistics\Application\` and
  `Shared\Domain\`. Of User only `User` and `UserRole` stay. Classes marked `@internal` are not part of the API.
- Test support for plugin tests (#2897): the list `PluginApiSurface::TEST_SUPPORT` names the test helpers, factories and
  core classes a plugin's tests may use, without a compatibility promise. `PluginBoundaryTest` also checks the plugin's
  tests. `PluginAnalysisSupport` counts allocations by the dimensions of a fact source and checks who may open a saved
  analysis (#2845).
- Colours of the urgency (#2995): the CSS classes `bg-urgency-1` to `-3`, `badge-urgency-1` to `-3` and
  `badge-urgency-1-lt` to `-3-lt`, and the custom properties `--app-urgency-1` to `-3` are part of the API (minor).
- Colours of the gender (#3002): the CSS classes `bg-gender-male`, `-female` and `-other`, and the custom properties
  `--app-gender-male`, `-female` and `-other` are part of the API (minor).
- `PluginApiSurface::EXCLUDED_COMPONENTS` lists Shared Twig components that are not part of the API, first
  `ChoiceSwitch` (#3164) (minor).
- `App\Statistics\Contract\Widget\` (#2844): the definitions and results of plugin widgets for the statistics overview
  (`StatisticsWidgetProviderInterface`, `StatisticsWidget`, `WidgetForm`, `WidgetQuery`, `FigureResult`,
  `DistributionResult`, `RankingResult`, `StatisticResult`, `GroupedStatisticResult`), and the variables `widget` and `result` that the
  template of a widget receives ([Statistics widgets](extension-points.md#statistics-widgets)) (minor).
- `App\Shared\Application\Audit\PluginAuditInterface` (#3265) replaces `AuditContext` and `AuditEntry` for plugins: `run()`
  for a named action, `addToRunning()` for its metadata, `actAs()` for a user and `recordCreation()` for a row written
  with SQL. `AuditContext` and `AuditEntry` are listed in `PluginApiSurface::EXCLUDED_CLASSES` and no longer part of the
  API (major).
- Statistics widgets of the forms `Figure` and `Statistic` take no template (#3326): the application renders them as a KPI
  card. The container build refuses a template (major). `KpiCard` has the new optional property `interquartileRange`
  (minor).
- The Twig components `Navigation:Primary`, `Navigation:Footer`, `LocaleSwitcher` and `AdminObjectId` (#3269) are no
  longer part of the API (major).
- `ImportDetailSectionProviderInterface::section()` (#3268) takes the import id instead of the `Import` entity (major).
- `HospitalDataRemovalParticipantInterface::label()` (#3267): a participant returns the name of its step (major). The
  application no longer reads `hospital_data_removal.step.<key>` of the domain `allocation` for a plugin.
- `PersonalDataKind` (#3266): `PluginDataTable::$personColumns` takes this enum instead of a string, with the cases
  `DataPreparationDecision` (before: `encounter_decisions`) and `PluginEntry` (major).
- `FactBucket` (#2844): a bucket key may have 64 characters instead of 63, the length of an MTS code (minor).
