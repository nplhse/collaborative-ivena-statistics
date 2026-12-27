# Development workflow

## Daily tasks

### Initialize the environment

```bash
composer setup-dev  # first setup with sample data; asks before it replaces an existing installation
make upgrade-dev    # update deps/schema; keeps existing DB (e.g. mirror DB)
```

First-time setup details: [../01-getting-started/local-setup.md](../01-getting-started/local-setup.md)

Data extract exports need the read-only role `app_ro`: a fresh database volume gets it, an existing one with
`make db-readonly-role`; then set `RESEARCH_DATABASE_URL` in `.env.local`
([export connection](../04-features/research/README.md#export-connection)).

### Work in a git worktree

A new worktree has no `vendor/`, no `node_modules/`, no local env files and cold caches for the code checks. `bin/worktree-init` takes all of that from an existing checkout, so checks and tests run right away:

```bash
git worktree add -b feature/my-topic ../my-topic origin/develop
bin/worktree-init ../my-topic
```

Branch from `origin/develop` for regular work, from `origin/main` only for a hotfix ([Branches, releases and hotfixes](#branches-releases-and-hotfixes)).

What it does, from the main checkout (or the checkout given as second argument):

| What | How |
|---|---|
| `.env.local`, `.env.*.local` | copied |
| Own test databases | `TEST_DATABASE_SUFFIX=_<worktree directory name>` set in the worktree's `.env.test.local` |
| `vendor/`, `node_modules/` | cloned (APFS clone on macOS, so no extra disk space), then synced with the worktree's lock files via `composer install` and, if `package-lock.json` differs, `npm ci` |
| Rector, PHP-CS-Fixer, twig-cs-fixer caches | copied; each tool re-checks only files that differ |
| PHPStan cache | copied once it lives in `var/cache/phpstan` |
| Psalm cache | not copied: it is tied to the checkout path |

Existing files in the worktree are kept; `--force` replaces them. The script is safe to run again. The caches help most when the source checkout is up to date.

Run the script as a normal user. As root (for example in a container), Composer disables its plugins in the non-interactive `composer install`, the install does not complete and the worktree has no usable `vendor/`. If it has to run as root, set `COMPOSER_ALLOW_SUPERUSER=1` for that call (`COMPOSER_ALLOW_SUPERUSER=1 bin/worktree-init ../my-topic`) (#2339).

The same steps apply to people and to coding agents that work in parallel worktrees.

A worktree shares the development database of its source checkout (from the copied `.env.local`), but has its own test databases. Test database names are `DATABASE_URL` from `.env` (or `.env.test.local`; the test environment does not read `.env.local`) plus `_test`, `TEST_DATABASE_SUFFIX` and, per ParaTest worker, `TEST_TOKEN`: in the worktree `../my-topic` that gives `app_test_my_topic`, and `app_test_my_topic1` … `4` for `make test-database`. In practice:

- Database tests in different worktrees run at the same time without resetting each other's databases. Foundry creates a missing test database and runs the migrations on the first run, so there is no setup step.
- Without `TEST_DATABASE_SUFFIX` (main checkout, a worktree not set up with `bin/worktree-init`, or a branch from before #1168) the test databases are the shared `app_test*`: do not run database tests in two such checkouts at the same time. Re-run `bin/worktree-init` on an older worktree to give it its own.
- Migrations from a branch change the shared development database; other checkouts then run against that schema. For an isolated development database, set another database name in the worktree's `.env.local`, then run `composer setup-dev` there.

Links built without a request, such as mail sent by the worker or URLs from console commands, use `DEFAULT_URI` (`http://127.0.0.1:8000` from `.env`). If you serve a worktree on another port, set `DEFAULT_URI` in the worktree's `.env.local`, otherwise those links point to the main checkout.

When the work is merged, remove the worktree together with its test databases:

```bash
bin/worktree-cleanup ../my-topic
```

It drops `app_test_my_topic` and the worker databases (`TEST_TOKEN` 1 to `PROCESSES`, default 4), then runs `git worktree remove`; the branch is kept. It refuses the main checkout, a worktree without its own suffix, a branch whose `doctrine.yaml` ignores the suffix, and a worktree with uncommitted changes. A worktree removed with plain `git worktree remove` (or by a tool) leaves its test databases behind. List them, with their size, and drop them (#1213):

```bash
bin/worktree-cleanup --orphans                           # dry run: lists what belongs to no existing worktree
bin/worktree-cleanup --orphans --force                   # drops those of removed worktrees (app_test_<suffix>…)
bin/worktree-cleanup --orphans --force --include-tokens  # also those of old manual TEST_TOKEN runs (app_test<topic>)
```

It connects to the maintenance database `postgres` of the test connection's server. It never drops the shared test databases (`app_test`, `app_test<number>`) or a database that starts with `app_test` plus the `TEST_DATABASE_SUFFIX` of an existing worktree, including that worktree's manual `TEST_TOKEN` runs. A database in use (tests running) is reported and skipped.

### Reset local runtime data

```bash
make purge   # clear assets, uploads, imports, logs; drop and recreate the DB; no fixtures
make reset   # like purge, then load demo fixtures (see [fixtures.md](fixtures.md))
```

### Run the demo environment

A separate `APP_ENV=demo` with its own database `app_demo` and synthetic data for presentations: `APP_ENV=demo composer setup-demo`, `make demo-start`, `make demo-consume`; `make demo-uninstall` removes it again. See [../05-operations/demo-environment.md](../05-operations/demo-environment.md).

### Start the local worker

Required for async import jobs and scheduled KPI aggregation:

```bash
make consume
```

Worker details: [../05-operations/messenger-workers.md](../05-operations/messenger-workers.md)

### Run tests

```bash
make test
make coverage
```

See [testing.md](testing.md).

### Checks, fixes and tests

Checks never change source code (they may write caches, compiled containers and reports). Only `make fix` changes code.

| Command | What it does | Changes code | Needs |
|---|---|---|---|
| `make lint` | Repository, Symfony config and code style checks (groups 1–3 below) | no | — |
| `make analyse` | PHPStan and Psalm (group 4) | no | — |
| `make check` | `lint`, `analyse` and `deptrac-strict`: every check, no tests | no | — |
| `make fix` | Swiss Knife, Rector, PHP-CS-Fixer, twig-cs-fixer, Prettier/ESLint | **yes** | — |
| `make test` | PHPUnit, see [testing.md](testing.md) | no | test database |
| `make test-unit` / `make test-database` | The two CI test groups via ParaTest | no | test database (only `test-database`) |
| `make ci` | `check`, then the complete test suite (slow, runs in GitHub Actions on every PR) | no | test database |
| `make audit` | `make audit-composer` (`composer audit --locked`, abandoned packages only reported) and `make audit-importmap` (`importmap:audit`, uses `GITHUB_TOKEN` when set); runs weekly in the Security Scan workflow, pull requests run only `audit-composer` | no | network |
| `make security` | Psalm taint analysis (`SARIF=results.sarif` writes a report) | no | — |
| `make ci-full` | `ci`, `audit` and `security` | no | test database, network |
| `make check-without-ed-visit` | Installs a temporary copy without the ED visit plugin and smoke-tests it (see below); CI runs it on every pull request | no | database server |

Console-based targets run `symfony console` when the Symfony CLI is installed and `php bin/console` otherwise (CI, cloud environments); set `CONSOLE='…'` to choose yourself (#2276). When you run a command yourself outside `make`, use `symfony console …` and `symfony php …` too if the CLI is installed: they expose the environment variables of the services that `compose.yaml` runs (database, Mailpit), which `php bin/console` does not see.

Day to day and before a pull request: `make check` and the tests of every context whose behaviour can change (`make test PATH_ARG=tests/<Context>`). The complete suite runs in GitHub Actions on every pull request; run `make ci` locally only for changes to central infrastructure or to reproduce a CI failure. `make check` stops at the first failing check; `make -k check` runs all of them and lists every failure.

`make fix` can change code behaviour (Rector, finalized classes) and touches every file the tools find, not only yours. Run it on purpose and review the diff. `make cs` and `make static-analysis` remain as aliases for `fix` and `analyse`. Until #850, `make ci` applied the fixes and ran no tests; use `make fix check` for that now.

The checks in the order of `make check`:

| # | Group | Check targets (fix variant) |
|---|---|---|
| 1 | Repository | `check-phpunit-suite-dirs`, `composer-validate`, `check-conflicts` |
| 2 | Symfony config | `lint-yaml` (syntax, and the schema, see below), `lint-container` (deprecations + `lint:container`), `check-config-reference` (`config/reference.php` current), `lint-xliff`, `lint-trans`, `lint-trans-address` (formal "Sie" in German texts), `lint-trans-keys` (no key defined twice in one file), `lint-templates` (Twig syntax) |
| 3 | Code style and refactoring | `swiss-knife-check` (`swiss-knife`), `rector-check` (`rector`), `lint-php` (`fix-php`), `lint-twig` (`fix-twig`, twig-cs-fixer), `lint-js` (`fix-js`; also runs the Node tests of the data preparation tool, `npm run test:js`) |
| 4 | Analysis | `phpstan` (with the project rules in `tests/PHPStan/Rules`: wall clock, see [testing.md](testing.md#time-in-code-and-tests), and `\SortDirection` instead of strings in `QueryBuilder::orderBy()`, #1738), `psalm` |
| 5 | Architecture | `deptrac-strict`: fails on violations outside the baseline, part of `make check` and CI since #1102 ([ADR 010](../02-architecture/decisions/010-architecture-guardrails-and-beta-scope.md), [deptrac.md](../02-architecture/deptrac.md)); `deptrac` prints the same report without failing |

`lint-yaml` also validates the YAML configuration against JSON schemas (#653, needs `opis/json-schema`): files in
`config/packages/` against `config/schema.json`, routes and services against the schemas Symfony ships. Symfony writes
`config/schema.json` whenever it builds a container in debug mode, so the console call of `lint-yaml` creates it in a
fresh checkout and in CI; it is not committed (`.gitignore`). The schema catches what the dev container never compiles,
for example a misspelled option in a `when@prod` block. It does not cover files without a schema (they only get the
syntax check) and `config/packages/app.yaml`: the schema has no node for the application's own `AppExtension`, so the
file is excluded and checked for syntax only; `AppConfiguration` validates it when the container is built (#2630).
Editors that understand the `# yaml-language-server: $schema=…` header of the config files use the same schemas.

Every target also runs on its own, for example `make phpstan` or `make lint-templates`. The Swiss Knife targets run without Xdebug and with a memory limit of 2 GB, because Swiss Knife parses all of `src`, `tests` and `plugins` at once (#2001); raise the limit in the `Makefile` if it runs out of memory again. Fix a failing check at its cause; do not regenerate `deptrac.baseline.yaml` or `phpstan-baseline.neon` to make it pass.

The Linting workflow (`.github/workflows/lint.yml`) calls these targets one step at a time, in this order, and runs every check even if an earlier one failed, so one run lists all problems. Add a new check as a make target first, then to its group in the `Makefile` and to the workflow at the same position. A green local run does not replace the results of the GitHub workflows.

The `Makefile` defines the commands: which tool runs with which options, which test suites belong together, where reports go. The workflows call those targets and provide everything around them: PHP, Node and extensions, the locked dependencies, Composer and tool caches, the PostgreSQL service and job environment (`APP_SECRET`, `DATABASE_URL`, `CONSOLE: php bin/console`, as CI has no Symfony CLI), compiled assets before the database tests, and the coverage, JUnit and SARIF uploads. The prod kernel smoke job keeps its own steps: it replaces `vendor/` with a `--no-dev` install, which should not happen in a development checkout.

Workflows pin every action to a full commit SHA with its release as a comment, for example
`uses: actions/checkout@<40-character sha> # v7.0.1`, so a moved or compromised tag cannot change what CI runs. Add new
actions the same way: resolve the release tag to its commit, and use the exact tag name in the comment, because
Dependabot reads it to find updates. Dependabot updates SHA and comment together and groups all action updates into
one weekly pull request against `develop` (`.github/dependabot.yml`).

Docker images in `compose.yaml` and `compose.override.yaml` carry a version tag, and Dependabot proposes their updates
weekly against `develop` as well (#1749). PostgreSQL is the exception: its tag names only the production major version
(ADR 053), so minor and patch releases arrive with a new image pull, and Dependabot ignores new major versions.

Tool caches live in `var/cache/` (`rector`, `phpstan`, `psalm`) and in `.php-cs-fixer.cache` / `.twig-cs-fixer.cache`;
CI caches the same paths. `make clear` removes the ones in `var/cache/`.

#### Install without the ED visit plugin

`make check-without-ed-visit` (`bin/check-without-ed-visit`, #1300) proves that the application installs and runs
without the package `nplhse/cois-ed-visit`. It copies the checkout (tracked and untracked files, plus `.env.local`,
`vendor/` and `assets/vendor/`) to a temporary directory and there:

1. removes the package with Composer (`composer.json`, `composer.lock`, the path repository and the plugin's test
   autoload) and drops the bundle from `config/bundles.php` and the plugin directories from `phpunit.dist.xml`;
2. checks that `Cois\Plugin\EdVisit\EdVisitBundle` is not loadable;
3. warms the prod cache, lints the prod and test containers and compiles the asset map;
4. migrates an empty test database `…_test_without_ed_visit` and validates the Doctrine mapping;
5. runs `tests/Encounter/Functional/WithoutEdVisit` and `NewImportControllerTest`: boot, import selection, allocation
   and closure imports, menus without dead links.

The directory and the database are removed at the end; `bin/check-without-ed-visit --keep` leaves both for
inspection (drop the database with `php bin/console doctrine:database:drop --env=test --force` in that directory).
It is not part of `make check`. The job "Without the ED visit plugin" of the workflow `tests.yml` runs it on every
pull request that changes code (#2890); run it locally before such a pull request when you change what the core needs
from the plugin.

### Definition of done for user interface changes

The rules are in the [design guidelines](design-guidelines.md). A change to the user interface is done when:

1. The plan named the task of the page and the reference, or the new pattern is explained.
2. The rendered result was checked in the scope that the [checklist](ui-review-checklist.md#how-to-use-it) defines for this
   kind of change.
3. The states that can occur exist: loading, empty, error, and each [data state](design-guidelines.md#data-states).
4. The changed parts break no MUST rule, and add no new deviation. Each deviation from a SHOULD rule has a reason. Older
   deviations on the same page are corrected in issues of their own.
5. New or changed components and their contracts are documented in [twig-components.md](twig-components.md), with a plugin
   API entry if needed.
6. `make check` passes.

### Translations

```bash
make trans-all      # extract EN for all app domains
make trans-de-all   # scaffold missing DE units
make lint-trans     # lint EN + DE catalogues
```

See [translations.md](translations.md) and [../06-reference/glossary-i18n-de.md](../06-reference/glossary-i18n-de.md).

### Aggregate admin KPIs

```bash
php bin/console app:kpi:aggregate --apply                 # last 30 days ending yesterday
php bin/console app:kpi:aggregate --days=1 --apply        # yesterday only
php bin/console app:kpi:aggregate --from=2026-06-01 --apply   # 2026-06-01 through yesterday
```

Details: [../04-features/kpi/kpi-aggregation.md](../04-features/kpi/kpi-aggregation.md)

#### Scheduled aggregation (Symfony Scheduler)

KPIs refresh every 6 hours via Symfony Scheduler. Each run aggregates **yesterday and today**.

Monthly submission reminders are triggered daily at 08:00 Europe/Berlin; emails are sent only on the first working day of each month (see [Monthly submission reminders](#monthly-submission-reminders) below).

The schedule is defined in `DefaultScheduleProvider` (KPI, reminders, and analytics contributions) and requires `make consume`.

**Diagnostics:**

```bash
php bin/console debug:scheduler
php bin/console messenger:stats
```

#### Monthly submission reminders

The scheduler triggers `SendMonthlySubmissionRemindersMessage` **daily at 08:00 Europe/Berlin**. Actual email dispatch happens only on the **first working day** of each month.

The reminder distinguishes two periods:

- **Upload month** — the calendar month before the send date (the data users are asked to upload).
- **Insights month** — one month before the upload month (the last complete reporting period used for KPIs and personalized statistics).
- **Twelve-month window** — the twelve months ending with the upload month, used for the allocation chart, the submission status (months with a successful import) and the longest gap. The month of the send date is not part of it, because it cannot have a submission yet (#1936).

Example: a reminder sent on 1 July 2026 requests a June upload, shows statistics for May, and its chart and submission status cover July 2025 – June 2026. Personalized reminders include a compact Notzuweisungen card in the clinical profile that links to the Monthly Report for that insights month.

Dispatch history is stored in `monthly_reminder_dispatch` (keyed by upload month). The reminder is sent as a notification (ADR 016): owners choose email and/or web or switch it off on the notification settings page; reminders that admins send by hand follow the same setting. See [the notification README](../04-features/notification/README.md#monthly-reminder).

**Local preview:**

```bash
php bin/console app:reminder:send --hospital=ID --apply
```

### Refresh cache and assets

```bash
make warmup   # does not touch the database
```

For schema changes on an existing database, prefer `make upgrade-dev` over `purge` or `reset`.

### Debug and look things up

When something fails, read `var/log/dev.log` and the profiler (`/_profiler` lists the last requests) before you change code.

Symfony's APIs change between versions. The application tells what exists in the installed version:

- `bin/console debug:autowiring <keyword>`: the services you can type-hint;
- `bin/console debug:autoconfiguration <keyword>`: the attributes and interfaces that make a class a command, a listener, a voter or a message handler;
- `bin/console debug:config <root key>`: the configuration as resolved;
- `bin/console debug:router`, `debug:container --env-vars`, `debug:messenger`, `debug:event-dispatcher`;
- `config/reference.php` and `config/schema.json`: every option of the installed bundles, with defaults;
- `vendor/symfony/<package>/CHANGELOG.md`: what each version added, deprecated or removed; read the recent sections before you use a component;
- the source and docblocks in `vendor/`, and https://symfony.com/doc/current/ switched to the version in `composer.json`.

The `debug:*` commands compile the container in debug mode. Use them in development, not in tests: the database tests run without the debug kernel ([testing.md](testing.md)). The `lint:*` checks run through `make check` (see [Checks, fixes and tests](#checks-fixes-and-tests)).

### Dependencies and platform versions

Which PHP, Symfony and PostgreSQL versions are supported and when they change is recorded in
[ADR 053](../02-architecture/decisions/053-platform-support-policy.md). This section describes how the constraints are written.

**Symfony.** All Symfony framework packages (the `symfony/*` components and bundles that carry the
framework's version number, such as `symfony/console` or `symfony/security-bundle`) use the same minor
version as `symfony/framework-bundle`, written as `8.2.*`. Packages with their own version line
(Symfony UX, `symfony/flex`, `symfony/maker-bundle`, `symfony/monolog-bundle`, polyfills) follow their
own releases.

- Add a new framework package with the project's minor version: `composer require symfony/foo:8.2.*`.
  Without a constraint Composer picks the newest release, which can be a newer minor.
- `extra.symfony.require` in `composer.json` holds the same minor version, so Flex also keeps framework
  packages that only come in as dependencies of other packages on it. Some of them (for example
  `symfony/http-foundation`, `symfony/http-kernel`, `symfony/security-core`) are also listed in `require`,
  after a Dependabot update had moved them to a newer minor as a side effect (#2494).
- Patch releases come through the weekly Dependabot pull request (`symfony` group). Its `ignore` entry for
  `symfony/*` blocks the next minor version, so Dependabot never raises framework packages to it one by one.
- A new Symfony minor or major version is a task of its own (for 8.2: #654). It raises all framework
  packages, `extra.symfony.require` and the Dependabot `ignore` entry together, follows the upgrade notes,
  reviews the Flex recipes and runs the complete suite.

**Other dependencies.** The same applies to every package: a new minor or major version that needs code or
configuration changes (for example PHPUnit, Psalm, ApexCharts) is its own issue and pull request, not a
side effect of another change. Packages that are released together (Doctrine, scheb/2fa, PHPStan and its
extensions, Psalm and its plugins) stay on matching versions.

**Importmap packages.** Dependabot does not read `importmap.php`, so its packages are updated by hand (#2466). Every
Sunday the job `importmap-outdated` in the Security Scan workflow keeps one issue, "Outdated importmap packages", in step
with `importmap:outdated` and closes it once nothing is outdated (#1749). Packages that stay behind on purpose are
listed with their reason in `.github/scripts/report-outdated-importmap.sh`; today that is `bignumber.js` (see step 3).
`importmap:outdated` and `importmap:update` withhold versions that were published less than 7 days ago
(`minimum_release_age` in `config/packages/asset_mapper.yaml`, #648).

1. `bin/console importmap:outdated` lists the packages with a newer release.
2. Change the versions in `importmap.php` by hand and run `bin/console importmap:install`. Do not use
   `importmap:update`: it rewrites the file in alphabetical order and drops its comments.
3. Keep packages that ship together on one version (`@sentry/*`, `@turf/*`, `apexcharts` and
   `apexcharts/core`, the Tabler JS and CSS entries). A dependency that its parent package does not allow at the
   newest major version (for example `bignumber.js`, which `polyclip-ts` requires as `^9`) gets the newest
   allowed version instead.
4. Read the release notes for changes to markup, CSS or the options the application uses, and check the affected
   pages in light and dark mode. A major version, or a minor version that needs code changes, gets its own pull
   request.
5. `make audit` (also run weekly) reports known advisories for the locked versions.

**Platform versions.** PHP, PostgreSQL and Node are defined by `composer.json` (`require.php`),
`compose.yaml` and the GitHub workflows; do not copy the numbers into other files. Local setups,
worktrees and the cloud environments of coding agents use the same major versions. If an environment
differs (for example an older `psql` client or a missing coverage driver), say so in your report instead
of working around it.

### Keep `config/reference.php` current

`config/reference.php` holds the array shapes for PHP configuration (IDE autocompletion, static analysis). Symfony generates it and [recommends committing it](https://symfony.com/blog/new-in-symfony-7-4-better-php-configuration); the framework-bundle recipe deliberately does not ignore it ([symfony/recipes#1560](https://github.com/symfony/recipes/issues/1560)). It stays tracked here.

- Symfony rewrites it whenever a debug container is compiled: `cache:clear` or `cache:warmup` in `dev` or `test`, and therefore also `composer install` and `make upgrade-dev`. `demo` and `prod` run without debug and do not touch it.
- The content does not depend on the environment: it covers every bundle and every environment from `config/bundles.php`. It changes when bundles are added or removed, when a new environment appears, or when a dependency update changes a bundle's configuration tree.
- Regenerate it (`php bin/console cache:clear`) and commit it in the same pull request whenever you change `composer.lock`, `config/bundles.php` or add an environment.
- Dependabot pull requests cannot regenerate it, so after dependency updates the file is often out of date and shows up as a diff in the next checkout. Do not discard that diff: commit it as its own commit, `chore(config): regenerate config/reference.php`, in your pull request.
- `make check-config-reference` (part of `make check` and the Linting workflow) compiles a debug container in a temporary cache directory, compares the generated file with the committed one and restores the committed file. A Dependabot pull request that changes a bundle's configuration tree therefore fails until that commit is added to it.
- Never edit it by hand. PHPStan skips it (`excludePaths` in `phpstan.dist.neon`).

### Configuration root keys

Symfony 8.2 registers one bundle per component. A component with its own bundle is configured under its own root key, not below `framework:` (#648). Examples: `messenger:`, `scheduler:`, `mailer:`, `notifier:`, `rate_limiter:`, `cache:`, `router:`, `asset_mapper:`, `html_sanitizer:`, `property_info:`, `validation:` and `translation:` (formerly `framework.translator`). `php bin/console debug:config` lists all root keys.

`framework:` keeps only what belongs to FrameworkBundle itself, because these settings have no bundle of their own: `secret`, `default_locale`, `enabled_locales`, `session`, `csrf_protection`, `form`, `test` and `profiler`. New configuration follows the same rule; the old `framework.*` keys still work as aliases, but are not used here.

### Migrations

```bash
make upgrade-dev
# or manually:
php bin/console doctrine:migrations:migrate --no-interaction
```

New migrations:

- Generate them with `php bin/console doctrine:migrations:diff` (or `make:migration`) and review the SQL.
  - Tables that a context manages with DBAL only, without an entity, are hidden from the diff by a schema filter (#1372). Register a new one through `DbalManagedTablesInterface` in its context; never register a table an entity maps. `SchemaDiffDropsNoTableTest` fails while a table is neither mapped nor registered.
  - Mapping and migrations describe the same schema (#1398): `MappingMatchesMigrationsTest` fails while the diff against the migrated test database is not empty. Name indexes in the mapping (`#[ORM\Index(name: …)]`) when a migration creates them under a readable name, and write partial index conditions in the form PostgreSQL stores them (`pg_get_expr`); otherwise the diff proposes to drop and recreate them.
  - Generate a migration with the plugin configuration that fits its target state ([ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md#migrations-and-reinstallation)). This rule is binding:
    - **Core migrations** in a core-only environment: no optional plugin installed or registered, and a database that holds the core schema only, without tables left by a removed plugin. A local copy of the production database still holds plugin tables and is not suitable for generating core migrations, also when the plugin package was removed; use it for development and integration tests only.
    - **Plugin migrations** in the plugin's development environment: the application with the plugin linked and its Doctrine mapping registered, with the plugin's namespace (next point).
    - Without a plugin, its tables are unmapped and the diff proposes to drop them. Until the migration baseline of #2755, core migrations also created the tables of the ED visit plugin (`ed_visit`, `encounter_match`, `encounter_mts_*`, `encounter_plausibility_*`, `encounter_validation_*`, `encounter_suspected_duplicate`); remove the statements that drop them from a generated core migration.
    - While the ED visit plugin is still part of this repository (#2464), it is installed in every environment; generate core migrations with it installed and keep only the core changes.
  - Without `--namespace`, the diff writes a core migration into `migrations/` (`DoctrineMigrations`). For a plugin migration, pass its namespace, for example `--namespace='Cois\Plugin\EdVisit\Migrations'`, and keep only the plugin's changes in it (#1725).
- Name the version with the actual current time, `Version<YYYYMMDDHHMMSS>` (`date '+%Y%m%d%H%M%S'`), never a rounded value such as `Version20261014190000`. If you rename one that already ran locally, update `doctrine_migration_versions` too. File name and class name must be the same (`DoctrineMigrationCatalogTest` compares them); Doctrine records and orders the class name, so renaming only a file that does not match its class changes nothing for existing installations (#1898).
- Never edit a migration that is already on `develop` (or on `main`); add a new one instead. Other checkouts and the next release already depend on it.
- Migrations run in the order of the timestamp in their class name, across namespaces (`TimestampMigrationComparator`, ADR 037), so that migrations of encounter schema bundles run after the core migrations they build on; equal timestamps are ordered by the full class name. A migration whose class name does not end in `Version<YYYYMMDDHHMMSS>` is refused. A bundle migration may only build on core migrations with an older timestamp.

## Branches, releases and hotfixes

The project follows Gitflow with `main` as the default branch ([ADR 024](../02-architecture/decisions/024-gitflow-with-main-as-default-branch.md)). `main` holds the released state; regular work goes to `develop`.

| Branch | From | Pull request into |
|---|---|---|
| `feature/*`, `fix/*`, `docs/*`, … | `develop` | `develop` |
| integration branch `feature/<topic>` | `develop` | `develop` (steps: into the integration branch) |
| `release/<version>` | `develop` | `main`, then `main` back into `develop` |
| `hotfix/<version>` | `main` | `main`, then `main` back into `develop` |
| `docs/*`, documentation only | `main` | `main`, then `main` back into `develop` |

- Every change goes through a pull request; nothing is pushed directly to `main` or `develop`.
- GitHub proposes `main` as the base. Open regular pull requests with `gh pr create --base develop`. A pull request with the wrong base can be moved to `develop` with *Edit* on the pull request. Direct pushes to `main` and `develop` are blocked by the GitHub rulesets; which pull requests go into `main` is the maintainer's decision.
- **Documentation on `main`:** a fix to docs that describe the released state (README, `AGENTS.md`, `CONTRIBUTING.md`, `SECURITY.md`, operations guides, …) may go to `main` without a release: branch `docs/<topic>` from `origin/main`, change only Markdown files and `docs/**`, open the pull request into `main`, then merge `main` back into `develop` through a pull request. No version bump and no tag; the next release lists the pull request in its changelog. Docs for behaviour that is not released yet go to `develop` with the change.
- Merge with merge commits. Never rebase or force-push `main`, `develop`, `release/*`, `hotfix/*` or an integration branch.
- Pull requests do not edit `CHANGELOG.md`; the section is written on the release or hotfix branch ([Changelog](#changelog)).
- Larger issues keep the integration branch with one pull request per step. The integration branch starts from `develop`; its final pull request into `develop` closes the issue.

### Releases

Release `0.3-beta` as an example. Every step on the release branch is a pull request into `release/0.3-beta`; the branch only takes fixes, version and docs, no new features.

1. **Milestone:** no open issues or pull requests left in the milestone; move what does not make it. Check that the
   ["What's new for you" card](../04-features/onboarding/whats-new.md#adding-a-release) lists the release's
   user-facing features and its migration records the installation, or that the release deliberately has no card.
2. **Branch:** create `release/0.3-beta` from `origin/develop` and push it.
3. **Version:** set `APP_VERSION` in `src/Kernel.php` to the new version and `version` in `composer.json` to the same version without the `v`, with three numbers, for example `v0.5.0` and `0.5.0` (`PluginApiCheckTest` checks both, [plugin-api.md](../02-architecture/plugin-api.md#version)). Refresh the content hash of `composer.lock` (`composer update --lock`) and set the application range in `plugins/ed-visit/composer.json` to the new version, for example `~0.5.0`. The version feeds the footer, the health check, the Sentry release and the version check of plugins. **Plugin API:** compare the signature snapshot with the last release (`git diff <tag> -- tests/Plugin/Unit/Architecture/plugin-api.snapshot`), check that every change has an entry under "Unreleased" in [plugin-api.md](../02-architecture/plugin-api.md#changelog), and raise `Kernel::PLUGIN_API_VERSION` and `provide` in `composer.json` once if there are entries: major if one of them is incompatible, minor otherwise. Rename "Unreleased" to the new version. Exception for v0.5.0-beta: the plugin API is set to 1.0.0 and counting starts from there, so the version is not raised, and the entries under "Unreleased" become part of 1.0.0.
4. **Changelog:** write the `## [0.3-beta] - <date>` section ([Changelog](#changelog)), with a short summary and, if needed, a link to the upgrade guide.
5. **Upgrade guide:** add a section for the new version to [upgrading.md](../05-operations/upgrading.md) (configuration changes, preconditions, one-time commands), or state that none are needed. Test the upgrade on a copy of the production data with `bin/ops/upgrade-test.sh` ([upgrade test](../05-operations/backup-restore.md#upgrade-test-on-a-copy-of-production)) and fix what it finds on the release branch.
6. **Security policy:** update the supported versions in [SECURITY.md](../../SECURITY.md).
7. **Roadmap:** in [roadmap.md](../roadmap.md), move the finished phase to "Looking back" with a short summary, update the status table and adjust the outlook if the plan for later phases has changed.
8. **Security audit:** run the pre-release security review and `make audit`; fix findings on the release branch or record follow-up issues. Also summarise the deprecation notices production logged since the last release, `jq -r .message <deploy_path>/current/var/log/deprecation-*.log | sort | uniq -c | sort -rn` ([log locations](../05-operations/deployment.md)), and record an issue for each one our code causes (#1738).
9. **Pull request into `main`:** open `release/0.3-beta` → `main` and wait until the GitHub checks are green.
10. **Release notes:** create a draft GitHub release `v0.3-beta` (pre-release during the beta) with target `main`. Generate the notes from the changelog section, point links into `docs/` at the tag (`blob/v0.3-beta/docs/…`) and add a full-changelog compare link. Review the order and wording of the entries.
11. **Merge and publish:** merge the pull request into `main`, then publish the draft. Publishing creates the tag on the merge commit. Do not create the tag by hand or before the merge, and never move a published tag: Packagist keeps the first commit it saw for a version ([version immutability](https://packagist.org/about/version-immutability)). If a published tag is wrong, release a new version number (#3108).
12. **Packagist:** a few minutes later, check that the new version is on Packagist with the commit of the tag. Both commands must show the same commit; the first one also shows the description, keywords and homepage of the package page:

    ```bash
    composer show --all nplhse/collaborative-ivena-statistics v0.3-beta
    git ls-remote origin refs/tags/v0.3-beta
    ```

13. **Back-merge:** open a pull request `main` → `develop` and merge it, so `develop` contains the version, the changelog and every fix from the release branch. In the pull request, check that `version` in `composer.json` is `APP_VERSION` without the `v`; if not, set it there and refresh the content hash of `composer.lock` (`composer update --lock`). `PluginApiCheckTest` fails while the two differ.
14. **Deploy** `main` and follow the upgrade guide on the server.

### Hotfixes

A hotfix fixes the released version: a security problem or a critical bug that cannot wait for the next release. During the beta only the latest beta gets hotfixes ([SECURITY.md](../../SECURITY.md)).

1. Create `hotfix/0.2.1-beta` from `origin/main`.
2. Fix with a test, as small as possible. Bump `APP_VERSION` to `v0.2.1-beta` and `version` in `composer.json` to `0.2.1-beta` (with the content hash of `composer.lock`), and add a `## [0.2.1-beta] - <date>` section to the changelog.
   Until v0.5-beta is released, `main` has no `version` in `composer.json` (#2884): the hotfix bumps only `APP_VERSION`, and the back-merge sets `version` on `develop` (release step 13).
3. Open the pull request into `main`, then follow steps 10 to 14 of the release checklist with `v0.2.1-beta`.
4. If a release branch is open, also merge the hotfix into it, or make sure the back-merge into `develop` reaches it.

**Dependabot security updates** open pull requests against `main` with the labels `security` and `hotfix`. Decide per pull request:

- The dependency reaches production: create a hotfix branch from `main`, change the Dependabot pull request's base to it, merge it there and continue with step 2.
- Development-only dependency or no runtime impact: close it; the next version update on `develop` brings the fix.

### Changelog

[CHANGELOG.md](../../CHANGELOG.md) follows Keep a Changelog. Each release or hotfix section is written once, on its branch, from the pull requests merged since the previous tag:

```bash
gh pr list --state merged --search "merged:>=<date of the previous tag>" --limit 500 \
  --json number,title,baseRefName,author,mergedAt
```

- Group the entries by the Conventional Commits type of the pull request title: Features, Bug fixes, Performance, Refactoring, Documentation, Tests, Build, Continuous integration, Chores, Dependencies, Merges.
- One line per pull request: scope in bold, description capitalised, link to the pull request, for example ``- **import:** Skip empty rows (#123) ([#124](…/pull/124))``.
- Step pull requests into an integration branch are nested below the pull request that merged the integration branch.
- Dependabot updates are one line with the count and all links; back-merges and merges of `develop` into integration branches are one line under Merges.
- Update the compare links at the bottom of the file.

## Tips

- In `dev`, mail is processed synchronously; import jobs stay asynchronous.
- Local mail UI: start Mailpit with `docker compose up -d mailer`, then open http://127.0.0.1:8025.
- For queue problems, see [../05-operations/troubleshooting.md](../05-operations/troubleshooting.md).

## Related documentation

- Setup: [../01-getting-started/local-setup.md](../01-getting-started/local-setup.md)
- Testing: [testing.md](testing.md)
- Import: [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md)
- Fixtures: [fixtures.md](fixtures.md)
- Troubleshooting: [../05-operations/troubleshooting.md](../05-operations/troubleshooting.md)
