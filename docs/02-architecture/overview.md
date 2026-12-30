# Architecture overview

## System at a glance

The application is a Symfony monolith organized by bounded contexts.
Typical layering per context:

- `UI` (HTTP/Console)
- `Application` (use cases, orchestration)
- `Domain` (entities, rules)
- `Infrastructure` (Doctrine, queries, adapters)

See [bounded-contexts.md](bounded-contexts.md) for context responsibilities and [data-flow.md](data-flow.md) for the import → statistics pipeline.

## Core components

- **Bundles / stack:** Symfony 8.1, Doctrine ORM/Migrations, Messenger, EasyAdmin, UX components, Sentry
- **Persistence:** PostgreSQL
- **Async:** Messenger with `async_priority_high`, `async_priority_low`, `async_mail`, `failed`, `scheduler_default`
- **Admin:** CRUD controllers under `src/Admin/UI/Http/Controller`

## Key entry points

- Routing: `config/routes/attributes.php` (attribute routes from `UI/Http/Controller/` of every context; a controller in another directory gets no route)
- Service wiring: `config/services.yaml`
- Messenger routing: `config/packages/messenger.yaml`
- Doctrine mapping: attributes on the entities, found by the container scan (`auto_discover_entities` in `config/packages/doctrine.yaml`); plugin bundles add their own mapping
- App configuration: `config/packages/app.yaml`, see [../06-reference/configuration.md](../06-reference/configuration.md)

## Application and installation

An installation is a small Symfony project that requires the application as a Composer package
([ADR 061](decisions/061-application-installations-and-plugins.md)). Two parameters keep the directories apart:

| Parameter | Directory | Use it for |
|---|---|---|
| `app.core_dir` | the application, in an installation `vendor/nplhse/collaborative-ivena-statistics` | files that are part of the application: templates, translations, assets, migrations |
| `kernel.project_dir` | the installation | everything that belongs to the installation: `var/`, `.env.local`, `composer.lock`, installed packages |

In the repository of the application both are the same directory. A wrong parameter is therefore not noticed there, and
in an installation a missing template override causes no error. `ApplicationAsPackageTest` boots the small installation in
`tests/Fixtures/Installation/` and checks a page, the error page, the admin templates and the configuration.

The kernel of an installation is empty: `class Kernel extends \App\Kernel {}`. `App\Kernel` loads in this order:

1. bundles, configuration and routes of the application,
2. `config/bundles.php`, `config/packages/`, `config/services.yaml` and `config/routes/` of the installation.

An installation keeps the usual `config/packages/asset_mapper.yaml` of Symfony with its own `assets/` directory. The
JavaScript packages that `importmap:install` downloads are stored there, and pages fail without this path.

Values of the installation override those of the application. Symfony merges some lists instead of replacing them, and it
refuses a second `security.access_control`. With `APP_ENV=dev` an installation also needs the development bundles of
`config/bundles.php` (Maker, Debug, Web Profiler and others), because they are enabled for this environment.

## Colocated templates

Twig templates live next to their controllers under `src/*/UI/Twig/templates/`, not in a root `templates/` directory. See [decisions/004-colocated-templates.md](decisions/004-colocated-templates.md).

## Security

Hospital-scoped permissions and Symfony roles are documented in [permission-model.md](permission-model.md).

## Ids in requests

Database ids are PostgreSQL `integer` columns, so no id is larger than 2,147,483,647. The application accepts no larger
id, because the query would fail and the visitor would get an error page (#3156). There is no message about it:

- **Filter in a query string:** the value is dropped and the list shows without this filter. Put `#[DatabaseIdRange]` on
  every id property of a `#[MapFilterQuery]` DTO.
- **Id in a path:** 404, like for an id without a record. `DatabaseIdRouteListener` checks the route parameters `id`,
  `…Id` and `shortName`; give them the requirement `\d+`.
- **Id read by hand** (form field, single query parameter): use `App\Shared\Domain\DatabaseId::fromInput()`. It returns
  null for everything that is not a valid id.

The statistics pages read ids with `StatisticsQueryValue`.

## Async processing

Messenger transports and the Symfony Scheduler are documented in [messenger-and-scheduler.md](messenger-and-scheduler.md). Learn more about production worker setup here: [../05-operations/messenger-workers.md](../05-operations/messenger-workers.md).

## Translations (i18n)

UI strings are split into Symfony translation **domains** aligned with bounded contexts. See [../03-development/translations.md](../03-development/translations.md).

## Extension

Tagged service registries for import processors, reports, and the Analysis Explorer: [extension-points.md](extension-points.md).

## Commands

See [../06-reference/console-commands.md](../06-reference/console-commands.md) for the full CLI reference.

Fixture loading uses `doctrine:fixtures:load` with groups — see [../03-development/fixtures.md](../03-development/fixtures.md).
