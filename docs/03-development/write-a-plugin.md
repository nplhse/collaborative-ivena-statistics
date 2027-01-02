# Write a plugin

**Audience:** Developers who write a new plugin.

**Purpose:** The steps from an empty folder to a plugin that the application installs, and the rules it keeps. The
reference for each part is [plugin-api.md](../02-architecture/plugin-api.md); the reasons are in
[ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md) and, for statistics,
[ADR 059](../02-architecture/decisions/059-plugin-contributions-to-statistics.md).

There are two examples. The [ED visit plugin](https://github.com/nplhse/cois-ed-visit) is a complete plugin in its own repository, with its own
`composer.json`, CI and docs. The test bundle in `tests/Fixtures/Plugin/InpatientStay` is small and shows each step in
one place; the core tests run against it.

## 1. The package

A plugin is a Composer package of type `symfony-bundle` with its own namespace, for example `Cois\Plugin\EdVisit\`.
It requires two ranges:

```json
"require": {
    "nplhse/cois-plugin-api": "^1.0",
    "nplhse/collaborative-ivena-statistics": ">=0.6.0-beta <1.0"
}
```

The first range is the plugin API it supports, the second the application versions it was tested with. Composer
refuses a combination outside one of them, and the build of the container stops when the API version does not fit
([Version](../02-architecture/plugin-api.md#version)). The plugin requires the Symfony and Doctrine packages it uses
itself, in the versions of the application.

## 2. The bundle and the plugin key

The package ships a Symfony bundle that extends `Symfony\Component\DependencyInjection\Kernel\AbstractBundle`. The class
of the same name in `Symfony\Component\HttpKernel\Bundle\` still works, but the interface it implements is deprecated
since Symfony 8.1. The bundle implements `App\Plugin\Contract\PluginBundleInterface`, or
`App\Encounter\Contract\Plugin\EncounterPluginBundleInterface` for a plugin with an encounter schema. Its static
method `pluginKey()` returns the [plugin key](../02-architecture/plugin-api.md#plugin-key), for example `ed_visit`.
Choose the key with care: it never changes, and permissions, statistics keys and saved analyses depend on it. The
static method `displayName()` returns the [name users see](../02-architecture/plugin-api.md#display-name), a message
in the plugin's own translation domain, for example "ED visits (MTS)". Unlike the key, the name may change.

If the plugin needs a role of its own, the bundle also implements `App\Plugin\Contract\PluginRolesInterface` and
declares the role in `roles()`. Administrators can then assign it to users
([Roles](../02-architecture/plugin-api.md#roles)).

In `prependExtension()` the bundle adds its own parts to the configuration of the application: the Doctrine mapping
of its entities, its migrations path, its AssetMapper path and its Stimulus controllers. In `loadExtension()` it imports
its `config/services.php`. `InpatientStayTestBundle` shows all of it in about 60 lines.

The bundle is registered in `config/bundles.php` of the application. Its `config/routes.php` is imported through the
route type `plugins`, so the application needs no change for the routes.

## 3. Database tables and migrations

The plugin keeps its data in its own tables, mapped by its own entities, and creates them with its own migrations in
its own namespace (for example `Cois\Plugin\EdVisit\Migrations`). Generate plugin migrations only with the plugin
linked, and never edit a migration that is already released
([development-workflow.md](development-workflow.md#migrations)).

Core and plugin migrations run together, ordered by their timestamp (`TimestampMigrationComparator`). A plugin that is
installed later runs its old migrations against the current schema of the core. Plugin migrations therefore refer only
to core tables and columns that the application promise of ADR 057 covers, so they also work when the plugin is
installed late in 1.x. What happens at 2.0 is decided with the migration baseline (#2755).

The bundle lists its tables with hospital or personal data with the static method `dataTables()`, in the order
they are deleted: a table before its parent ([Data tables](../02-architecture/plugin-api.md#data-tables)). A table has
its own hospital column (`PluginDataTable::withHospital()`) or hangs on a parent by a foreign key with
`ON DELETE CASCADE` (`PluginDataTable::onParent()`). Its `personColumns` name every column with a foreign key to
`user` and what a row says about the person (`PersonalDataKind`). A plugin without such tables returns an empty list. `app:plugin:status --strict` checks the list against the
database, and every deploy stores it, so the application knows the plugin's data also after its code was removed.

Foreign keys to core tables follow
[ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md) ("Foreign keys and database objects on core
tables"). A table of clinical records refers to `import` with `ON DELETE CASCADE` and to `encounter` with
`ON DELETE RESTRICT`. Never let clinical records cascade with `encounter`: the daily cleanup of encounters without
records would delete them, and no check reports it. Only derived rows, such as a matching history, cascade with their
encounter or allocation.

The plugin reads core tables with SQL only in its `Infrastructure`
layer, analytical reads in query classes (`Infrastructure/Query/`). It writes them only through services of the
application, for encounters through `EncounterWriterInterface`.

### Match records with allocations

The application stores the result of a matching, not the way to it: `encounter.allocation_id` for an assigned encounter,
and `encounter_pending_assignment` for a record that is still open. All plugins see this result.

- Records with a case key or a known allocation need no matching of their own. `EncounterAssignmentsInterface` finds
  their encounter ([Encounter assignments](../02-architecture/extension-points.md#encounter-assignments)).
- A plugin that compares records with allocations by similarity keeps its candidates, scores and decisions in its own
  tables. It writes the result with `EncounterAllocationAssignmentsInterface::apply()`, in the same transaction and under
  the encounter hospital lock. The ED visit plugin works this way
  ([matching.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching.md)).

The application has no shared matching process with rules supplied by plugins. If your plugin needs one, describe the case
in [#3528](https://github.com/nplhse/collaborative-ivena-statistics/issues/3528).

## 4. The hooks

What a plugin adds to the application follows from the hooks it implements; there is no plugin type. Every section of
[extension-points.md](../02-architecture/extension-points.md) says whether it is plugin API or internal. Only the
sections marked plugin API are for plugins. A plugin may also use the classes on the lists of
[plugin-api.md](../02-architecture/plugin-api.md#extension-contracts), and nothing else of the application.

Typical hooks:

- Pages in the menus: [Navigation tree](../02-architecture/extension-points.md#navigation-tree) and
  [Tools](../02-architecture/extension-points.md#tools).
- Entries in Explore: [overview tiles](../02-architecture/extension-points.md#explore-overview-tiles),
  [glossary entries](../02-architecture/extension-points.md#explore-glossary-entries) and the
  [data catalog](../02-architecture/extension-points.md#explore-data-catalog).
- An encounter schema: [Encounter schemas](../02-architecture/extension-points.md#encounter-schemas), its
  [handler](../02-architecture/extension-points.md#encounter-schema-handlers), and the display hooks for the case file,
  the encounter list and the import pages.
- Statistics pages that look and behave like the pages of the application, with the page API of
  [Statistics pages](../02-architecture/extension-points.md#statistics-pages) and the rules of ADR 059.

A plugin that needs a hook the application does not have asks for it in an issue. A new hook is used by the test
bundle first ([Change the API](../02-architecture/plugin-api.md#change-the-api)).

## 5. Templates, texts and assets

Templates of the plugin live in its `templates/` folder and are named `@<Bundle>/…` (for example `@EdVisit/…`). They
may extend, include and embed only the templates and Twig components of the
[integration surface](../02-architecture/plugin-api.md#integration-surface).

Texts use a translation domain of the plugin (for example `EdVisit`), always passed explicitly, with English and
German files added together ([translations.md](translations.md)). Texts of the application that the plugin uses are
part of the API.

JavaScript of the plugin lives in its `assets/` folder; Stimulus controllers come through the controller path the
bundle adds.

## 6. Obligations

A plugin has the same trust as the application. The list of its obligations is in
[Trust and obligations](../02-architecture/plugin-api.md#trust-and-obligations). In short:

- Every controller checks access with `#[IsGranted]`, and the plugin tests who gets in and who does not; hospital data with the voters of the application, encounter
  data with the plugin's own key.
- Aggregated numbers follow the comparison rule and the rules for small numbers of ADR 059. The application enforces
  them in the Analysis Explorer; on its own pages the plugin applies them with the rule classes of the application and
  tests this ([Privacy of statistics](../02-architecture/plugin-api.md#privacy-of-statistics)).
- The plugin takes part in the removal of hospital data, and its `dataTables()` list every table with hospital or
  personal data and every column that refers to user accounts. `app:plugin:status --strict` checks this.
- The route names of the plugin are not used by the application or by another plugin. No check covers this.
- Changes of the plugin's own data are recorded with the audit attributes of the application.

## 7. Tests and CI

The plugin has its own `phpunit.dist.xml`. Its tests run in the kernel of the application, inside a checkout of it
(ADR 057). Besides the plugin API they may use the [test support](../02-architecture/plugin-api.md#test-support) of
the application: test helpers, the Foundry factories of the core and a few core classes. That list has no
compatibility promise, so a change of the application can break a plugin test; the plugin CI against `develop` shows
it first.

The plugin CI runs the plugin's tests, its static analysis and linters, `lint:container`, `asset-map:compile`,
migrations on an empty and on a migrated database, `app:plugin:status --strict`, and the architecture tests of the
application that check the plugin (`PluginBoundaryTest`, `PluginIntegrationSurfaceTest`)
([Operations contract](../02-architecture/plugin-api.md#operations-contract)).

## Sample data

A plugin can add its own data to the sample data of development and demo installations (ADR 061). This is optional. The
application dispatches the event `SampleDataGenerated`, and the plugin listens to it:

```php
#[AsEventListener]
final readonly class AddSampleNotes
{
    public function __invoke(SampleDataGenerated $event): void
    {
        foreach ($event->hospitalIds as $hospitalId) {
            // Add the notes that are still missing.
        }
        $event->output->writeln('Hospital notes: 6 created.');
    }
}
```

- **Stay within the event.** Use only its hospitals and its period. A hospital with real imports in the period is not in
  the event. A hospital can have allocations in only a part of the period.
- **Derive the data from the allocations** where this is possible, so both fit together. Read only allocations whose
  import path starts with `synthetic/`, and give an import of the plugin such a path as well. An import with another path
  counts as real and protects the database from being replaced.
- **Make it repeatable.** A second run creates nothing twice, and a run after an interruption adds what is missing.
  For example, use a unique key and `ON CONFLICT DO NOTHING`.
- **Use the seed of the event** for every random choice, not the global random state.
- **Do the work that belongs to the data**, for example matching. Do not rebuild the statistics: the command does it once
  after all plugins.
- **Throw an exception when something is missing**, for example an optional package, and name it. The command then fails.

`app:fixtures:load` runs the listeners at the end. For a plugin that is added to an existing demo, run
`php bin/console app:fixtures:load-plugins`. It deletes nothing.

Load the listener only in the environments `dev`, `test` and `demo`, because `src/DataFixtures` is not registered in `prod`.
`AddSampleNotes` (`HospitalNotes`) and `AddSampleStays` (`InpatientStay`) in `tests/Fixtures/Plugin/` are complete examples.

## Example: a plugin for inpatient stays

A plugin for inpatient or intensive care stays shows how the steps fit together. It would have the key
`inpatient_stay` and an encounter schema of the same name. Unlike the ED visit, an inpatient stay does not create
encounters. It attaches its records to existing ones: its schema handler finds the encounter through
`EncounterAssignmentsInterface` ([Encounter assignments](../02-architecture/extension-points.md#encounter-assignments)).

Its own table holds the stays with a foreign key to `encounter`. It adds a record section to the case file, record counts to the encounter list, a tile in Explore and entries in the data
catalog. It lists its table in `dataTables()` and removes its data when the data of a hospital is removed. A statistics page for lengths of stay follows the
rules of ADR 059. Nothing in the application changes for this, as long as the hooks exist. The test bundle
`InpatientStay` is a small version of exactly this plugin.
