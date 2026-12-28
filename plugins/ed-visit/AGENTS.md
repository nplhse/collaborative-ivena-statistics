# AGENTS.md

Instructions for coding agents working on the ED visit plugin (`nplhse/cois-ed-visit`). People follow the same rules
through [CONTRIBUTING.md](CONTRIBUTING.md).

The plugin extends the application Collaborative IVENA Statistics. The rules of the application apply here too:
its [AGENTS.md](../../AGENTS.md) (working with the maintainer, plan first, ask instead of assuming, checks, commits,
pull requests, language). This file only adds what is specific to the plugin.

## The plugin and the application

- The plugin is a Symfony bundle (`EdVisitBundle`) in a Composer package that requires `nplhse/cois-plugin-api`
  ([ADR 057](../../docs/02-architecture/decisions/057-plugins-as-separate-packages.md)).
- It uses only the [plugin API](../../docs/02-architecture/plugin-api.md) of the application. `PluginBoundaryTest`,
  `PluginIntegrationSurfaceTest` and the plugin's `TranslationKeysTest` check it. If the plugin needs something that
  is not in the API, ask: the application gets a new hook first, and the test bundle uses it before the plugin does.
- The application never names the plugin. Do not add plugin names, routes, tables or parameters to the application.

## Conventions of the plugin

- Code lives in `src/` under `Cois\Plugin\EdVisit\…`, in the layers `Application`, `Domain`, `Infrastructure`, `UI`.
  Templates use the Twig namespace `@EdVisit`.
- Texts: own texts in the translation domain `EdVisit`, EN and DE together. General labels and labels of core data
  come from the domains of the application; do not copy them.
- Configuration: the tree `ed_visit:` of the bundle, parameters `ed_visit.*`.
- Migrations: only for the plugin's own tables, in `migrations/` with the namespace `Cois\Plugin\EdVisit\Migrations`.
  Generate them only with the plugin installed in the application, and never against a database that holds tables of
  plugins the target state does not include. A migration class name never changes once it is released.
- Never read the wall clock directly; use the clock of the application, as its AGENTS.md says.

## Checks

From the plugin folder, with the application in `../..` or in the folder `APP` names:

| Command | Effect |
|---|---|
| `make test` | Plugin tests in the kernel of the application (`PATH_ARG` limits them) |
| `make check` | PHPStan and PHP-CS-Fixer with the rules of the application |
| `make cs-fix` | Fixes the code style |

Psalm, Rector, twig-cs-fixer, ESLint and Prettier run with the configuration of the application (`make check` there)
until the plugin has its own repository (#2758). Report what you ran and what you could not run.
