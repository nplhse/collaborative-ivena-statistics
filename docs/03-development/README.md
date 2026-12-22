# Development

**Audience:** Developers working on the codebase day to day.

**Purpose:** Daily workflows, fixtures, testing, translations, and frontend conventions.

## Documents

| Document | Type | Description |
|----------|------|-------------|
| [development-workflow.md](development-workflow.md) | Guide | Make targets, worker, lint, migrations |
| [fixtures.md](fixtures.md) | Guide | Loading fixtures: groups, presets, parameters, synthetic reference catalog |
| [synthetic-data-generator.md](synthetic-data-generator.md) | Guide | Generator: hospital profiles, patterns and pattern packages, closures, datasets, scenarios, other catalogs |
| [testing.md](testing.md) | Guide | PHPUnit suites, CI, test doubles, static analysis |
| [translations.md](translations.md) | Guide | Symfony domains, extract/lint workflow |
| [frontend.md](frontend.md) | Concept | Stimulus, Asset Mapper, Live Components |
| [twig-components.md](twig-components.md) | Concept | Shared Card, Alert, ActiveFilters, and FilterDrawer primitives |
| [design-guidelines.md](design-guidelines.md) | Reference | Rules for the user interface: layout, colour, actions, states, figures and charts (draft) |
| [domain-colours.md](domain-colours.md) | Reference | Colours with a fixed clinical meaning, for the core and plugins (draft) |
| [ui-review-checklist.md](ui-review-checklist.md) | Reference | Review questions for changes to the user interface (draft) |
| [pagination.md](pagination.md) | Concept | When to use numbered, lookahead, cursor or no pagination |
| [write-a-plugin.md](write-a-plugin.md) | Guide | Steps and rules for a new plugin |
| [help-screenshots.md](help-screenshots.md) | Guide | Mockups, demo captures and rendering of screenshots for the help and the home page |

## Reading order

1. [development-workflow.md](development-workflow.md)
2. [fixtures.md](fixtures.md)
   - [synthetic-data-generator.md](synthetic-data-generator.md) when you change generated data
3. [testing.md](testing.md)

### Console commands

New or changed `app:*` commands follow the conventions in
[../06-reference/console-commands.md](../06-reference/console-commands.md#conventions): names, options with integer
IDs, preview by default with `--apply`, output and exit codes.

### i18n / translation work

1. [translations.md](translations.md)
2. [../06-reference/glossary-i18n-de.md](../06-reference/glossary-i18n-de.md)
3. [testing.md](testing.md) — `make lint-trans`, `make lint-trans-de`

Other role-based paths: [../README.md#reading-paths](../README.md#reading-paths)
