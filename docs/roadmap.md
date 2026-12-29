# Roadmap

How the project has developed so far and which phases lead to IVENA 1.0. This page describes
phases and their goals, not individual tasks: the work itself is planned in the
[GitHub milestones](https://github.com/nplhse/collaborative-ivena-statistics/milestones), and what
each release contained is listed in the [changelog](../CHANGELOG.md).

## Overview

| Phase | Version | Period | Status |
|---|---|---|---|
| Alpha: proof of concept to beta readiness | v0.0.1-alpha – v0.0.5-alpha | May – July 2026 | Done |
| First beta | v0.1-beta | August 2026 | Done |
| Foundation Complete | v0.2-beta | September – October 2026 | Done |
| Feature Complete | v0.3-beta | November 2026 | Done |
| Hardening Complete | v0.4-beta | December 2026 | Done |
| Platform Ready | v0.5-beta | December 2026 | Done |
| Core and Installations | v0.6-beta | January 2027 | Planned |
| Final Polish | v0.7-beta | January 2027 | Planned |
| Release candidate | v1.0.0-rc.1 | February 2027 | Planned |
| Stable release | v1.0.0 | March 2027 | Planned |
| After 1.0 | – | from 2027 | Backlog |

Dates of future phases are the milestone due dates. They are targets, not commitments.

## Looking back

### Alpha (v0.0.1 – v0.0.5, May – July 2026)

Development started in July 2025; the first tagged release followed in May 2026. The alpha
phase answered one question first: can the core of the domain, importing pseudonymised IVENA
allocation exports and turning them into statistics, be built at all? v0.0.1 was that proof of
concept. The following alphas each had one focus: imports (v0.0.2), statistics (v0.0.3), user
and developer experience (v0.0.4) and beta readiness (v0.0.5). By the end, import, Explore, the
Analysis Explorer and the main statistics were in place.

### First beta (v0.1-beta, August 2026)

The first version for real participants. It added usage analytics, multilingual CMS pages, a
user directory with public profiles, summarised monthly reports and transport time profiles,
and turned the home dashboard into a project overview. Day-to-day operations were hardened in
parallel: blocked registration domains, deliverable feedback mail, CSP fixes for the admin area.

### Foundation Complete (v0.2-beta, September – October 2026)

The architectural, analytical and UI foundations intended for 1.0. The largest phase so far
(281 closed issues):

- A second data source: IVENA closure lists are imported and analysed as Closure Analytics.
- Statistics gained Insights across catalog dimensions, a guided analysis assistant, Top List
  comparisons and exports, and maps for orientation, isochrones and dispatch area catchments.
- Operations got a monitoring baseline: storage, background jobs, Messenger and a
  notification system.
- The reference catalog became portable, and a synthetic data generator with an offline demo
  makes the platform presentable without real hospital data.
- Shared UI components, consistent use of the Symfony clock, a pre-release security audit and
  stricter CI and agent instructions.

From here on, new product functionality is meant to build on these foundations instead of
introducing new ones.

### Feature Complete (v0.3-beta, November 2026)

The functionality planned for 1.0, built on those foundations (565 closed issues), and the first
release made with Gitflow (ADR 024) through a `release/*` branch:

- A second kind of clinical data: an encounter data pilot links emergency department visits with
  their Manchester Triage System assessment to IVENA allocations, prepared offline and
  pseudonymised by the hospitals, shipped as the first schema plugin. Closure Analytics left the
  beta.
- Comparisons of the own hospitals with others that protect small groups, stricter scopes and
  clearer statistics, and a navigation rebuilt around one tree with Tools, help, glossary and
  data catalog.
- Clear rules for participation: versioned acceptance of the terms of use, a stored upload
  authority per hospital, Explore restricted to the own hospitals, hospital assignment requests,
  and data extract requests for research with a Board vote and time-limited exports.
- Operations: verified weekly backups with an off-site copy, managed media storage, dispatch-area
  geography as master data, an audit log timeline, feedback quarantine, a page editor with
  drafts, two-factor authentication for administrators and a maintenance mode for upgrades.

### Hardening Complete (v0.4-beta, December 2026)

Technical readiness for the release candidate (814 closed issues), without new features beyond what hardening needed:

- Consistent numbers: one comparison rule after all filters on every analysis surface, small cells hidden, the filter
  drawer on every number, a submission rhythm per hospital and active hospitals judged by their upload cycle.
- Import robustness: unsupported file layouts rejected before mapping, a format profile per file, an import quality
  page, and closure files accepted with other spellings of the hospital name.
- Privacy and security: removal of accounts and hospital data by pseudonymisation and retention, an account lock after
  repeated wrong passwords, a content security policy without inline scripts, column privileges for data extracts and
  a pre-release security review.
- Operations: console commands that preview by default, Sentry for domain operations, browser errors and the
  scheduler, an onboarding overview for administrators, mobile layouts and chart downloads.

### Platform Ready (v0.5-beta, December 2026)

A current, supported platform and the groundwork for plugins as separate packages (1,220 closed issues and pull
requests). The phase was planned without new features. As the last milestone before the feature freeze, it also took a
limited set of them:

- Platform: Symfony 8.2 with a short path to 8.4 LTS, PHP 8.5, PostgreSQL 18 with weekly checks of the next versions, a
  test suite that fails on deprecations, and a documented platform support policy
  ([ADR 053](02-architecture/decisions/053-platform-support-policy.md)).
- Plugins: plugin API 1.0.0, the ED visit plugin as its own Composer package inside this repository, and plugin
  contributions to the Analysis Explorer and the statistics overview.
- Import and data: rows assigned by the IVENA short names of the hospitals, editable catalog aliases, and vehicles,
  pathogens and referring hospitals extracted from the IVENA free text.
- Statistics: chronological and seasonal time units, visible gaps, one display of the data coverage, and means and
  medians judged by the number of their valid values.
- Interface: binding design guidelines, one visual hierarchy on the main pages, better use on phones, with the keyboard
  and with screen readers, and a homepage that is a page of the editor.

## Looking ahead

### Core and Installations (v0.6-beta)

The separation of application, installation and plugins, without new features: the application becomes a Composer
package that installations build on. Each installation is a small project with its own dependencies and configuration,
and adds plugins through Composer. The ED visit plugin moves into its own repository. The database schema does not
change ([ADR 061](02-architecture/decisions/061-application-installations-and-plugins.md)).

### Final Polish (v0.7-beta)

The last beta before the release candidate. Core and plugin migrations are separated, removing a plugin becomes a
controlled process, and the remaining work on the interface and the statistics is finished.

### Release candidate (v1.0.0-rc.1)

Feature freeze and validation under real conditions: user acceptance tests with clinic users,
end-to-end checks of the core workflows and production-like deployment checks. Only
release-critical fixes and documentation changes.

### Stable release (v1.0.0)

The validated release candidate becomes the first stable release: a validated foundation for
clinical analytics, benchmarking and future research.

### After 1.0

Valuable ideas that are not required for 1.0 are collected in the
[Post 1.0 milestone](https://github.com/nplhse/collaborative-ivena-statistics/milestone/12)
and prioritised after the release, for example an MCI event overview with geographic analysis.

## Maintaining this page

Update this page as part of each release on the `release/*` branch (step 7 of the
[release checklist](03-development/development-workflow.md#releases)): move the finished phase to
"Looking back" with a short summary, and adjust the outlook if the plan for later phases has
changed. Hotfixes do not change it. Keep it at the level of phases and goals; details belong in
the milestones and the changelog.
