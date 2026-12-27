# Permission model

The application uses Symfony roles for global access and hospital-scoped permission grants for participants.

Related: [decisions/002-hospital-permission-bitmask.md](decisions/002-hospital-permission-bitmask.md), [decisions/044-explore-restricted-to-own-hospitals.md](decisions/044-explore-restricted-to-own-hospitals.md)

How users sign in (identifiers, throttling, sessions) is described in
[authentication.md](../04-features/user/authentication.md).

## Global roles

Defined in `src/User/Domain/Security/UserRole.php`; plugins declare their own roles ([Roles](plugin-api.md#roles), #2887):

| Role | Purpose |
|------|---------|
| `ROLE_USER` | Base access; public statistics (`/statistics`) |
| `ROLE_PARTICIPANT` | Hospital participant; `/hospitals`, `/explore` (allocation list/detail) |
| `ROLE_ADMIN` | EasyAdmin back office, impersonation, resetting two-factor authentication of other accounts; receives the admin notifications (`admin.*`), each admin chooses them on the notification settings page. Must set up two-factor authentication when `app.security.two_factor.required_for_admins` is on ([authentication.md](../04-features/user/authentication.md#two-factor-authentication)) |
| `ROLE_REVIEW_INDICATIONS` | Indication raw review worklist |
| `ROLE_ENCOUNTER_BETA` | Participation in the encounter data pilot: the encounter tools under `/tools` (review, validation, data preparation), the encounter analysis and the encounter grant pages. Inherited by `ROLE_ADMIN`. The role itself grants no case access. Assign it on the user in EasyAdmin. |
| `ROLE_ENCOUNTER_CATALOG_REVIEWER` | Declared by the ED visit plugin. Review of the matcher's plausibility table (#1153, [ADR 033](decisions/033-learning-plausibility-table.md)) as the tool `/tools/encounter-plausibility` ([ADR 031](decisions/031-tools-section-and-tool-registry.md)): edit the curated problem areas, review snapshots, activate and retire them, run the learning job and read its reports (#1155). Needs `ROLE_ENCOUNTER_BETA` as well; grants no case access. Inherited by `ROLE_ADMIN`. Maintenance of the MTS catalog itself stays with `ROLE_ADMIN` ([ADR 032](decisions/032-mts-catalog-as-maintained-data.md)). |

`ROLE_ADMIN` inherits `ROLE_PARTICIPANT`, `ROLE_REVIEW_INDICATIONS`, `ROLE_ENCOUNTER_BETA` and `ROLE_ENCOUNTER_CATALOG_REVIEWER`. Role checks use these effective roles, not only the stored ones: the Explore user directory's role badges (`UserPublicRoleResolver`) and role filter (`ListExploreUsersQuery`, exact role names) count an administrator without a stored `ROLE_PARTICIPANT` as a participant (#1812, #1821). The former opt-in role `ROLE_CLOSURE_BETA` was removed when Closure Analytics and closure imports left the beta (#1350); a migration took it off all users.

The hierarchy is defined in `config/packages/security.yaml` without wildcard keys (#650): no role family is clearer as a pattern. `PluginRolesPass` adds the plugin roles that administrators inherit. To see the effective roles of a role, run `bin/console debug:roles ROLE_ADMIN` (`--tree` shows the inheritance as a tree). Roles say what someone may do across the platform; access to a hospital, an import or an encounter stays with the voters below.

## Hospital permissions (bitmask)

Defined in `src/Allocation/Domain/Enum/HospitalPermission.php`:

| Permission | Bit | Requires |
|------------|-----|----------|
| `VIEW` | 1 | — |
| `STATISTICS` | 2 | `VIEW` |
| `IMPORT` | 4 | `VIEW` |
| `EXPORT` | 8 | `VIEW` |
| `BENCHMARKING` | 16 | `VIEW` + `STATISTICS` |

Grants are stored in `HospitalAccessGrant` as an integer mask and validated via `HospitalPermissionMask`.

## Access resolution

`HospitalPermissionAccess` (`src/Allocation/Application/Service/HospitalPermissionAccess.php`) is the central resolver:

- **Admins** have all permissions on all hospitals.
- **Owners** have all permissions on their hospitals.
- **Granted users** have permissions according to their grant mask.

`resolveHospitalIdsWithPermission()` remembers its result per user, administrator flag and permission for the rest
of the request (#1194); one Explorer Live action asked about 45 times. The memo never outlives the request:
`kernel.reset` clears it between requests in a worker and between Messenger messages, and
`HospitalAccessChangeListener` (Doctrine `onFlush`/`postFlush`) clears it when a flush inserts, changes or deletes a
`HospitalAccessGrant` or a `Hospital`. A write past Doctrine (plain SQL) is seen from the next request on. The rules
of who sees which hospital do not change.

Exception: My Hospitals (`/hospitals`) lists only hospitals an administrator owns or was granted, not all of them. See [my-hospitals.md](../04-features/allocation/my-hospitals.md).

Participants get owners and grants through hospital assignment requests (#975): administrators approve a request as
an access grant or as ownership, and choose for a transfer whether the previous owner keeps full access as a grant.
The request adds no permission of its own. See [hospital-assignment-requests.md](../04-features/allocation/hospital-assignment-requests.md).

## Voters

| Voter | Attributes | Subject |
|-------|------------|---------|
| `HospitalVoter` | `ACCESS`, `EDIT`, `MANAGE_ACCESS_GRANTS`, `MANAGE_SHORT_NAMES` | `Hospital` |
| `AllocationVoter` | `VIEW` | `Allocation` |
| `ImportVoter` | `VIEW`, `DELETE`, `DOWNLOAD_SOURCE` | `Import` |
| `ImportCreateVoter` | `IMPORT_CREATE` | (none) or `Hospital` |
| `ExportVoter` | `EXPORT` | (none) |
| `IndicationRawReviewVoter` | `VIEW`, `EDIT_MATCH`, `REVIEW` | `IndicationRaw` |
| `VehicleReviewVoter` | `VIEW`, `DECIDE`, `CORRECT` | (none) or `Vehicle` |
| `EncounterVoter` | `EncounterAttribute::*` (see [Encounter grants](#encounter-grants)) | `Hospital` |

`ImportVoter::DOWNLOAD_SOURCE` grants the source file of an allocation or closure import only to administrators and the hospital owner (`HospitalPermissionAccess::isOwner()`, #1569), not to the creator or other grantees. Source files contain the IVENA free text and the case number in clear. An import copied from another hospital ("import for another hospital", `Import::$copiedFromOtherHospital`) grants its file only to administrators and to an owner who created the copy, because the file also holds the rows of that hospital (#3287, #3403). Encounter imports decide this through their type extension (ADR 028).

`AllocationVoter::VIEW` requires `ROLE_PARTICIPANT` (not merely `ROLE_USER`) and applies to **any** allocation — it does **not** check `HospitalPermission::View`. Path `access_control` on `/explore` also requires `ROLE_PARTICIPANT`.

`ImportCreateVoter::IMPORT_CREATE` (#1351) asks `ImportUploadTargets`, the one place that says where a user may upload which import type: allocation and closure lists to hospitals with `HospitalPermission::Import` (owners and admins included), types of other contexts to the hospitals of their `import.type_extension` (for example the encounter grant `UPLOAD`), all only with `ROLE_PARTICIPANT`. Without a subject it grants when the user may upload at least one type to at least one hospital; with a `Hospital` it grants when they may upload at least one type there. It adds no rights of its own. `/import/new` redirects to the import list with a notice when it is denied, and on submit the chosen type and hospital must match.

`VehicleReviewVoter` (ADR 054) grants `VIEW` to administrators and to every owner of a hospital (`hospital.owner_id`), not through hospital permissions. `DECIDE` needs an open spelling: administrators decide every one, an owner one that occurs in the allocations of a hospital they own. An alias is never decided on its own. `CORRECT` (changing or reopening a decided spelling, merging and unlinking aliases) is for administrators only. Owners see and count only the spellings of their own hospitals, aliases counted with their main spelling; a spelling without such allocations answers 404.

Use `$this->denyAccessUnlessGranted()` in controllers and `#[IsGranted]` attributes where appropriate.

`MANAGE_ACCESS_GRANTS` also decides who sees the **Access** card on the hospital detail page (`/explore/hospital/{publicId}`, #1240): stacked avatars of the users with a grant (at most five plus "+N"), their count and a link to the access matrix. Other participants do not see who has access.

`MANAGE_SHORT_NAMES` (#2646) is `HospitalPermission::Import` (owners and admins included): it opens the page "IVENA short names" in the hospital settings, where names are assigned and released ([hospital-short-names.md](../04-features/allocation/hospital-short-names.md)). The other settings pages stay with `EDIT`; their navigation entries are shown only with `EDIT`.

## Explore visibility

Explore shows individual allocations only for the viewer's own hospitals (#1566, [ADR 044](decisions/044-explore-restricted-to-own-hospitals.md), superseding the collaborative view of ADR 011). Own means owner or any grant (`HospitalPermission::View`); `ROLE_ADMIN` sees all hospitals.

- `AllocationVoter::VIEW` decides the case file: `ROLE_PARTICIPANT` and `View` on the allocation's hospital.
- The allocation list always applies the accessible hospitals (`AllocationListHospitalScopeResolver`), also without a hospital filter. "All hospitals" is offered to administrators only.
- The sample allocations in the indication review follow the same rule.
- Exceptions by design: MCI cases stay visible across hospitals ([explore-mci-cases.md](../04-features/allocation/explore-mci-cases.md)), and the data catalog's coverage figures stay aggregates across hospitals with small-cell suppression.

Import, export, clinic management, and hospital-scoped statistics filters remain grant-based via `HospitalPermissionAccess`.

Opening an Explore detail page by the internal numeric ID (`/explore/{type}/{id}`, #1354) is for `ROLE_ADMIN` only. Everyone else gets a 404, whether the ID exists or not, so the numeric IDs reveal nothing. The redirect target then applies its own access checks. The ID itself (`<twig:AdminObjectId>`) is shown to administrators only. Usernames of digits only are not allowed (`UserUsernameConstraints::DIGITS_ONLY_PATTERN`), because `/explore/user/{id}` shares the path with the profile.

## Upload authority

A permission to upload (hospital permission `IMPORT`, ownership or the encounter grant action `UPLOAD`) is not enough on
its own: the person also confirms once per hospital and terms version that they are authorised to upload data for it
(#1565). The confirmation adds no permission; it is a precondition checked by the upload form
([import-pipeline.md](../04-features/import/import-pipeline.md#who-may-upload)). `ROLE_ADMIN` is exempt.

## Encounter grants

Decided in [ADR 028](decisions/028-encounter-access-grants.md), implemented in #1046.

Encounter data (hospital ED visits) is not covered by the hospital bitmask:

- `ROLE_ENCOUNTER_BETA` controls the pilot pages; `ROLE_ADMIN` inherits it. The role itself grants no case access.
- A separate encounter grant per user and hospital with the actions `UPLOAD`, `REVIEW` (implies
  `VIEW_CASES`) and `VIEW_CASES`, checked by `EncounterVoter`. `UPLOAD` covers imports (including
  reprocessing and deleting them) and access to the retained upload files; it does not include the key change; only the hospital owner or an administrator may change the encounter key ([ADR 027](decisions/027-encounter-pseudonym-key.md)).
- Hospital ownership and hospital grants do **not** imply an encounter grant. This is a deliberate
  exception to `HospitalPermissionAccess`.
- `ROLE_ADMIN` counts as holding every grant action on every hospital without a stored grant. This
  includes the key change. An administrator impersonating a user has that user's rights
  only.
- A grant applies to all plugins of the hospital, including plugins installed later, or to one plugin, named by
  its plugin key (ADR 059, #2900). A user may hold the grant for all plugins and grants for single plugins of the
  same hospital; their actions add up. Grants of a removed plugin stay and apply again after a reinstallation.
  Grants that existed before application 0.5.0 are grants for all plugins.
- Which grant a check needs (ADR 028, amendment):
  - Data of one plugin (its imports, record sections in the case file, Explore tiles, pages and statistics): a grant
    for all plugins or for this plugin. Data without a known plugin (a schema outside every plugin bundle, an import
    of a removed plugin) needs a grant for all plugins.
  - Base data of an encounter (age, sex, assignment to the allocation) and the hospital lists of the encounter tools:
    a grant for any plugin.
  - Assignment conflicts: `REVIEW` for the plugin whose schema proposed the assignment. Removing an assignment by
    hand in the case file: `REVIEW` for a plugin with records at the encounter (an encounter does not store which
    schema proposed its assignment); for an encounter without records of any plugin, `REVIEW` for all plugins. The
    change applies to the whole encounter, also to records of other plugins, whose clinical content stays hidden.
  - `CHANGE_KEY` and `MANAGE_GRANTS` stay hospital-wide.
  - The data catalog stays visible with `VIEW_CASES` for any plugin: it describes variables and holds no case data.
- Owners and administrators manage encounter grants; only users with access to the hospital can
  receive one. Changes are audited.
- Case-level requests check the grant on the hospital of the requested visit or allocation.
- The matcher's plausibility table ([ADR 033](decisions/033-learning-plausibility-table.md)) is learned from
  all hospitals, but no cross-hospital case counts are shown. `ROLE_ENCOUNTER_CATALOG_REVIEWER` (with the
  beta role) sees per cell only points, source and the change against the active snapshot; replay counts and
  rates in a snapshot report cover only hospitals on which the viewer holds the grant action `REVIEW`
  (`ROLE_ADMIN`: all, plus the sum over all hospitals); the number of eligible pairs over all hospitals is never
  shown to a reviewer. The reviewer role gives no encounter grant action. Its tool pages under
  `/tools/encounter-plausibility` (`plugins/ed-visit/src/UI/Http/Controller/Plausibility/`) check both roles in the
  controllers, since `^/tools` in `access_control` only requires `ROLE_USER`; the tool entry is listed only with both.

Implementation:

- `EncounterAccessGrant` (`src/Encounter/Domain/Entity/`, table `encounter_access_grant`): one row per
  user, hospital and plugin key (`plugin_key`, null for all plugins; two partial unique indexes) with the flags
  `can_upload`, `can_review`, `can_view_cases`. Check constraints keep
  at least one action and `REVIEW` ⇒ `VIEW_CASES`. Deleting the hospital or the user deletes the grant.
- `EncounterVoter` votes on the attributes in `App\Encounter\Application\Security\EncounterAttribute`
  with the `Hospital` (a grant for any plugin counts) or an `EncounterGrantSubject` (hospital and plugin key: the
  grant for all plugins and the grant for this plugin count; without key only the grant for all plugins) as subject.
  `EncounterPluginResolver` names the plugin of a schema or contribution: the registered encounter plugin bundle
  whose folder holds its class. `AssignmentReviewScope` gives the schemas a reviewer may review at a hospital.
  Every attribute needs `ROLE_ENCOUNTER_BETA` first. "Grant action"
  includes the implicit actions of `ROLE_ADMIN`:

  | Attribute | Granted when |
  |---|---|
  | `ENCOUNTER_UPLOAD`, `ENCOUNTER_VIEW_SOURCE_FILE`, `ENCOUNTER_DOWNLOAD_SOURCE_FILE`, `ENCOUNTER_REPROCESS_SOURCE_FILE`, `ENCOUNTER_DELETE_IMPORT` | grant action `UPLOAD` |
  | `ENCOUNTER_REVIEW` | grant action `REVIEW` |
  | `ENCOUNTER_VIEW_CASES` | grant action `VIEW_CASES` (also set by `REVIEW`) |
  | `ENCOUNTER_VIEW_AGGREGATES` | any grant action and hospital permission `STATISTICS` |
  | `ENCOUNTER_CHANGE_KEY` | hospital owner or `ROLE_ADMIN`; no grant action |
  | `ENCOUNTER_MANAGE_GRANTS` | hospital owner or `ROLE_ADMIN` |

- Grant management: `/hospitals/{id}/edit/encounter-access` (list, add, edit, remove), linked in the
  sidebar of the hospital edit pages. Only the owner and users with a hospital access grant appear as
  candidates; the server rejects anyone else. The plugin is chosen when the grant is added ("All plugins" or one
  installed encounter plugin, named by its display name) and cannot be changed later; a second grant for
  the same user, hospital and plugin is refused. The list shows the plugin of each grant, a removed plugin by its key
  as "not installed". The audit context records the plugin key. Administrators need no stored grant. Changes run under the audit intents
  `encounter.access_grant.created`, `.updated` and `.deleted`.
- Losing hospital access removes the encounter grant: a Doctrine `onFlush` listener in `Encounter`
  (`RevokeEncounterGrantsOnHospitalAccessLoss`) reacts when a hospital access grant is deleted or moved
  and when a hospital gets another owner, and removes the encounter grants in the same flush unless the
  user is still owner or still holds a hospital access grant. The deletion is audited under the intent of
  the change that caused it (for example `hospital.access_grant.deleted`). Allocation does not know the
  listener.

## Benchmarking vs. statistics

The benchmarking page (`/statistics/benchmarking`) requires `HospitalPermission::Benchmarking` (or admin/owner) for a single hospital and for "My hospitals", on both sides (#3029). Without it the page falls back to the hospitals the user may benchmark, or to all allocations. Other statistics pages require `HospitalPermission::Statistics`, also for their comparisons: Top Lists, Insights Compare and the overview self-benchmark.

Benchmarking also unlocks the reference hospital comparison in the Analysis Explorer (#1346): only hospitals with Benchmarking for the viewer (admins: any) can be references, checked per viewer on every request, for saved and public views and the CSV export (`ExplorerReferenceComparisonPolicy`). See [analysis-explorer.md](../04-features/statistics/analysis-explorer.md#reference-hospital-comparison-1346).

See [../04-features/statistics/statistics-filter-and-scope.md](../04-features/statistics/statistics-filter-and-scope.md) for how permissions affect filter scopes.

Closure analytics (`/statistics/closure-analytics`) keeps that Statistics grant and
requires `ROLE_PARTICIPANT` (`access_control` and the controllers), like the import pages; it needs
no beta role since #1350. `ClosureAnalyticsHospitalScope`
forces every overview, timeline, event, detail, interval, group and export query
onto `accessibleHospitalIds()`. Administrators may select across
hospitals. The restriction is not applied to other statistics pages, and closures
are not listed in the Analysis Explorer.
