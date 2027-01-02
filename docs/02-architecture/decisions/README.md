# Architecture Decision Records

This directory contains Architecture Decision Records (ADRs) for significant, irreversible design choices.

## Format

Each ADR includes:

- **Status** — proposed, accepted, deprecated, superseded, moved (a plugin maintains the decision, the text here is an archive)
- **Context** — the problem or forces at play
- **Decision** — what was decided
- **Consequences** — positive and negative outcomes
- **Alternatives** — options considered

## Index

| ADR | Title | Status |
|-----|-------|--------|
| [001](001-projection-and-materialized-views.md) | Projection and materialized views instead of live queries | accepted |
| [002](002-hospital-permission-bitmask.md) | Hospital permission bitmask | accepted |
| [003](003-doctrine-messenger-transport.md) | Doctrine as Messenger transport | accepted |
| [004](004-colocated-templates.md) | Colocated Twig templates | accepted |
| [005](005-reject-writer-strategy.md) | Reject writer strategy (db vs. csv) | accepted |
| [006](006-analysis-explorer-saved-views.md) | Analysis Explorer saved views (JSON schema v3) | accepted |
| [007](007-bounded-contexts-and-dependency-directions.md) | Bounded contexts, typing, and allowed dependency directions | accepted |
| [008](008-shared-platform-and-domain-framework-coupling.md) | Shared platform role and domain framework coupling | accepted |
| [009](009-ports-repositories-query-objects-and-naming.md) | Ports, repositories, query objects, and naming | accepted |
| [010](010-architecture-guardrails-and-beta-scope.md) | Architecture guardrails and beta complexity scope | accepted |
| [011](011-collaborative-explore-allocation-visibility.md) | Collaborative Explore allocation visibility (corrected: free text, #1548) | superseded by 044 |
| [012](012-explore-data-catalog.md) | Explore data catalog (amended: ADR 059) | accepted |
| [013](013-page-multilingual-content.md) | Multilingual CMS page content via PageTranslation | accepted |
| [014](014-persisted-user-activity-projection.md) | Persisted user activity projection | accepted |
| [015](015-closure-volume-metrics-and-reference-window.md) | Closure volume metrics, symmetric reference window, and incremental rebuild | accepted |
| [016](016-notification-system.md) | Multi-channel notification system with declarative definitions and user preferences | accepted |
| [017](017-storage-monitoring.md) | Storage monitoring with daily measurements, capacity levels and admin alerts | accepted |
| [018](018-job-run-monitoring.md) | One run log and shared telemetry for long-running background jobs | accepted |
| [019](019-messenger-monitoring.md) | Messenger monitoring with hourly metrics, scheduler jobs in the run log, and bounded retention | accepted |
| [020](020-portable-reference-catalog.md) | Portable reference catalog, private reference data outside the repository, and synthetic data from code | accepted |
| [021](021-wall-clock-access.md) | Read the current time only through the Symfony clock | accepted |
| [022](022-synthetic-data-generation.md) | Synthetic data generation with hospital profiles, pattern packages and scenario overlays | accepted |
| [023](023-demo-environment.md) | Separate demo environment with its own database, storage and synthetic data (amended: ADR 061) | accepted |
| [024](024-gitflow-with-main-as-default-branch.md) | Gitflow with `main` as the default branch | accepted |
| [025](025-audit-log-correlation-and-timeline-grouping.md) | Audit log correlation and timeline grouping | accepted |
| [026](026-encounter-data-context-and-exchange-format.md) | Encounter data context, source profiles and canonical exchange format (amended: ADR 037) | accepted |
| [027](027-encounter-pseudonym-key.md) | Hospital-held pseudonym key with key generations | accepted |
| [028](028-encounter-access-grants.md) | Encounter access grants independent of hospital permissions (amended: ADR 059) | accepted |
| [029](029-encounter-import-lifecycle.md) | Encounter import lifecycle: one visit, one owning import (amended: ADR 037, ADR 050) | accepted |
| [030](030-encounter-allocation-matching.md) | Matching ED visits with IVENA allocations (amended: matcher 1.2.0, ADR 037, ADR 050) | moved to the ED visit plugin |
| [031](031-tools-section-and-tool-registry.md) | Tools section and tool registry (amended: topics #1201, data export #1633) | accepted |
| [032](032-mts-catalog-as-maintained-data.md) | MTS catalog as maintained data | moved to the ED visit plugin |
| [033](033-learning-plausibility-table.md) | Learning plausibility table for PZC and MTS diagram | moved to the ED visit plugin |
| [034](034-performance-monitoring-in-sentry.md) | Performance monitoring in Sentry, usage analytics without APM | accepted |
| [035](035-navigation-tree-and-contextual-sidebar.md) | One navigation tree and a contextual sidebar for Statistics and Explore | accepted |
| [036](036-page-editor-draft-copy.md) | Draft copy for autosave in the page block editor | accepted |
| [037](037-encounter-case-hub-and-schema-plugins.md) | Encounter as treatment case, schemas as Symfony bundles (amended: ADR 057, plugin API list #2889) | accepted |
| [038](038-verified-backup-format.md) | Verified backups as one directory with a manifest | accepted |
| [039](039-managed-media-storage.md) | Managed media storage outside the web root with checksums and integrity checks | accepted |
| [040](040-two-factor-authentication.md) | Two-factor authentication with an authenticator app (TOTP) | accepted |
| [041](041-dispatch-area-geography-as-master-data.md) | Dispatch-area geography as master data | accepted |
| [042](042-glossary-and-data-catalog-in-help.md) | Glossary and data catalog in the help section | accepted |
| [043](043-terms-of-use-version-by-configuration.md) | Terms of use version by configuration | accepted |
| [044](044-explore-restricted-to-own-hospitals.md) | Explore restricted to the viewer's own hospitals | accepted |
| [045](045-data-extract-requests.md) | Data extract requests with Board vote, admin SQL and time-limited export | accepted |
| [046](046-maintenance-mode-by-flag-file.md) | Maintenance mode by a shared flag file (amended: ADR 056, ADR 057) | accepted |
| [047](047-inline-style-attributes-allowed-by-csp.md) | Inline style attributes stay allowed by the Content Security Policy | accepted |
| [048](048-dedicated-key-for-persistent-hashes.md) | Dedicated key for persistent hashes | accepted |
| [049](049-column-privileges-for-the-export-role.md) | Column privileges for the export role | accepted |
| [050](050-carry-over-of-match-decisions-on-reprocess.md) | Carry over match decisions when an import is reprocessed | moved to the ED visit plugin |
| [051](051-chosen-submission-rhythm.md) | Chosen submission rhythm per hospital instead of the derived upload cycle | accepted |
| [052](052-account-removal-by-pseudonymisation-in-place.md) | Account removal by pseudonymisation in place, and removal of a hospital's data (amended: ADR 057) | accepted |
| [053](053-platform-support-policy.md) | Platform support policy for 1.0 | accepted |
| [054](054-free-text-extraction.md) | Extraction of vehicle call signs and pathogens from the IVENA free text | accepted |
| [055](055-one-hospital-per-import-and-ivena-short-names.md) | One hospital per import, matched by IVENA short names | accepted |
| [056](056-health-status-in-sentry.md) | Health status in Sentry | accepted |
| [057](057-plugins-as-separate-packages.md) | Plugins as separate Composer packages (amended: ADR 059, ADR 061) | accepted |
| [058](058-differencing-between-published-results.md) | Differencing between published results | accepted |
| [059](059-plugin-contributions-to-statistics.md) | Plugin contributions to statistics | accepted |
| [060](060-saved-explorer-views-on-public-pages.md) | Saved Explorer views on public pages | accepted |
| [061](061-application-installations-and-plugins.md) | Application, installations and plugins | accepted |

## Template

When adding a new ADR, copy the structure from an existing record and assign the next sequential number.
