# ADR 057: Plugins as separate Composer packages

**Status:** accepted (#2464: preparation in the application repository, done in #2698, #2714, #2731, #2737 and
#2743 and the remaining step 1 below, with application 0.5.0; the move into its own repository follows in #2758 with
application 0.6.0; the complete plugin lifecycle with data purge follows in #2752 with 0.7.0; plugins in
general instead of encounter plugins only: #2464, step A3f). Amended by ADR 061: installation model, release order,
minimum version and scope of 0.6.0, see [the
amendment](#amendment-december-2026-adr-061-installations-and-release-order).

## Context

ADR 037 made encounter schemas Symfony bundles and placed the shipped plugin in `plugins/ed-visit/` as a Composer
path repository, "so that one can move to its own repository later". #2464 does this move for `ed_visit`.

While the plugin lives in the application repository, the boundary between core and plugin is kept by tests, not by
the build:

- The plugin uses the translation domains, configuration parameters and test helpers of the application.
- The application configures the plugin: its matching, validation and plausibility settings are in
  `config/packages/app.yaml`, and the admin menu and the personal data catalog name its routes and tables.
- Templates of the plugin use layouts, components and Twig functions of the application. No list says which of them
  a plugin may use.
- Core tests used the ED visit as test data. Since #2714 and #2731 they use the test bundle
  (`tests/Fixtures/Plugin/InpatientStay/`) and `PluginBoundaryTest` keeps them apart.

A separate package also makes installing, updating and removing a plugin an operation of its own. What exists today
for that:

- `encounter_import.exchange_schema` stores the schema of every encounter import. The application knows which
  schemas have data, whether a plugin for them is installed or not.
- Plugin record tables reference their import with `ON DELETE CASCADE` and the encounter with `ON DELETE RESTRICT`
  (ADR 037). The cleanup of encounters without records treats every refusing foreign key to `encounter` as a
  record, also for tables of a plugin that is not installed.
- Some ED tables were created by core migrations before #1300 (for example `ed_visit` in `Version20261116183100`);
  later ones by the plugin's own migrations (namespace `Cois\Plugin\EdVisit\Migrations`).
- `make check-without-ed-visit` proves that the application runs without the plugin on a freshly migrated database.
  A database that ran the plugin migrations and then lost the plugin is not tested.
- Deployer (`deploy.php`) switches the maintenance mode on and stops the Messenger systemd service (worker and
  scheduler) before the migrations, and leaves the maintenance mode on when a deploy fails (ADR 046). The
  maintenance flag is a plain file in a shared directory. Administrators can still work while it is on.
- Messenger uses the Doctrine transport (ADR 003). The ED plugin routes `MatchEncountersMessage` to
  `async_priority_low`; queued messages store the PHP class name. The plugin has no scheduler contribution.

Forces:

- **An instance without ED data** should not carry the MTS code (ADR 037). A separate package makes this a
  Composer decision.
- **Releases.** The plugin changes at a different pace than the application. Its changelog, issues and milestones
  are easier to follow in its own repository.
- **One maintainer.** Two repositories mean two CIs and a release order for changes that touch both. The work must
  stay small. This is a basis for further plugins, not a general plugin framework.
- **Production data.** The move must not change a table, a migration name, a URL, a route name or a stored value.
  Removing a package must never delete data. Migrations that ran in production are never changed incompatibly.
- **Compatibility.** A plugin outside the repository needs to know which parts of the application it may use and
  which application versions it works with, before the application reaches 1.0.

## Decision

### Plugins in general

The ED visit plugin is the first plugin, but plugins are not limited to encounter schemas. A later plugin may add
analyses, reports or other functions without an encounter schema.

- **What a plugin is:** a Composer package that requires the virtual package `nplhse/cois-plugin-api` (see
  [Plugin API version](#plugin-api-version)) and ships a Symfony bundle that implements
  `App\Plugin\Contract\PluginBundleInterface`. The requirement identifies the plugin for the API check, the page
  "Plugins", `app:plugin:status` and the plugin operations; the marker tells the application which bundles' routes
  it imports (route type `plugins`).
- **What a plugin can do** follows from the extension points it implements. There is no plugin type. A new kind of
  plugin comes as a new extension point, which is a compatible extension of the plugin API (minor version).
- **Encounter schema plugins** are the first kind: their bundle implements `EncounterPluginBundleInterface`, which
  extends `PluginBundleInterface`, and they use the encounter contract (ADR 037).
- **Plugins without data:** the page "Plugins", `app:plugin:status`, the read-only maintenance mode and the
  lifecycle of #2752 work for every plugin. A plugin without an encounter schema is listed with its package, version
  and API range; it has no schemas, imports or data to keep, make read-only or purge.
- **Plugin context:** what the application does with plugins lives in its own bounded context `App\Plugin`: the
  contract for plugin bundles (`App\Plugin\Contract`, which depends on nothing of the application), the route import
  and the API check, later the page "Plugins", `app:plugin:status` and the lifecycle. The encounter contract may use
  the plugin contract; nothing else of the application depends on a plugin.

### Repository and package

- The plugin moves to the public repository `nplhse/cois-ed-visit` under the MIT license. The Composer package
  keeps its name `nplhse/cois-ed-visit`.
- The history of `plugins/ed-visit` is kept with `git filter-repo` (see [Repository history and release
  safety](#repository-history-and-release-safety)).
- Issues and milestones of the plugin are kept in the plugin repository. Open ED issues of the application are
  transferred after the maintainer approved the list. Both repositories use the project *Collaborative IVENA
  statistics*.
- Application and plugin are published on Packagist. The plugin is optional: the application runs without it
  (`make check-without-ed-visit`), and the target is a core installation without it, to which an installation adds
  it with `composer require nplhse/cois-ed-visit` as a regular dependency, installed from stable tags only.
- Until the installation and update model is decided (#2757), the application keeps the plugin in `require`. The
  reason: the application ships its own `composer.lock`, and our production is deployed from the application
  repository. A plugin that an installation added itself would be dropped by the next update or deploy. #2757
  introduces the standard model for this (core package and project template, each installation with its own
  `composer.json` and `composer.lock`) and switches our production to it without a visible difference.
- Names: `ed-visit` wherever the project chooses the name: repository, package suffix, folder and docs.
  `ed_visit` only where a rule requires the underscore: the schema identifier and its tables
  (stored in the database and named in the manifest of every exchange file) and the configuration alias with its
  parameters (Symfony expects the underscored bundle name). `EdVisit` in PHP namespaces, as Twig namespace
  `@EdVisit` and as translation domain (Symfony's best practices for bundles name the domain after the bundle).

### The plugin is a Symfony bundle for this application

- The plugin follows the Symfony conventions for bundles: `src/` with the bundle class, `config/`, `templates/`,
  `translations/`, `migrations/`, `assets/`, `tests/` and `docs/` in the package root. Inside `src/` it keeps its
  own layers (`Application`, `Domain`, `Infrastructure`, `UI`).
- It connects to the application only through Symfony mechanisms (`AbstractBundle`, `prependExtension()`,
  autoconfiguration tags, the route type `plugins`) and the [plugin API](#plugin-api).
- It brings its own configuration tree `ed_visit:` (matching, validation, plausibility) with the current values as
  defaults, and sets its own parameters `ed_visit.*`. The application configuration no longer holds ED values.
- It brings its own texts in its own translation domain `EdVisit` (EN and DE). Texts the application has for
  itself, such as general labels and the labels of core data, it takes from the domains of the application instead
  of copying them.
- `data-prep/` stays a folder of the package root: it holds the contribution to the data preparation tool.
- `legacy-class-aliases.php` is removed without replacement: no release contained the old class name.

The plugin is not a reusable bundle for other applications. It extends this one application and uses what Symfony
bundles offer for that. Close coupling to the application is allowed. Where the best practices for reusable bundles
serve other applications, the plugin deviates on purpose:

- Services stay autowired and autoconfigured, with class names as service ids. Explicit definitions protect other
  applications from services they did not ask for; here there is one application, and the hooks work through the
  tags of the contract interfaces anyway.
- The bundle keeps its name `EdVisitBundle` without a vendor prefix.
- Route names stay `app_…` and console commands stay `app:encounter:*`. The plugin extends the functions of the
  application and appears as part of it; operators, the scheduler and the operations docs keep their commands.
- The plugin uses the Messenger transports of the application, for example `async_priority_low`.

### Plugin API

The plugin API is everything of the application a plugin may use. [plugin-api.md](../plugin-api.md)
lists it in three categories, with the API changelog; [extension-points.md](../extension-points.md) describes the hooks. All three are part of the API, and each entry has a check in the core CI. No new
abstraction layer is added for it: the list names what exists.

| Category | Content | Check |
|---|---|---|
| **Extension contracts** | `App\Plugin\Contract\…` (`PluginBundleInterface`), `App\Encounter\Contract\…`, the classes listed in ADR 037 (amendment #1300), the tagged interfaces and providers (`#[AutoconfigureTag]`), `EncounterPluginBundleInterface`, encounter schemas and handlers, admin navigation groups (`Menu::ADMIN_GROUP_ENCOUNTER_DATA`, `Menu::ADMIN_GROUP_DATA`), record counts, personal data columns, the fixture API (dev, test, demo); the module format of the data preparation tool (the JavaScript hooks a schema module registers: rule types, report lines, catalog summaries, local map editors, and the texts from `messages()`) | `PluginBoundaryTest` (against the class list of plugin-api.md), Deptrac; the test bundle uses every hook, also with its data preparation module (`test-visit.js`) and the JavaScript tests |
| **Integration surface** | the layouts, embeds, macros, Twig components and Twig functions on a list; the routes and container parameters of the application on a list; the route type `plugins`; the navigation tree; the texts of the application a plugin translates | `PluginIntegrationSurfaceTest` against the lists of plugin-api.md (all Twig components of the Shared context, the Shared templates by folder); the test bundle renders the parts; the plugin's `TranslationKeysTest` (every literal key exists in EN and DE) |
| **Operations contract** | registration of the plugin bundle in `config/bundles.php` and the import of its routes through the route type `plugins`; Messenger transports and their routing by `#[AsMessage]`; Doctrine mapping and migrations through `prependExtension()`, migration class names that never change; AssetMapper paths, importmap entries on a list and Stimulus controllers; the PHP, Symfony and PostgreSQL versions of ADR 053 | plugin CI (`lint:container`, `asset-map:compile`, migrations on an empty and on a migrated database) |

- Not part of the API: the texts of the application a plugin does not use, the test helpers in `tests/Support/` (a plugin
  may use them in its tests, without a promise that they stay), internal classes, templates not on the list, the
  database schema of the core, and CSS classes of Tabler and of the application. Plugin templates may use the CSS
  classes, but an update of Tabler or of the application styles can change how they look; the application checks
  the plugin pages in the browser after such an update, as it does with its own pages.
- Where the application named the plugin, it gets a hook instead: the admin menu entries (#2698, #2719), the
  columns of the personal data catalog (amends ADR 052), the help page of the local map (#2737) and the texts of
  the data preparation tool (#2743). After the move no file of the application names a route, table, parameter or
  class of a shipped plugin; `PluginBoundaryTest` checks this.
- A new hook is used by the test bundle first, then by a plugin.

### Plugin API version

The plugin API has its own version, independent of the application version and of the plugin versions.

- It follows Semantic Versioning. **Major:** an incompatible change, above all removing a contract or changing it
  incompatibly. **Minor:** a compatible extension: a new optional interface, a new hook, a deprecation. **Patch:** a
  compatible correction without new requirements for plugins.
- The first stable API version is **1.0.0**, released with application 0.5.0, although the application and the ED
  visit plugin are still pre-releases. From then on a plugin that needs API 1.0 works with every API 1.x.
- An application release may change the API only in the way its version allows. A breaking change in a 0.x
  application release raises the API major version; it does not wait for application 1.0. If the work of
  application 0.6.0 (#2757, #2752) needs an incompatible change, the API goes to 2.0.0.
- The application declares its API version once, in `composer.json`, as a virtual package:
  `"provide": {"nplhse/cois-plugin-api": "1.0.0"}`. A plugin declares the range it supports as a dependency:
  `"require": {"nplhse/cois-plugin-api": "^1.0"}`. Composer then refuses an incompatible combination before
  anything is installed; no separate API package is published.
- The application also checks when the container is built (today in `Kernel::build()`; when the kernel moves into
  the project template, #2757 moves the check into the core package): it reads the required range of
  every installed plugin from Composer's installed metadata (`vendor/composer/installed.json`) and compares it with
  its own API version using `composer/semver`, which becomes a direct dependency. An incompatible plugin stops the
  build with a message that names the plugin, its range and the API version. In a deploy this fails the cache
  warmup, so the current release keeps running; in development Symfony rebuilds the container after every Composer
  change, because it watches `installed.json`. The check costs nothing at runtime. It covers installations that
  bypass the Composer check (a copied `vendor/`).
- Composer applies the virtual package of the root `composer.json` when it resolves a plugin's requirement:
  checked in a test project (provided 1.2.0, `^1.0` installs, `^2.0` is refused).
- Tests: the API version in `composer.json` and in the application constant agree; the check accepts compatible
  ranges (`^1.0` with 1.2.0) and rejects incompatible ones (`^2.0` with 1.2.0, `^1.3` with 1.2.0) with the message.
  A Composer test resolves a plugin requirement against the real root `composer.json` of the application, not only
  against a test project.
- The container is compiled anew whenever the installed packages change, without relying on Symfony noticing the
  change: a deploy builds it in a new release directory with an empty `var/cache` (`var/cache` is not shared
  between releases) through `deploy:cache:warmup`, and `make plugin-link` and `make plugin-unlink` clear the cache
  after Composer.
- An incompatible change of a part of the guaranteed plugin API needs a new API major version. There is no further
  compatibility mechanism: platform requirements (PHP, Symfony, PostgreSQL, other packages) are checked by Composer
  and by the integration tests.
- #2667 decides the compatibility policy of the application from 1.0 on and lists the plugin API as protected
  surface. This ADR fixes the plugin API part of it now: the plugin API is versioned on its own and protected from
  its version 1.0.0 on, independent of the application version. The ADR for #2667 refers to this section.

### Plugin states and data

| State | Package and bundle | Data |
|---|---|---|
| **Installed and active** | installed, bundle registered | used; all plugin functions available |
| **Removed, data kept** | package removed or bundle not registered | tables, records, encounter data, import files, import metadata and migration records stay |
| **Purged** | removed | an explicit administrative purge removed the plugin's own data and resources (#2752) |

- Removing the Composer package or the bundle registration never deletes data. No Composer script, cache warmup or
  migration of the application deletes plugin data.
- There is no activation or deactivation in the web interface. A state changes only through a deployment.
- The application knows the schemas with data from `encounter_import.exchange_schema`, whether their plugin is
  installed or not. No additional registry of schemas is kept.
- Without the plugin, the imports of its schemas stay visible and can be administered with the core functions:
  import list and detail, source file, deletion. Deleting such an import removes its records through the foreign
  key cascade of the record tables. The cleanup that the deletion starts runs before the cascade, so the
  encounters left without records are removed by the next daily run of the cleanup. New imports of the schema, processing,
  reprocessing and the plugin's pages and analyses are not available. These paths are not tested with a removed
  plugin yet; the integration tests below cover them.
- The core does not interpret the tables of a plugin. It shows a schema without plugin by its identifier and
  counts only what the core stores (imports, rows, files).

### Migrations and reinstallation

- Plugin migrations keep their class names in the namespace `Cois\Plugin\EdVisit\Migrations`. Doctrine identifies
  an executed migration by its class name; the path comes from the bundle.
- While a plugin is removed with data kept, its executed migrations are listed as **executed unavailable**. This is
  the expected state and is not cleaned up: the migration history is never deleted wholesale. The deploy runs
  `doctrine:migrations:migrate --allow-no-migration` as today.
- A reinstallation with existing data is an upgrade: Doctrine finds the executed migrations again and runs only
  the ones that are still new, also after several plugin versions in between.
- Migrations that already ran in production are never changed in an incompatible way. Core migrations that created
  ED tables before #1300 stay as they are; the plugin migrations build on them.
- The core runs without the plugin's Doctrine mapping. Schema tools that compare the mapping with the database
  (`doctrine:schema:validate`, `doctrine:migrations:diff`) see the tables of a removed plugin as unknown;
  `migrations:diff` would propose to drop them. A development rule handles this, without a list of plugins, a
  catalog of table owners or another protective mechanism:
  - **Core migrations** are generated in a core-only environment: no optional plugin installed or registered, and
    a database that holds the core schema only, with no tables left by a removed plugin. A local copy of the
    production database still holds plugin tables, so it is not suitable for generating core migrations, also when
    the plugin package was removed; it stays usable for development and integration tests.
  - **Plugin migrations** are generated in the plugin's development environment: the application with the plugin
    linked and its Doctrine mapping registered, with the plugin's namespace (`--namespace`).
  - Migrations are generated only with the plugin configuration that fits the target state of the migration.
  - The rule is written in `development-workflow.md` and in `AGENTS.md` of the application and of the plugin. A
    make target that creates and migrates a separate core-only database for `migrations:diff` is added if it stays
    small. Production never generates migrations.
- Until #2755, the core-only schema still contains the tables that core migrations created before #1300
  (`ed_visit`, `encounter_match`, `encounter_mts_*`, `encounter_plausibility_*`, `encounter_validation_*`,
  `encounter_suspected_duplicate`) with the MTS and plausibility seed data of two of them, also in an installation
  without the plugin. In a core-only environment `migrations:diff` therefore proposes to drop them; these
  statements are removed from a generated core migration by hand. The plugin README says where the tables come
  from. #2755 examines and implements a cleaned migration baseline before application 1.0; this ADR does not fix
  its technical solution.
- Integration tests cover: first installation; removal with data kept (the application runs); deletion of an
  import whose schema has no registered handler (the deletion passes the foreign keys, the records of the import
  are gone, and after a cleanup run no encounter without records is left); reinstallation with existing data and
  executed migrations; and an upgrade over several plugin migrations. That the cleanup keeps encounters shared
  with records of another schema is already covered by `EncounterCleanupTest`.

### Plugin operations

Installing, updating and removing a plugin is a deployment of the application with a changed `composer.json` and
`composer.lock`. It uses the Deployer workflow and the maintenance mode that exist; there is no second deployment
system. Console commands of the application do the checks, Deployer and make targets order them.

| Phase | What happens | Exists today | New |
|---|---|---|---|
| 1. Preflight | plugin status, API compatibility, migration status; for a removal, known pending messages of the plugin | – | `app:plugin:status` (also the data of the [page "Plugins"](#admin-page-plugins)), run in the current release |
| 2. Lock | read-only maintenance mode on | `maintenance:on` | read-only mode (ADR 046 amended, below) |
| 3. Stop | worker and scheduler stopped, and confirmed ended before the removal; for a removal, the check for known pending messages of the plugin is repeated right after | `messenger:stop` (`systemctl --user stop`) | check that the service is inactive; repeated message check |
| 4. Composer | install, update or removal in the new release directory | `deploy:vendors` | – |
| 5. Validate | Composer check, container built anew, API check, Doctrine mapping, migrations | `deploy:cache:warmup`, `database:migrate` | `app:plugin:status --strict` after the migrations |
| 6. Finish | switch to the normal maintenance mode, worker and scheduler started; administrators finish their work | `messenger:restart` | switch from read-only to normal only after phase 5 passed |
| 7. Release | maintenance mode off | `maintenance:off` | – |

- A failed step stops the deploy. The current release keeps running, and the maintenance mode stays on in the mode
  it has (ADR 046); it is switched off by hand after the problem is solved.
- **Read-only maintenance mode (amends ADR 046).** The existing file-based mechanism gets a second mode. In the
  normal maintenance mode administrators keep working, as today. In the read-only mode they can use the backend for
  reading, but the server refuses every change through the web interface (every request that is not a read, apart
  from sign-in, second factor, sign-out, language and cookie choice); hiding buttons is not enough. Console
  commands stay possible. `app:maintenance` switches explicitly between normal operation, maintenance mode and
  read-only mode; Deployer has tasks for each. The mode is kept in the shared maintenance directory, so it does not
  depend on a compiled container and the old and the new release read the same state.
- Plugin operations start in read-only mode. After the technical steps passed, they switch to the normal
  maintenance mode, so that administrators can finish their work (for example check pages or start one-time
  commands). Normal operation follows after that, by hand. A normal deploy keeps the normal maintenance mode.
- Install and update need no check of the queues: the new release still has the classes of every queued message.
- **Messages before a removal:** a simple check, not a lifecycle for messages. The preflight lists known pending
  messages of the plugin: messages whose class belongs to the plugin's namespace, in every queue, the failure
  transport included (one query on `messenger_messages`). It shows them, and the removal waits until the operator
  has handled them on purpose (processed or deleted). The same check runs again right after the worker and the
  scheduler are confirmed stopped (phase 3), because a worker or a scheduled job may have created a message between
  the preflight and the stop; if it finds one, the removal stops before Composer runs and the maintenance mode stays
  on. The check is a pragmatic safety net: it cannot find every
  business dependency of a message, for example a core message that refers to data of the plugin's schema. There
  is no general drain of the queues and no plugin-specific message management.

### Admin page "Plugins"

Under System, a read-only page lists every installed plugin: package name and installed version (Composer
`InstalledVersions`), the supported API range and whether it is compatible, the schemas it registers (none for a
plugin without an encounter schema) and the state of its migrations (executed, new, executed unavailable). A second list shows schemas with imports whose plugin is
not installed. The page shows the installation and integration status. A valid Doctrine mapping does not prove that
a plugin works, so the page makes no such claim. Its header shows the number of installed plugins and the plugin API
version of the application. It has no actions: installing, updating, removing and purging are
not done in the web interface.

### Versions, CI and release order

- The plugin has its own Semantic Versioning, starting at `v0.1.0`. `v1.0.0` follows with application 1.0. The
  plugin README has a compatibility matrix (plugin version, API range, tested application versions).
- The plugin CI runs the plugin inside a checkout of the application. Its required check runs against the latest
  supported application release, starting with v0.5.0: the first release with plugin API 1.0.0. Against v0.5.0, which
  still holds `plugins/ed-visit` as a path repository, the CI replaces that folder with the plugin checkout. A
  non-blocking job runs against `develop` as early warning. A different application branch or commit can be chosen
  for a change that touches both.
- A plugin change that needs a hook added after the tested release raises the required API range (for example
  `^1.1`) and is tested against `develop` until the application release that provides the hook.
- Release order for the first release:
  1. Application 0.5.0 is released with plugin API 1.0.0 and the plugin still in `plugins/ed-visit`.
  2. The plugin moves into its own repository (#2758); its CI tests against v0.5.0 and `develop`.
  3. A release candidate of application 0.6.0 is stabilised.
  4. Plugin `v0.1.0` is tested against that candidate and released.
  5. Application 0.6.0 is released with the published plugin package and a tested `composer.lock`.
- Later changes of both: plugin pull request tested against the application branch, plugin release, then the
  application pull request that raises the version in `composer.lock`.
- Plugin tests run in the application kernel with the plugin's own `phpunit.dist.xml`. The plugin CI runs them,
  plus PHPStan, Psalm, PHP-CS-Fixer, Twig lint, ESLint and Prettier, `lint:container`, `asset-map:compile`,
  `composer audit`, the `PluginBoundaryTest` and the `PluginIntegrationSurfaceTest` of the application.
- The core CI tests the application with the required plugin version, but runs no plugin tests; the core tests run
  against the test bundle, and `make check-without-ed-visit` stays a required check for the application without
  the plugin. The plugin tests run in the plugin CI.
- Symfony constraints in the plugin are `^8.2`. The application keeps its rule of one Symfony minor version
  (AGENTS.md). No Codecov project for the plugin for now.

### Local development

Local work uses a Composer path repository with symlinks to a plugin checkout next to the application, without
changing tracked files:

- `make plugin-link PLUGIN=../cois-ed-visit` writes an untracked `composer.local.json`: the content of
  `composer.json` plus a path repository for the checkout (`"options": {"symlink": true}`) and the plugin required
  as `@dev`. It then runs `COMPOSER=composer.local.json composer update nplhse/cois-ed-visit`. Composer reads only
  one configuration file and does not merge files, so the make target generates the combined file; with
  `COMPOSER` set, Composer writes its own lock file `composer.local.lock` and leaves `composer.lock` untouched.
- Autoloading, dependencies of the plugin and Composer's installed metadata come from the regular Composer run;
  the installed version shows as a development version (`dev-<branch>`), not as a release.
- `make plugin-unlink` runs `composer install` with `composer.lock` and restores the state of `composer.lock`.
- Both targets clear the Symfony cache after Composer.
- `composer.local.json` and `composer.local.lock` are ignored by Git.
- A test runs the complete round trip: link a plugin checkout, check that the plugin is installed as a development
  version and `composer.lock` is unchanged, unlink, check that the installation equals `composer.lock` again.
- Inside the plugin, `make test APP=../collaborative-ivena-statistics` runs its tests against a local application.

### Migrations and production data for the move

- No table, no data and no migration name changes. The move brings no migration.
- The deployment of the move checks in maintenance mode: the installed package, `doctrine:migrations:status`
  (nothing new, no executed unavailable), row counts of the ED tables before and after, the ED pages and
  `messenger:stats`. The way back is `dep rollback`, because the schema does not change.

### Repository history and release safety

- The history of `plugins/ed-visit` is moved with `git filter-repo` on a fresh clone. Issue references in commit
  messages are rewritten to `nplhse/collaborative-ivena-statistics#<n>`.
- Before the push, a check lists issue and pull request references and links in commit messages, plugin docs and
  ADRs that would point to the wrong repository, and they are fixed. Commit hashes change with the rewrite: hashes
  in docs, ADRs and issues of the application keep pointing to the application history, and the plugin docs do not
  cite commit hashes.
- Releases are versioned tags, created by the maintainer. Packagist updates through the GitHub integration of the
  plugin repository.
- The plugin CI reads the public application repository without a token and has no write access to it. Its
  `GITHUB_TOKEN` has read permissions only, unless a job needs more. Branch and tag protection and who may publish
  are checked in both repositories before the first release.

### Docs

- What only describes `ed_visit` and MTS moves to `docs/` of the plugin: matching, carry-over, plausibility, match
  review and validation, the ED pages and statistics, the exchange format, the curation package, governance and
  the ED parts of the data preparation, fixture, synthetic data, testing and personal data docs. ED upgrade steps
  go to the plugin's `UPGRADE.md`.
- The encounter core, the shell of the data preparation tool, the plugin API, the extension points, the plugin
  operations and the ADRs stay in the application. ADRs about ED decisions (030, 032, 033, 050) get a note where
  later decisions are recorded.
- Later decisions that concern only the plugin are recorded in `docs/decisions/` of the plugin.

### Scope and follow-up

#2464 prepares the move in the application repository with application 0.5.0: plugin API 1.0.0 and its check,
page "Plugins", read-only maintenance mode, the hooks, the configuration tree and the translation domain of the
plugin. #2758 moves the plugin with application 0.6.0 and builds what removal with data kept needs: the integration
tests for removal and reinstallation and the plugin operations workflow. The complete lifecycle with an
administrative purge (`app:plugin:purge`, dry run, confirmation, targeted removal of tables and data, reuse of the
encounter cleanup, repeatable after an interruption) follows in #2752, also with 0.6.0 and in any case before
application 1.0. #2755 examines and implements a cleaned migration baseline with 0.6.0.

### Steps

1. **Preparation in the application repository** (#2464, application 0.5.0; pull requests into
   `feature/ed-visit-plugin-extraction`): hooks for the admin
   menu, record counts and personal data columns used by the plugin; plugin API version and build check with the
   Composer test against the root `composer.json`; page "Plugins" and `app:plugin:status`; read-only maintenance
   mode; configuration tree `ed_visit:`; translation domain `EdVisit`; plugin API list and template boundary check;
   the plugin folder as a standalone package with its own tool configuration and CI; docs into the plugin folder.
2. **New repository** (#2758, application 0.6.0; only on the maintainer's word): history with `git filter-repo` and the reference check,
   repository with permissions, labels, milestones, CI green against the integration branch, issue transfer.
   From here on `plugins/ed-visit` in the application is frozen.
3. **Switch of the application** (#2758): remove `plugins/ed-visit`, require the plugin from Packagist, `make plugin-link` and
   `make plugin-unlink` with the round-trip test, core-only migration environment, plugin operations in Deployer,
   integration tests for removal, import deletion and reinstallation, tool configuration and docs, upgrade rehearsal
   with a restored backup in its own database, final pull request into `develop`.
4. **Release:** application 0.6.0 release candidate, plugin `v0.1.0`, application 0.6.0 (release order above).

## Amendment (December 2026, #2882, #2889): compatibility promises, tiers and removal

The plugin API review before plugin API 1.0.0 (ADR 059) found that "everything a plugin may use" mixes two kinds of
parts: hooks that plugins implement or call, and classes of the application that plugins use, such as entities. They
change at a different pace and need different promises. It also found two statements in this ADR that are not true
today.

### Two promises

| | Plugin API | Application |
|---|---|---|
| What | hooks and what plugins need as infrastructure: extension points, contracts, registration | the functionality of the bounded contexts Allocation, Import, Statistics, Shared and Encounter, plus the `User` entity; any kind of class (entity, controller, enum, service, …) |
| Promise | strict Semantic Versioning: backward compatible within a major version | within a major version, no change that alters functionality so fundamentally that a plugin can fail |
| From | plugin API 1.0.0, released with application 0.5.0 | application 1.0.0 |
| Excluded | everything that is not a hook | other contexts, the rest of `User`, parts marked `@internal` |
| Version | its own version (`nplhse/cois-plugin-api`); it may reach 2.0.0 before the application | the application version |

- **Three tiers.** Every public part of the application belongs to the plugin API, to the application or is internal.
  Internal parts carry `@internal` or lie outside the five contexts; Deptrac blocks them for plugins. The extension
  contracts of [plugin-api.md](../plugin-api.md) are the plugin API tier. Other entries a plugin may use belong to the
  application tier; `plugin-api.md` states the tier of each entry (#2882).
- **Plugin API rules.** The detailed compatibility rules (implementing versus calling an interface, enum cases,
  parameter names, templates and Twig components, deprecations) are in `plugin-api.md` (#2882). A signature snapshot
  covers the plugin API tier only (#2883).
- **Application rules.** There are no fine-grained rules for the application tier. The measure is whether a plugin
  can fail. Removing or fundamentally changing a part needs `@deprecated` first; the removal comes only in the next
  major version. Until application 1.0.0 the application may still change; the plugin API promise applies anyway.
- **Database schema.** From application 1.0.0, the tables with an entity in the five contexts and the table `user`
  belong to the application promise: new columns and tables at any time, renaming or removing only after an
  announcement (`@deprecated` on the entity, release notes) and not before 2.0.0. Primary keys and their types stay
  unchanged within a major version. Statistics projection tables and materialized views are not part of it; plugins
  use the statistics contracts instead. Closure tables are covered through read-only classes (#2867). Tables of other
  contexts are internal. Plugins read core tables with SQL only in query classes (ADR 009), never in controllers, and
  write them only through core services. This replaces "the database schema of the core" in the list of what is not
  part of the API.
- **Foreign keys and database objects on core tables.** Plugins create no views and no triggers on core tables,
  because PostgreSQL would refuse core migrations that change these tables. The delete action of a foreign key from a
  plugin table to a core table depends on what a row is (*amended 2026-12-23, #2991: the first version named only
  `encounter_import` and did not cover derived rows*):
  - A **clinical record** is a row that an import created, for example `ed_visit`. A **derived row** is every
    other row that goes with the core row it refers to, for example the matching history, a suspected duplicate, an
    item of a validation sample or a note about a hospital.

  | Core table | Clinical record | Derived row |
  |---|---|---|
  | `import` | `ON DELETE CASCADE` | `ON DELETE CASCADE` allowed |
  | `hospital` | `ON DELETE CASCADE` allowed | `ON DELETE CASCADE` allowed |
  | `encounter` | `ON DELETE RESTRICT` or no action (ADR 037), never `CASCADE` or `SET NULL` | `ON DELETE CASCADE`; `SET NULL` for an optional reference |
  | `allocation` | no cascade | `ON DELETE CASCADE` allowed |

  - The cascade from `import` removes the records of a deleted import, also when the plugin is not installed (see
    [Plugin states and data](#plugin-states-and-data)). This must stay possible.
  - The cleanup of encounters recognises a record by a foreign key to `encounter` that refuses the deletion. With
    `CASCADE` or `SET NULL`, the cleanup removes encounters that still have records, and with `CASCADE` it also
    deletes these records. No check reports this, because the core does not know which plugin tables hold records.
  - Cascading foreign keys on other core tables are not allowed, including `user`.
- **Requirements of a plugin.** A plugin requires a range of the plugin API (`nplhse/cois-plugin-api`) and a range of
  the application package (`nplhse/collaborative-ivena-statistics`, #2884). For example, `^1.0` for both covers all
  later 1.x versions of both.
- **Plugin key.** Every plugin bundle declares a permanent and unique plugin key in `PluginBundleInterface` (ADR 059,
  #2899).

### Version per release

- The plugin API version changes at most once per application release. Changes are collected under "Unreleased" in
  the changelog of `plugin-api.md`. While application 0.5.0 is prepared, the API stays at 1.0.0.
- After 1.0.0, `Kernel::PLUGIN_API_VERSION` and `provide` may be raised on `develop` before the release, as soon as a
  change needs the new version, but only once per application release. Until the release, an unreleased change may
  still change; only a release tag is stable.

### Removal of a plugin

- The recommended way to remove a plugin is to purge its data first (#2752) and then remove the package.
- "Removed, data kept" stays possible as a temporary deactivation, for example for a security problem or an
  incompatible dependency. It is documented as a shortcut, not as the intended way, with its consequences: a restore
  of a backup that holds data of a removed plugin needs special handling (#2873); the removal of a hospital's data is
  blocked with a notice in the personal data overview until it works without the plugin code (#2752);
  *amended 2026-12-22 (#2888): it works without the plugin code, from the data tables the plugin declared and the
  application stored;* the health
  status is `degraded` while a plugin is removed but not purged (#2873).

### Corrections

- The table in [Plugin API](#plugin-api) says that the test bundle uses every hook. This is not true today; #2891
  closes the gap.
- [Versions, CI and release order](#versions-ci-and-release-order) says that `make check-without-ed-visit` stays a
  required check. It was a make target, not a job of the GitHub workflows. Since #2890 the job "Without the ED
  visit plugin" of `tests.yml` runs it on every pull request that changes code.

## Amendment (December 2026, ADR 061): installations and release order

[ADR 061](061-application-installations-and-plugins.md) decides the installation and update model that this ADR left
open (#2757). Where the text above says something else, these points apply:

- **Ownership:** the installation, not the application, decides which plugins and versions it uses. It has its own
  `composer.json` and `composer.lock`, and it is what gets deployed. The application no longer requires the ED visit
  plugin, and it contains no Deployer recipe.
- **Plugin operations** keep their phases. They run in the deployment of the installation. The application provides the
  console commands and describes the steps in general terms.
- **Release order:** application 0.6.0, then plugin `v0.1.0`, then the project template and our installation. The
  combination is tested before the first release. A missing plugin release no longer blocks the application release.
- **Minimum version:** the separate plugin package needs application 0.6.0 or later and allows `>=0.6.0-beta <1.0` until
  application 1.0. The required check of the plugin CI therefore starts with 0.6.0, not with 0.5.0. The migration
  baseline does not raise the minimum, see the next point.
- **Tables from old core migrations:** from `v0.1.0` on, the plugin has a migration that creates the tables of the
  plugin and their reference data when they are missing, and does nothing when they exist. #2755 then removes these
  tables only from the core migrations. The five plugin migrations of application 0.5.0 stay unchanged.
- **Scope:** application 0.6.0 contains the separation and the changes it needs, and no change of the database schema.
  The migration baseline (#2755) and the removal of plugin data (#2752) follow with 0.7.0. Until then an installation
  without the plugin still has the tables and the MTS data that core migrations create.
- **Plugin in its own repository:** `plugins/ed-visit` is removed from the application with 0.6.0 (#2758). The plugin lives
  in [cois-ed-visit](https://github.com/nplhse/cois-ed-visit).
- **Local development:** there is no `make plugin-link` and no `make plugin-unlink`. `make install` of the plugin adds the
  plugin to a separate checkout of the application with `composer config` and `composer require`. This uses Composer and
  Symfony Flex only. It changes files of that checkout, so the checkout is used for nothing else.
- **Checks without the plugin:** the repository of the application contains no plugin, so its CI tests exactly this case.
  `make check-without-ed-visit` and its CI job are removed.
- **Generated migrations:** until #2755, the core migrations create the tables of the ED visit plugin also in an
  application without the plugin. `EdVisitTables` hides them from the schema diff while the plugin is not installed, so
  a generated core migration does not drop them. This is not the schema filter that this ADR rejects under
  "Alternatives": that one was about tables that plugins create. Here the application creates the tables itself, and the
  list goes with #2755.

The plugin API, its version and the rules for migrations and data of a removed plugin do not change.

## Risks

- **Composer and the build check disagree:** both read the same declaration in Composer's metadata, which keeps
  the risk small.
- **Executed unavailable** may confuse operators. The page "Plugins" and `app:plugin:status` explain the state.
- **A generated migration drops plugin tables:** prevented by the development rule (core-only environment for core
  migrations) and the review. Until #2755 a core-only diff proposes to drop the tables from old core migrations;
  those statements are removed by hand. Production never generates migrations.
- **The message check misses a dependency:** it finds messages of plugin classes only. A missed message fails
  without deleting data.
- **Two repositories** add a release order. A plugin release that is missing blocks the application release.

## Consequences

**Positive:**

- The application runs without the ED visit plugin; once #2757 is done, a core installation does not contain it
- The plugin API is a written list in three categories with a check per entry, and it has its own version
- An incompatible plugin is refused by Composer and when the container is built, not found at runtime
- Removing a plugin keeps its data; a reinstallation is an upgrade
- The application names no shipped plugin, so a second plugin connects the same way
- The plugin gets its own releases, changelog, issues and milestones
- The move changes no data, no URL and no operator command

**Negative:**

- Two repositories, two CIs and a release order for changes that touch both
- A third version number (the plugin API) to maintain next to the application and the plugin
- A read-only maintenance mode to maintain next to the normal one
- Some texts exist twice, in the plugin domain and in an application domain
- Plugin tests depend on a checkout of the application and on its test helpers, which are not protected
- The plugin deviates from the best practices for reusable bundles (autowiring, no vendor prefix, `app_` names)
- Deployments need Packagist and GitHub, as for every other package

## Alternatives

- **Keep the plugin in the application repository:** rejected. The boundary would stay a convention, and an
  instance without ED data would still carry the code.
- **A Git submodule or a private package repository:** rejected. Composer and Packagist are the usual way, and the
  code is public anyway.
- **Same version number as the application, or the application version as API version:** rejected. The plugin
  would need a release for every application release, and an application minor release says nothing about the API.
- **A separate Composer package for the plugin API:** rejected for now. It would hold only a version number; the
  virtual package in `provide` gives Composer the same information.
- **A version constant in the plugin bundle class:** rejected. It would repeat the Composer requirement and could
  disagree with it.
- **Switching the path repository in `composer.json` for local work, or a symlink in `vendor/`:** rejected. The
  first changes tracked files and `composer.lock`; the second bypasses Composer's metadata and autoloading.
- **`wikimedia/composer-merge-plugin` for a local configuration file:** rejected. It is another Composer plugin
  in every environment for a development task.
- **Activation and deactivation in the web interface:** rejected. Code that processes clinical data changes only
  through a reviewed deployment (ADR 037).
- **Removing data when the package is removed:** rejected. Removal must be reversible; deleting data is a separate,
  confirmed operation (#2752).
- **Running plugin migrations backwards for a purge:** rejected. `down()` methods are not tested and may not exist;
  a targeted removal is safer (#2752).
- **API check at every boot (`registerBundles()`):** rejected. It would read Composer's metadata (about 800 KB) on
  every request, although `vendor/` changes only with a deploy.
- **A schema filter, a list of plugins or a catalog of table owners that keeps plugin tables out of generated
  migrations:** rejected. The core would have to know the plugins; a development rule and the review cover a risk
  that exists only in development.
- **Core migrations generated against a database with plugin tables (for example a copy of production):**
  rejected. The diff would depend on which plugin tables happen to exist.
- **Only a rule in the operations docs instead of a read-only mode:** rejected. The lock must be enforced by the
  server.
- **Draining all queues or managing messages per plugin:** rejected. It needs the worker and the scheduler handled
  separately, and a message left behind deletes no data; a removal checks only for known messages of the plugin.
- **The plugin as a fixed requirement of the application for good:** rejected. A core installation must work
  without ED data; until #2757 the requirement stays only so that no installation loses the plugin on an update.
- **An installation-specific Composer file outside the repository (`COMPOSER=composer.site.json`) for production:**
  rejected. It is a documented Composer feature but not a common deployment model; #2757 follows the standard model
  instead.
- **A vendor prefix (`CoisEdVisitBundle`, `@CoisEdVisit`, `cois_ed_visit:`):** rejected for now. Every template
  reference and the configuration would change without a second vendor in sight.
- **Route names `ed_visit_…` and commands `ed-visit:…`:** rejected. The plugin is an extension of the application,
  not a separate product, and operators would have to learn new commands.
- **Renaming the schema to `ed-visit`:** rejected. The identifier is stored in the database and in the exchange
  files of the hospitals; a rename needs a data migration and a new tool version.
- **Translation domains of the application as plugin API:** rejected. A renamed key in the application would break
  the plugin without a check.
- **Test helpers as a separate package:** rejected for now. Only one plugin uses them, and they are not protected.

## References

- Amends [037-encounter-case-hub-and-schema-plugins.md](037-encounter-case-hub-and-schema-plugins.md) (location of
  shipped plugins, plugin API), [046-maintenance-mode-by-flag-file.md](046-maintenance-mode-by-flag-file.md)
  (read-only maintenance mode) and [052-account-removal-by-pseudonymisation-in-place.md](052-account-removal-by-pseudonymisation-in-place.md)
  (personal data columns of plugins)
- [003-doctrine-messenger-transport.md](003-doctrine-messenger-transport.md),
  [029-encounter-import-lifecycle.md](029-encounter-import-lifecycle.md),
  [035-navigation-tree-and-contextual-sidebar.md](035-navigation-tree-and-contextual-sidebar.md),
  [053-platform-support-policy.md](053-platform-support-policy.md), [../extension-points.md](../extension-points.md)
- Amended by [061-application-installations-and-plugins.md](061-application-installations-and-plugins.md)
- Issues #2464, #2598, #2667, #2698, #2714, #2719, #2731, #2737, #2743, #2752, #2755, #2757, #2758
