# ADR 061: Application, installations and plugins

**Status:** accepted (2026-12-29). Implementation with application 0.6.0: #2757, #2758.

## Context

The application is its own Composer root project. An operator who adds a plugin or changes the configuration edits files
that belong to the application: `composer.json`, `composer.lock` and `config/bundles.php`. The next update overwrites
these changes, or the operator merges them by hand.

ADR 057 made plugins separate Composer packages. It left open how an installation is built, configured and updated
(#2757). Our production is deployed from the application repository, which therefore holds a deployment for one server.

A feasibility test in December 2026 ran v0.5.0-beta as a package in `vendor/` of a small project, together with the ED
visit plugin. After changes to a few paths, the project had the same 732 routes and 180 commands as today. Configuration
overrides, service decoration, own templates, storing secrets in the Symfony vault and building the container of the
demo environment worked too. The test did not cover a database, rendered pages of the application or a deployment.

## Decision

### Responsibilities

- **Symfony** is the technical framework.
- **COIS** provides the core domain functionality.
- **Plugins** provide optional domain-specific extensions.
- **An installation** composes and configures the application and its plugins.
- **The project template** is the minimal start of an installation.

### Design principles

The application stays as close as possible to the conventions of Symfony and Composer. A developer or operator who knows
Symfony finds their way in an installation without learning a system of our own.

- Where Symfony, Composer or Doctrine have a suitable mechanism, we use it: Composer for installation and dependencies,
  bundles for plugins, the Symfony configuration, dependency injection and service decoration, events and service tags,
  Messenger for background work, the secrets support of Symfony, Doctrine migrations and fixtures.
- Abstractions and extension points of our own exist only where they add something specific to the application, for
  example encounter matching or contributions to statistics in the plugin API.
- COIS does not become a framework inside Symfony.

### Repositories

| Repository | Content | Visibility |
|---|---|---|
| `collaborative-ivena-statistics` | the application: code, default configuration, migrations, assets, tests, general docs | public |
| `cois-ed-visit` | the ED visit plugin | public |
| `cois-project` | project template | public |
| `versorgungsforschung.io` | our installation: application, ED visit plugin, own configuration, deployment | private |

The application contains and requires no plugin. Its package keeps its name. Its repository still runs on its own, but
only for development and tests.

### Installation and project template

- Every installation starts with `composer create-project` of the project template: our production, other operators, the
  demo and trying it out. The application itself is no longer documented as a project to install.
- An installation is a regular Symfony project. It owns its `composer.json`, its `composer.lock` and its configuration,
  and can add services, templates, bundles and plugins with the usual mechanisms. Nothing in `vendor/` is edited.
- The template contains only the code that joins the parts: an empty kernel class that extends the kernel of the
  application, the entry points, the asset setup and Composer scripts. It contains no application logic and follows the Symfony directory structure.
- The steps of a setup are implemented in the application. The scripts of an installation only call its commands, so
  that a change of these steps needs no change in existing installations.
- The application finds its own files independently of the project directory. The project directory, including `var/`,
  belongs to the installation.
- Templates of the application stay internal. An installation can add its own templates; replacing templates of the
  application is not covered by a compatibility promise.

The template declares only the direct requirements for the start: the application and the few packages that the
installation or the demo needs itself. All other runtime dependencies come from the application and the plugins. The
template contains no `composer.lock`. Composer resolves the dependencies when an installation is created, and the lock
file created then belongs to the installation. The template changes only when its own requirements or files change.

The template is used once. It is not a dependency of the installation, and `composer update` does not apply later
changes of the template. This is accepted, because the files are few and stable. When a new application version needs a
change in an installation, the upgrade notes describe it. We build no template updater and no installation manager.

### Configuration

- The kernel of the application loads its own bundles, default configuration and routes, then those in `config/` of the
  installation. The kernel of an installation inherits this and stays empty. Its `config/bundles.php` lists only the
  bundles it adds, and its `config/` holds only its own values. The docs state that all other values come from the
  application, because no file of the installation shows it.
- Symfony merges the files. We add no merge rules of our own. The result depends on the definition of each option: most
  single values are replaced, some lists are extended, others are replaced as a whole, and some options cannot be set
  twice. The docs describe the supported options and name the cases that are not obvious.
- Regular configuration belongs in configuration files. Environment variables are for values that differ between
  environments or are secret. Not every option gets an environment variable.
- **Security configuration:** we use the native mechanisms of Symfony, and integration tests cover the security
  invariants that matter. The aim is protection against mistakes, not against an operator who controls the installation.
  In Symfony 8.2, a second definition of `security.access_control` and new firewalls in a second file are refused.
  Options of an existing firewall can be changed, and an own entry for `ROLE_ADMIN` in the role hierarchy replaces the
  roles that the application assigns to it. This behaviour can differ in other Symfony versions.
- **Messenger transports** can be changed, but Doctrine is the only supported transport for now, because several
  functions read its queue table directly.
  - Support for other transports is optional. #3500 reduces the coupling, if possible before 1.0, and is no condition
    for 1.0.
  - The safe handling of a transport that cannot be inspected is required from v0.6 on (#3501): monitoring and health
    checks show an unknown or limited state, and an operation that needs a check of the queues, for example a restore,
    is refused.

### Secrets

- Unencrypted secrets are never committed. They can stay in environment variables or `.env.local`.
- An installation can use the Symfony secrets vault. The encrypted secrets may be part of a private installation
  repository. The private decryption key is stored and transferred separately.
- An environment variable, also one from a `.env` file, takes precedence over the vault.
- Our long-term aim is a private repository that can be cloned and deployed after adding the decryption key and the
  external credentials. Moving our secrets into the vault is not part of v0.6.

### Dependencies and updates

Composer uses only the lock file of the root project. The lock files of the application and the plugins have no effect
in an installation.

- The constraints in the `composer.json` of the application are a conscious decision about compatibility, made for each
  dependency. They do not mirror the lock file. A central dependency can be limited to one minor version (`8.2.*`),
  others can allow a wider SemVer range. There is no general rule for all dependencies.
- The `composer.lock` of the application records the versions used for development, tests and the release, and is the
  reference for that release.
- The application, each plugin and our installation maintain their own dependencies and tested versions. Only the
  installation defines the combination of application, plugins and configuration that is used.
- The `composer.lock` of an installation defines what is deployed.
- An update names the packages it is about, for example the application, and changes other packages only where necessary
  (`composer update <package>` with `--with-dependencies` and `--minimal-changes`). General and security updates of
  dependencies are separate tasks.
- The change of the lock file is reviewed before a deployment, also when a plugin is added or removed. Differences from
  the tested versions of the application release are a conscious decision.
- A deployment runs `composer install` with the committed lock file. Dependencies are never resolved on the server.

We do not pin all dependencies exactly. This would block plugins and operators and delay security updates.

**Dependabot** stays in use. Updates within a supported range change only the lock file and go through the existing
workflow. A wider range is a decision of its own and is reviewed as such. By default, Dependabot treats the application
as a project and raises the constraint with every update, so its `versioning-strategy` becomes `increase-if-necessary`.

**Allowed is not the same as tested.** Until 1.0 the ED visit plugin allows `>=0.6.0-beta <1.0` of the application, and
the plugin API version (ADR 057) blocks known incompatible combinations. Only the combinations that ran in CI are
tested. The wide range is no promise of compatibility. In addition to the tests with the committed lock file, CI tests
the application regularly or before a release with newly resolved dependencies within the supported ranges. One such run
is sufficient; there is no matrix of dependency versions.

### Plugins in an installation

A plugin is added with `composer require` and registered as a bundle. The setup of the installation then runs its
migrations and builds its assets, and `app:plugin:status --strict` checks the result. The plugin works with its default
configuration and brings the reference data it needs with its migrations.

### Regular installation and sample data

- A regular installation has the database structure and the required reference data, but no synthetic cases. The
  operator adds master data and imports.
- **The environment** decides how the application behaves. **A command** decides whether synthetic data is created. A
  development installation can be empty. The demo environment runs without debug mode, close to production, and keeps
  the isolation of ADR 023.
- The sample data of the application stays a set of Doctrine fixtures. Number of hospitals, period and volume can be
  chosen with the existing profiles.
- Sample data needs development packages. Composer does not install `require-dev` of the application or a plugin in an
  installation, so the project template lists the packages the demo needs. The fixture classes of the application and
  the plugins are part of the regular autoloading and are registered as services only in the environments `dev`, `test`
  and `demo`. A production installation without development packages is complete.
- The template lists only the packages that the demo of the application needs. It does not change for a new plugin. When
  a plugin needs more packages for its sample data, the plugin documents them, and the operator adds them with
  `composer require --dev`. The plugin works in production without them.

### Sample data of plugins

After the application has created its sample data, it dispatches the Symfony event `SampleDataGenerated`. A plugin can
listen to it and add matching data. This is optional: a plugin may add nothing or only part of the period, the hospitals
or the cases. The application does not know which plugins listen, and there is no registry.

**The order** is the same for every setup with sample data:

1. The application creates its sample data, or the data exists already.
2. It dispatches the event.
3. The plugins add their data, including the processing that belongs to it.
4. The application updates the affected statistics once, for all data together. A plugin starts no full rebuild.
5. The command reports success. The data and its statistics can be used at once.

**A plugin can be added to an existing demo.** Its contribution then runs for the existing data, without loading the
fixtures of the application again (`app:fixtures:load-plugins`). The same event is used. For this case and for the demo
wizard, it is sufficient to update only the affected statistics.

**The event** describes the available sample data: the hospitals, the period, the profile or volume, the seed and an
output for progress messages. It is a description, not an order to cover everything. It does not assume a complete demo.
The demo wizard (`app:demo:hospital:create`) can therefore dispatch the same event for one hospital, and a listener
works only for the hospitals and the period of the event. The integration of the wizard may follow after v0.6. The event
is an addition to the fixture API.

**A plugin that adds sample data keeps these rules:**

- It adds its own data and does not change data of the application or of other plugins. Roles and grants that a demo
  user needs to see the pages of the plugin are part of its contribution.
- Its data is synthetic, contains no real cases and fits the data of the application as far as possible.
- Processing that belongs to the data, for example the matching of ED visits, is part of the contribution. The update of
  the statistics is not.
- It needs no network. Dependencies on other plugins are declared in its `composer.json`.
- It reports what it created, and the contribution is tested.

**Repetition and errors:**

- A completed contribution can run again without duplicates. An interrupted one can run again and complete.
- Some existing records are no proof that a contribution is complete. How the plugin recognises this is its own
  responsibility. The application gets no progress tracker for it.
- An error stops the command with a failure. An incomplete setup is never reported as successful. This includes a
  contribution that was requested but cannot run because a package is missing: the message names the package.

**Reproducibility** applies to the same input, parameters, seed and generator version, not across versions. A plugin
derives its own random streams from the common seed. The fixture API already offers this. Another plugin or another
order of the listeners then does not change its data.

For the ED visit plugin, data that is extensive, representative and consistent is a goal of its own. It is no rule for
other plugins.

### Protection of existing data

`APP_ENV=dev` does not prove that a database holds only synthetic data: development databases can be copies of
production. A database without real imports is not safe to clear either. It can hold users, master data, configuration
or real data of a plugin. The protection therefore depends on the operation:

| Operation | Protection |
|---|---|
| First setup of an empty database | none needed, nothing can be lost |
| Loading the fixtures again (deletes everything) | explicit approval for every database that is not empty; outside the demo always refused when it holds real imports |
| Adding synthetic data of the application | deletes nothing; only for the chosen hospitals and period, not where real imports exist |
| Adding synthetic data of a plugin | deletes nothing; only within the scope of the event, not where the hospital has real data in the period |

- The existing protection is reused and extended only where it has gaps: the guard of ADR 023, which accepts only a
  local demo database, the question before sample data replaces an installation, and the recognition of real imports in
  the generator.
- `app:fixtures:load` loads the sample data and its statistics. It runs the check first and is the command that the scripts
  of an installation call. `make purge` and `make reset` run the same check with `app:database:confirm-reset`.
- The purge of a fixture load refuses real imports itself, also when `doctrine:fixtures:load` is called directly. A
  direct call without interaction deletes a database without real imports without a question: this is the behaviour of
  Doctrine, and we do not change it.
- `app:dev:reset-operational-data` is not covered. Deleting operational data, also in a copy of production, is its
  purpose.
- A regular installation needs no command of ours: the scripts call the commands of Doctrine and AssetMapper.
- The approval can be given as a question or, for CI and the regular reset of a demo, as an explicit command line
  option. A run without interaction alone is no approval. The option replaces only the question. It never skips the
  checks, so a development database with real imports stays protected.
- The demo is the exception for real imports: there, the approval is sufficient. Every uploaded file counts as a real
  import, also a synthetic one from a presentation, and would block the regular reset. The guard of ADR 023 already
  makes sure that the demo uses only a local demo database. The reset therefore also deletes real exports that were
  loaded into the demo.

### Tests across the repositories

CI builds a complete installation from the project template. Existing workflows are extended; there is no orchestration
of its own.

- **Three states are tested:** published packages, the current development state of the repositories, and the exact
  combination that is about to be released.
- **These installations are covered:** regular and demo, production without development packages, and typical
  configuration overrides. Changed dependency versions are part of these checks.
- **Plugins are not covered here.** The application and the project template do not depend on a certain plugin, and
  neither do their checks. A plugin tests in its own repository that it works with the application.
- The check renders pages, serves assets and uses a database. A kernel that boots is not sufficient, because a missing
  template or path can fail without an error.
- The first release is also tested with packages as Composer distributes them, not only with local checkouts.

### Deployment

- Deployment belongs to the installation. The application documents the steps of an update in general terms and contains
  no Deployer recipe and no server details.
- **Trial deployment:** it is fully separated from production and must not affect its data, its background processes or
  its users.
- **Rollback:** an unchanged schema makes a rollback simple but does not prove it. A rollback is validated, including
  the worker, before we rely on it.
- **The first switch** of our production to its own installation keeps the data and the configuration. It is no new
  installation. A backup and a validated rollback are required. The steps are described in the implementation issue.

### Scope of v0.6-beta

- v0.6-beta contains the separation and the changes it needs in the installation lifecycle, the configuration, the setup
  and the creation of sample data. It changes no database schema and no existing plugin contract in its meaning.
- The migration baseline (#2755) and the removal of plugin data (#2752) follow in v0.7-beta. Until then an installation
  without the ED visit plugin has its unused tables and the MTS reference data. This interim state is accepted and
  documented.
- **Tables of the ED visit plugin:** from its first release on, the plugin creates its tables and reference data itself
  when they are missing. When they exist, it leaves them unchanged. The same plugin version therefore works with
  application 0.6, which still creates these tables, and with 0.7, which does not. The baseline only cleans up the
  migrations of the application.
- The application is released first, then the plugin, the project template and our installation. The combination is
  tested before the first release.
- Until the switch, production stays on v0.5.x and receives hotfixes from the application repository.

### Relation to other ADRs

- **ADR 057** is amended in the ownership and the lifecycle of an installation: the installation, not the application,
  decides which plugins and versions it uses, and it is what gets deployed. Release order, minimum version and the scope
  of v0.6 change as a result.
- **ADR 023** stays valid. The demo becomes an installation of its own and shows ED data only with the plugin.
- **ADR 037 and ADR 059** and their contracts for plugins do not change.

## Consequences

**Positive**

- An update keeps the plugins and the configuration of an installation.
- There is one way to install the application, the same for our production and other operators.
- A change of a plugin or of our configuration needs no release of the application.
- Knowledge of Symfony and Composer is sufficient to run and extend an installation.

**Negative**

- Four repositories have to be maintained, and a change of the application reaches production in two steps.
- An installation can run with package versions that the application was not tested with. A new installation starts with
  the newest allowed versions. Deliberate constraints and the CI runs limit this risk.
- Existing installations do not receive changes of the project template automatically.
- Renaming a configuration option or parameter can break installations. #2667 decides how far these are protected.
- Demos can differ in how much data their plugins show.

## Alternatives

- **Keep the current model:** rejected. Updates conflict with plugins and own configuration.
- **A fork per installation:** rejected. Every update is a merge.
- **Only a separate deployment repository:** rejected. It needs a mechanism of our own and is hard to run locally.
- **Copy the full configuration into each installation:** rejected. Every update would have to be compared by hand.
- **Import the configuration of the application in files of each installation:** rejected during the implementation
  (#2757). It needs three more files per installation. Some values of the installation had no effect, because the services
  file of the application was loaded after them.
- **Documentation or an example folder instead of a project template:** rejected. Files would have to be created or
  copied by hand, next to the usual `create-project`.
- **Pin all dependencies to the versions of the application release:** rejected, see [Dependencies and
  updates](#dependencies-and-updates).
- **Sample data of plugins through fixture groups or a tagged interface of our own:** rejected. With groups the
  application would have to know every plugin. The event dispatcher is sufficient, and the demo wizard can use it too.
- **Sample data as an obligation of every plugin:** rejected. Not every plugin has data of its own, and a partial
  contribution is useful.

## References

- Amends [ADR 057](057-plugins-as-separate-packages.md)
- ADR 023 (demo), ADR 037 (encounter plugins), ADR 046 (maintenance mode), ADR 059 (plugin contributions to statistics)
- Issues #2667, #2752, #2755, #2757, #2758, #3500, #3501
