# Documentation

Entry point for project documentation.

## Sections

| Section | Audience | Contents |
|---------|----------|----------|
| [01-getting-started](01-getting-started/) | New contributors | Local setup |
| [02-architecture](02-architecture/) | Developers, maintainers | Bounded contexts, data flows, ADRs |
| [03-development](03-development/) | Developers | Workflow, fixtures, testing, frontend |
| [04-features](04-features/) | Developers, domain experts | Import, statistics, allocation, KPI |
| [05-operations](05-operations/) | Operators, maintainers | Deployment, workers, backups, monitoring |
| [06-reference](06-reference/) | All | Configuration, CLI, glossaries |

## Quick navigation

| Topic | Document |
|-------|----------|
| Roadmap (project phases) | [roadmap.md](roadmap.md) |
| Getting started | [01-getting-started/local-setup.md](01-getting-started/local-setup.md) |
| Architecture | [02-architecture/overview.md](02-architecture/overview.md) |
| Configuration | [06-reference/configuration.md](06-reference/configuration.md) |
| Import | [04-features/import/import-pipeline.md](04-features/import/import-pipeline.md) |
| Development | [03-development/development-workflow.md](03-development/development-workflow.md) |
| User interface (design guidelines) | [03-development/design-guidelines.md](03-development/design-guidelines.md) |
| Console commands | [06-reference/console-commands.md](06-reference/console-commands.md) |
| Fixtures | [03-development/fixtures.md](03-development/fixtures.md) |
| Synthetic data generator | [03-development/synthetic-data-generator.md](03-development/synthetic-data-generator.md) |
| Testing | [03-development/testing.md](03-development/testing.md) |
| Write a plugin | [03-development/write-a-plugin.md](03-development/write-a-plugin.md) |
| Deployment | [05-operations/deployment.md](05-operations/deployment.md) |
| Upgrading an installation | [05-operations/upgrading.md](05-operations/upgrading.md) |
| Backups | [05-operations/backup-restore.md](05-operations/backup-restore.md) |
| Troubleshooting | [05-operations/troubleshooting.md](05-operations/troubleshooting.md) |
| Audit log | [05-operations/audit-log.md](05-operations/audit-log.md) |
| Audit log maintenance | [05-operations/audit-log-maintenance.md](05-operations/audit-log-maintenance.md) |
| Hospital geodata (geocode + isochrones) | [05-operations/hospital-geodata.md](05-operations/hospital-geodata.md) |
| Glossary | [06-reference/glossary.md](06-reference/glossary.md) |
| i18n glossary (DE) | [06-reference/glossary-i18n-de.md](06-reference/glossary-i18n-de.md) |

## Key words in rules

The key words "MUST", "MUST NOT", "REQUIRED", "SHOULD", "SHOULD NOT", "RECOMMENDED", "MAY", and "OPTIONAL" in these documents
are to be interpreted as described in BCP 14 ([RFC 2119](https://www.rfc-editor.org/rfc/rfc2119),
[RFC 8174](https://www.rfc-editor.org/rfc/rfc8174)) when, and only when, they appear in all capitals, as shown here.

| Key word | In this project |
|---|---|
| MUST, MUST NOT | No deviation, except where the rule itself names an exception. A reason in a pull request is not enough. If a MUST rule does not fit, the rule is changed first, with the approval of the maintainer |
| SHOULD, SHOULD NOT | The normal case. A deviation is allowed with a reason that fits the concrete case. The pull request names it |
| MAY | A free choice |

New rules use these words. Existing documents adopt them step by step. **A rule without key words in an older document stays as
binding as before.** Guides and descriptions do not need the words.

## Reading paths

Role-based reading orders live in each section's README:

| Role | Start here |
|------|------------|
| New contributor | [01-getting-started/README.md](01-getting-started/README.md) |
| Statistics feature developer | [04-features/statistics/README.md](04-features/statistics/README.md) |
| Operator / maintainer | [05-operations/README.md](05-operations/README.md) |
| Translator / i18n | [03-development/README.md](03-development/README.md) (subsection *i18n / translation work*) |

## Feature deep dives

- [Reference catalog (export, import, restore, runbooks)](04-features/import/reference-catalog.md)
- [Reference catalog package format](04-features/import/reference-catalog-format.md)
- [Reference catalog inventory](04-features/import/reference-catalog-inventory.md)
- [Import batch requeue](04-features/import/batch-requeue.md)
- [Import reject analysis](04-features/import/reject-analysis.md)
- [CSV indication corruption](04-features/import/repair-indication-corruption.md) (background of issue 521)
- [Statistics projection & materialized views](04-features/statistics/projection-and-materialized-views.md)
- [Data quality indicator](04-features/statistics/data-quality-indicator.md)
- [Analysis Explorer](04-features/statistics/analysis-explorer.md)
- [Participant onboarding](04-features/onboarding/participant-onboarding.md)
- [What's new for you](04-features/onboarding/whats-new.md)
- [Explore allocation list](04-features/allocation/explore-allocation-list.md)
- [Explore MCI cases](04-features/allocation/explore-mci-cases.md)
- [Allocation orientation map](04-features/allocation/orientation-map.md)
- [Sentry observability](05-operations/observability-sentry.md)
- [Content Security Policy](05-operations/content-security-policy.md)
