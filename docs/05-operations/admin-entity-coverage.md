# Admin entity coverage

Matrix of domain entities exposed in the EasyAdmin backend (`/admin`). Use this checklist when adding entities or fields.

Legend: **Full** = create/edit/delete; **Read** = index/detail only; **—** = not exposed (by design or pending).

## Core entities

| Entity | CRUD controller | Mode | Notes |
|--------|-----------------|------|-------|
| User | `UserCrudController` | Full | concise index with creation date; [review filters](#review-recent-registrations); detail has locale, reminder preference, owned hospitals, access grants, timestamps; [conditional delete](#user-accounts) |
| Hospital | `HospitalCrudController` | Full | coordinates, access grants and timestamps on detail |
| HospitalAccessGrant | `HospitalAccessGrantCrudController` | Full | permission mask UI |
| Allocation | `AllocationCrudController` | Full | secondary transport/indications, notes |
| Import | `ImportCrudController` | Limited edit | no NEW (pipeline-created); index shows rejected rows (sortable) and the rejection rate as a badge: green up to 1 %, yellow up to 5 %, red above (#2661); file metadata, [format profile](../04-features/import/format-profile.md) and blame on detail; links to rejects, batch items and job runs |
| ImportReject | `ImportRejectCrudController` | Read | |
| ImportBatchRun | `ImportBatchRunCrudController` | Read | |
| ImportBatchRunItem | `ImportBatchRunItemCrudController` | Read | |
| MonthlyReminderDispatch | `MonthlyReminderDispatchCrudController` | Read | recipient and delivery on detail; send reminder from index/detail (a form: POST with CSRF token, #2507; also on the hospital detail) |
| SavedExplorerView | `SavedExplorerViewCrudController` | Read | timestamps and config JSON on detail |
| UserOnboardingStep, UserWhatsNewItemClick | — | — | no CRUD; summarised on the page *Users → Onboarding* ([onboarding-overview.md](../04-features/onboarding/onboarding-overview.md), #2476) |
| Vehicle, AllocationVehicle | — | — | no CRUD; vehicle spellings from the free text are reviewed in a tool of their own (ADR 054, #2557) |

## Reference data (full CRUD)

Allocation, Assignment, Department, DispatchArea, IndicationNormalized, IndicationGroup, IndicationRaw (read-only forms), Infection, MciCase, Occasion, SecondaryTransport, Speciality, State.

## Encounter (MTS catalog)

Controllers live in the ED visit plugin (`cois-ed-visit/src/UI/Http/Controller/Admin/`). Diagrams and indicators
are linked from the admin menu by route name (Data → Encounter data, #2719), because no context may depend on the
plugin. Aliases and assignments have no menu entry: the detail page of a diagram links to its indicators and aliases,
the detail page of an indicator to its diagrams and aliases, and both index pages to all aliases and all assignments.
The alias list filters by kind and target code, the assignment list by diagram and indicator. All changes go through
`MtsCatalogCuration` and are audited ([encounter README](https://github.com/nplhse/cois-ed-visit/blob/main/docs/mts-glossary.md), ADR 032).

| Entity | CRUD controller | Mode | Notes |
|--------|-----------------|------|-------|
| MtsDiagram | `MtsDiagramCrudController` | Create/edit | code derived on creation and read-only; no delete; merge and undo on detail; collision report on the form |
| MtsIndicator | `MtsIndicatorCrudController` | Create/edit | as diagrams |
| MtsAlias | `MtsAliasCrudController` | Full | kind and label fixed after creation; aliases of a merge cannot be edited or deleted |
| MtsDiagramIndicator | `MtsDiagramIndicatorCrudController` | Create/delete | no edit; active entries only |

The plausibility table (problem areas, snapshots; ADR 033) has no EasyAdmin controller: catalog reviewers are not
administrators, so it is maintained in the tool under `/tools/encounter-plausibility` (ADR 031), reached through
the Tools section; the admin menu does not link it (#2719). A diagram named by a curated rule cannot be merged.

## Content

| Entity | CRUD controller | Mode | Notes |
|--------|-----------------|------|-------|
| Page | `PageCrudController` | Full | structural identity; translations panel on detail; timestamps on detail |
| PageTranslation | `PageTranslationCrudController` | Full | block editor only on forms; detail shows a block summary; path/timestamps read-only |
| Post | `PostCrudController` | Full | Trix content off index; timestamps and blame on detail |
| PostCategory | `PostCategoryCrudController` | Full | slug is generated and disabled |
| PostTag | `PostTagCrudController` | Full | slug is generated and disabled |
| PostComment | `PostCommentCrudController` | Read | no create/edit; content on detail |
| Media | `MediaCrudController` | Full | file metadata and usage snippet on detail |

## System (read-only)

| Entity | CRUD controller | Mode | Notes |
|--------|-----------------|------|-------|
| AuditEntry | — | Read | not in EasyAdmin: the audit timeline (`AuditTimelineController`, `/admin/audit`) shows it; see [audit-log.md](audit-log.md#audit-timeline) |
| CookieConsent | `CookieConsentCrudController` | Read | version and `updatedAt` on detail; no `createdAt` getter |
| JobRun | `JobRunCrudController` | Read | `job_run` (ADR 018), read-only entity over a DBAL-written table; filters for job, status, trigger, hospital, start and thresholds; shortcuts; metrics table and error on detail; linked from the import detail page |
| Feedback | `FeedbackCrudController` | Limited | no manual create; normal entries only; move to quarantine ([feedback](../04-features/feedback/README.md#admin-area)) |
| Feedback (quarantine) | `FeedbackQuarantineCrudController` | Limited | quarantined entries only: view, release, delete (also as batch); no create or edit |

Failed messages stay a custom list/detail Twig view, not EasyAdmin CRUD.

## List sort and filters

Every admin list has a natural default sort (#2547): master data by name or another natural key (districts by AGS,
pages and help articles by parent and sort order), event lists newest first. EasyAdmin adds the id as the last sort
key, so rows with the same value keep a stable order. `CrudDefaultSortTest` fails for a list that has no default sort
or sorts by id first.

Filters use the built-in EasyAdmin filters. Large lists (imports, users) are chosen with an autocomplete field.

| List | Filters |
|---|---|
| Hospitals | dispatch area, state, tier, size, location, beds, owner, participation, participating since, submission rhythm, upload cycle |
| Dispatch areas | state |
| Districts | dispatch area, kind |
| Allocations | hospital, import, dispatch area, arrival, speciality, department |
| MCI cases | hospital, import, arrival |
| Feedback | answered, created |
| Feedback quarantine | created |
| Blog posts | status, category, pinned, published at |
| Blog comments | post, author, redacted, created |
| Media | type, created |
| Pages, help articles | parent, visibility |
| Import batch runs | status, started at |
| Saved explorer views | category, system view |
| Hospital assignment requests | status, created |

The hospital list sorts the owner, dispatch area and state columns by username and name. The other filters in the
sections above stay as they are. Lists of reference data sorted by name (states, specialities, indications,
occasions, infections, tags, categories, MTS diagrams and indicators) have no filters; the search covers them.

## Intentionally not in admin

| Entity | Reason |
|--------|--------|
| Address | Embeddable on Hospital |
| KpiDaily | Aggregated via dashboard service |
| ResetPasswordRequest | Security tokens |
| SavedExplorerViewFavorite | Low operational value |

## Operational views (non-CRUD)

| View | Controller | Purpose |
|------|------------|---------|
| Dashboard ops panel | `DashboardController` | Messenger, health, storage |
| Failed messages | `DashboardController` (`operations_failed_messages`) | Inspect `messenger_messages` failed queue |
| Import quality | `ImportQualityController` (`operations_import_quality_*`) | Rejection reasons of allocation imports per period, new reasons, affected imports, reprocess all ([import-quality-page.md](../04-features/import/import-quality-page.md), #2113) |
| Disk usage | `DashboardController` (`operations_storage`) | Storage by category, location and history from the daily measurement (ADR 017) |
| Usage analytics | `DashboardController` (`operations_usage_analytics_*`) | Overview, accesses |
| Navigation tree | `NavigationInspectorController` (`operations_navigation_index`) | All menus with properties, visibility and warnings, route check, evaluation for another user (#1237) |
| System diagnostics | `SystemDiagnosticsController` (`operations_system_diagnostics_*`) | Versions, PHP extensions and configuration, database, writable directories, integrations, security and health checks, with a copyable text report ([troubleshooting.md](troubleshooting.md#system-diagnostics-in-the-admin-backend), #2666) |

## User accounts

Take an account out of use with **disable** (`isEnabled`) unless it is unused and has no blocking references.

**Delete** is offered on index, detail, and edit when the user does not own hospitals and is not the signed-in admin. Batch delete stays disabled.

Do **not** cascade-remove hospitals or allocations. Reassign (or clear) `Hospital.owner` in Hospital CRUD first. Users are also referenced from many non-nullable `createdBy` columns; a delete that still hits a foreign key flashes an error instead of a 500. Blog posts and comments do not block a delete: their user references become `NULL` (`ON DELETE SET NULL`, #1676, #2104), and the blog and the post's admin detail page show "Deleted user" as author. Disable remains available in every case.

### Review recent registrations

The user index shows **Created at** and can be sorted by it (newest first). The button **Possibly unknown users** opens the list with the participant filter set to "no" and sorted by **Created at**, newest first. Two filters can be combined with each other and with the sort order:

- **Created at**: date range (or a single comparison) on `User.createdAt`.
- **Has participant permissions**: yes/no on the effective roles, that is the stored roles plus `ROLE_USER`, expanded through the role hierarchy in `security.yaml` (`UserIdsWithEffectiveRoleQuery`). `ROLE_ADMIN` therefore counts as a participant; the enabled flag and hospital grants are not considered. See [permission-model.md](../02-architecture/permission-model.md#global-roles).

Filters, sorting and page stay in the URL through pagination, the detail page and its "back to list" link. After a delete, or a blocked delete, the admin returns to the same filtered list. The filters only help to find accounts; nothing is classified or deleted automatically, and a missing participant role is no reason on its own to delete an account.
