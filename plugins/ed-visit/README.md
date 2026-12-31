# ED visits (`nplhse/cois-ed-visit`)

Plugin for Collaborative IVENA Statistics with the encounter schema `ed_visit`: emergency department visits with the
Manchester Triage System (MTS), their matching with IVENA allocations, and the analyses built on them
([ADR 037](../../docs/02-architecture/decisions/037-encounter-case-hub-and-schema-plugins.md), #1300). It is a
Composer package that requires the plugin API of the application (`nplhse/cois-plugin-api`) and ships the Symfony
bundle `EdVisitBundle` ([ADR 057](../../docs/02-architecture/decisions/057-plugins-as-separate-packages.md)).

Source systems such as ORBIS are import profiles of the exchange format `ed_visit`, not plugins of their own.

## Status

Since #1300 step 4 the bundle holds the ED visit code: schema, import, MTS catalog and curation, plausibility,
matching with review, swap and validation, visit pages, the course in the case file, the admin pages of the
catalog, the encounter analytics page under Statistics (Statistics page API) and the Stimulus controllers
`encounter-match-review` and `encounter-overview-chart`, its part of the data preparation tool
(`UI/DataPrep/EdVisitDataPrepContribution`, #1301, with its files in `data-prep/`), and the synthetic ED data (`src/DataFixtures`:
the sample data of an installation and `app:generate:encounter-files`). Its texts are in its own translation domain `EdVisit`; general
labels and labels of core data come from the domains of the application.

## Layout

Symfony bundle layout (ADR 037), not the context layout of the application:

| Path | Contents |
|---|---|
| `src/` | `Cois\Plugin\EdVisit\…` in the layers `Application`, `Domain`, `Infrastructure`, `UI` (as in `src/Encounter`), bundle class `EdVisitBundle` |
| `src/Domain/Entity/` | Doctrine mapping (attributes), registered by the bundle |
| `config/routes.php` | the controllers of `src/UI/Http/Controller/` (attribute routes), imported by the core's plugin route loader |
| `templates/` | Twig namespace `@EdVisit` |
| `data-prep/` | the `ed_visit` part of the data preparation tool: schema file, ORBIS MTS profile, schema module `js/ed-visit.js`, local map template and example (read through `EdVisitDataPrepContribution`; not served by AssetMapper) |
| `src/DataFixtures/`, `config/services_fixtures.php` | synthetic ED data, loaded only in dev, test and demo |
| `translations/` | translation domain `EdVisit` (EN and DE) |
| `config/services.php` | services, autowired and autoconfigured |
| `migrations/` | migrations of the plugin's own tables, namespace `Cois\Plugin\EdVisit\Migrations`, ordered by timestamp with the application's |
| `assets/`, `assets/controllers/` | AssetMapper path and Stimulus controllers, registered by the bundle |
| `tests/` | `Cois\Plugin\EdVisit\Tests\…`, run in the application kernel with the plugin's own `phpunit.dist.xml` |
| `docs/` | documentation of the plugin: [docs/README.md](docs/README.md) |

From the application the plugin uses only the [plugin API](../../docs/02-architecture/plugin-api.md).
`PluginBoundaryTest`, `PluginIntegrationSurfaceTest` and the plugin's `TranslationKeysTest` check it.

## Installation

The application requires the package from the Composer path repository `plugins/ed-visit` and enables
`EdVisitBundle` in `config/bundles.php` for all environments. Run the migrations after enabling it.

Without the bundle the application still boots and works: the encounter import offers the other registered
schemas (or is hidden without any), the data preparation tool lists only their contributions, the conflict page
shows candidates without a visit link, and the admin menu drops the MTS catalog. The tables stay, with their data.
Without the bundle no entity maps them, so `doctrine:migrations:diff` and `doctrine:schema:update` propose to
drop them (#1372): remove those statements from a generated migration, or drop the tables on purpose once the data
is no longer needed. The tests in
`tests/Encounter/Functional/WithoutEdVisit/` boot such a kernel (`tests/Support/Kernel/`);
`make check-without-ed-visit` installs a copy without the package itself ([development workflow](../../docs/03-development/development-workflow.md#install-without-the-ed-visit-plugin)).

## Configuration

The plugin has its own configuration `ed_visit:` (`EdVisitBundle::configure()`). The application sets no value, so
the defaults below apply. To change a value, create `config/packages/ed_visit.yaml` in the installation; a changed
matching value applies from the next matching run on, existing links stay. `bin/console config:dump-reference ed_visit`
shows every key with its limits.

| Key | Default | Meaning |
|-----|---------|---------|
| `matching.auto_accept_threshold` | 0.90 | Score from which a pair becomes an automatic link (ADR 030) |
| `matching.proposal_threshold` | 0.50 | Score from which a pair is proposed for review; not higher than the automatic threshold |
| `matching.pass1` | 20 / 45 min, age ±2 | Pass 1 (EMS arrivals): minutes before and after the IVENA arrival, largest age difference |
| `matching.pass2` | 30 / 90 min, age ±5 | Pass 2 (remaining allocations), same keys as pass 1 |
| `matching.carry_over_retention_days` | 90 | Days kept match decisions wait for a successful run after a reprocess (ADR 050) |
| `validation.score_bands` | 0.50, 0.70, 0.90, 0.99 | Lower bounds of the score bands in the validation report, strictly ascending |
| `validation.sample_size` | 20 | Default sample size per stratum and score band (1–200) |
| `plausibility.min_observations` | 10 | Observations a cell of the plausibility table needs before it gets learned points (ADR 033) |
| `plausibility.learning.smoothing` | 1.0 | Laplace pseudo count of the learning job |
| `plausibility.learning.shrinkage` | 10.0 | Pseudo observations of the seed points |
| `plausibility.learning.fold` | `alternating_days` | Split of the cross-fitted replay |

The services read them as the parameters `ed_visit.matching.*`, `ed_visit.validation.*` and
`ed_visit.plausibility.*`. The upload file retention and the version of the data preparation tool stay in the
application configuration `app.encounter`.

## Tests and checks

The tests run in the kernel of the application. From the plugin folder, with the application in `../..` (the
current layout) or in the folder that `APP` names:

```bash
make test
make phpstan
make cs
```

The application also runs the plugin tests (`make test PATH_ARG=plugins/ed-visit/tests`) and checks the plugin with
its own tool configuration until the plugin has its own repository (#2758).

## Compatibility

| Plugin version | Plugin API | Tested application versions |
|---|---|---|
| unreleased (in the application repository) | ^1.0 | 0.5 |

## Moving to its own repository

The plugin moves to the repository `nplhse/cois-ed-visit` in #2758 (ADR 057). What still ties it to the application
repository:

| Dependency | For a separate repository |
|---|---|
| Tables created by core migrations from before the split (`ed_visit`, `encounter_match`, `encounter_mts_*`, `encounter_plausibility_*`, `encounter_validation_*`, `encounter_suspected_duplicate`); new tables of the plugin are in `migrations/` | solved: `Version20261206161347` creates these 15 tables and their reference data when all of them are missing and changes nothing when they exist. It stops when only some exist. `OwnTablesMigrationTest` compares both ways. The plugin therefore works with an application that still creates the tables and with one that does not (#2755) |
| Test helpers of the application (`App\Tests\Support\…`) | not part of the plugin API; the plugin CI runs inside a checkout of the application |
| Tool configuration: the application's `psalm.xml`, Rector, twig-cs-fixer, ESLint and Prettier still cover the plugin | own configuration in the plugin repository |
| `.github/` of the plugin | runs only in its own repository |

`make check-without-ed-visit` shows that the application side already works without the package.
