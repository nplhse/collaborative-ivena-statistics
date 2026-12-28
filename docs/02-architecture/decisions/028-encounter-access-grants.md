# ADR 028: Encounter access grants independent of hospital permissions

**Status:** accepted

## Context

Encounter data (ADR 026) is pseudonymised, but still personal health data. The existing access model
does not fit it:

- Explore shows allocations of all hospitals to every participant (ADR 011).
- Hospital grants are a bitmask (ADR 002), and `HospitalPermissionAccess` gives owners and
  administrators every permission on a hospital implicitly.
- Hospitals grant VIEW to people who need the IVENA data, not necessarily the clinical case data.

The pilot needs case-level access that is granted explicitly per person and hospital, and separate
actions for uploading, reviewing matches and viewing cases.

## Decision

### Beta role

`ROLE_ENCOUNTER_BETA` controls participation in the pilot: navigation and encounter pages. It is
inherited by `ROLE_ADMIN`. The role itself grants no access to case data.

### Encounter grants

A separate grant in the `Encounter` context (user, hospital, actions), checked by `EncounterVoter`:

| Action | Allows |
|---|---|
| `UPLOAD` | encounter imports for the hospital, viewing and downloading its retained upload files, reprocessing them and deleting them; does **not** include the key change |
| `REVIEW` | match review decisions; implies `VIEW_CASES` |
| `VIEW_CASES` | case-level views: visit lists, the case card on an allocation, direct URLs |

- Hospital ownership and VIEW or other hospital grants do **not** imply an encounter grant. This
  deliberately deviates from `HospitalPermissionAccess` for this data.
- Administrators (`ROLE_ADMIN`) are treated as holding every grant action (`UPLOAD`, `REVIEW`,
  `VIEW_CASES`) on every hospital without a stored grant. Platform administrators can always reach
  the data technically; the access model says so instead of pretending otherwise. They do not appear as
  grant candidates unless they also have access to the hospital.
- Impersonation needs no special rule: an administrator impersonating a user has exactly that user's
  rights.
- Only users with access to the hospital (owner or hospital grant) can receive an encounter grant.
  Removing that access removes the encounter grant.
- Grants are managed by the hospital owner and by administrators, the same people who manage hospital
  access grants. An owner can grant themselves case access explicitly. Every change is audited.
- The key change (ADR 027) is reserved for the hospital owner and administrators; no grant action
  allows it.
- Import diagnostics (status, counts, reject codes, match diagnostics) never open file content.
  Reprocessing a retained file shows no content either.
- Descriptive aggregates of the own hospital need the beta role, any encounter grant on the hospital
  and the existing `STATISTICS` permission.

### Boundaries

- Every case-level request resolves the hospital of the requested object and checks the grant
  there. A visit of another hospital is not found, including direct URLs.
- The allocation case file in Explore shows encounter data only with `VIEW_CASES` on the
  allocation's hospital. Encounter fields, filters or cards never appear for other hospitals in
  cross-hospital Explore.
- No cross-hospital aggregates in the pilot. A later decision may show aggregates to hospitals that
  contribute the same kind of data themselves.

## Amendment (December 2026, ADR 059, #2889): several own hospitals and per-plugin grants

ADR 059 decides how plugins contribute to statistics. Two of its decisions change this ADR.

- **Several own hospitals.** Aggregates of encounter data over several hospitals are allowed when the viewer holds
  every required permission for each of them. A scope with one hospital without permission does not show the
  aggregate; the scope is never reduced. Aggregates that include other hospitals stay excluded, as in
  [Boundaries](#boundaries).
- **Per-plugin grants (from application 0.5.0).** An encounter grant applies either to all plugins of the hospital,
  including plugins installed later, or to one plugin, identified by its plugin key (ADR 059, #2899). The actions
  (upload, review, view cases) are granted per plugin independently. The hospital's `STATISTICS` permission stays
  required. An analysis that uses several plugins needs the permission for every plugin and every hospital. Grants of
  a removed plugin stay and apply again after a reinstallation.
- **Existing grants** become grants for all plugins. This is deliberate: it keeps every current permission unchanged.
  The release notes tell the hospital managers, so that they can narrow grants to single plugins.
- **Which grant a check needs:**
  - Data of one plugin (its imports, case file sections, Explore entries, statistics): the grant for this plugin.
  - Pages with data of several plugins (the case file of an encounter): only the parts of plugins the viewer holds a
    grant for. The base data of the encounter (age, sex, assignment to the allocation) is visible with a grant for any
    plugin of the hospital.
  - Conflicts and assignments: `REVIEW` for the plugin whose schema proposed the assignment. The assignment of an
    encounter to an IVENA allocation is one shared assignment that the core owns (ADR 037). With this grant the
    reviewer may confirm, correct or remove it, also when this changes indirectly how clinical records of other
    plugins are assigned. A `REVIEW` grant for every plugin at the encounter is not needed. A change of the
    assignment applies to the whole encounter. The `REVIEW` grant of one plugin gives no access to the protected
    clinical content of other plugins. Every change is audited as before.
  - `CHANGE_KEY` and `MANAGE_GRANTS` stay hospital-wide.
- **Implementation (#2900):** the plugin key is stored on the grant (`plugin_key`, null for all plugins). Checks for
  data of one plugin pass `EncounterGrantSubject` (hospital and plugin key) to the voter; a check with the `Hospital`
  alone passes with a grant for any plugin. A contribution belongs to the plugin bundle whose folder holds its class.
  An encounter does not store which schema proposed its assignment: removing it by hand in the case file needs
  `REVIEW` for a plugin with records at the encounter. The grant form fixes the plugin on creation. Details:
  [permission-model.md](../permission-model.md#encounter-grants).
- **Reciprocal sharing** of encounter data across hospitals ("a later decision may show aggregates to hospitals that
  contribute the same kind of data") gets an ADR of its own after the pilot (ADR 059, section 10).

## Consequences

**Positive:**

- Case access is a conscious, per-person, per-hospital decision, visible in the audit log; the only
  standing exception is the platform administrators, which is stated openly
- Uploading, reviewing and viewing can be given to different people
- IVENA access and encounter access stay independent

**Negative:**

- A second grant model next to ADR 002 that owners and administrators must maintain
- Administrators see all encounter data of all hospitals; owners and hospital grants still do not
  imply access. Hospitals must know this (governance: recipients)
- The hospital pages need a link to encounter grant management without a dependency from
  `Allocation` on `Encounter`

## Alternatives

- **Reuse VIEW/IMPORT grants plus the beta role**: rejected; everyone with VIEW on a hospital would
  see case data once they get the role.
- **New bit in the hospital bitmask**: rejected; owners get all bits implicitly, and the bitmask has
  no room for an exception per bit.
- **Administrators only with an explicit grant**: rejected in review of #1046; administrators can
  reach all data anyway (database, impersonation), so a grant requirement would suggest a protection
  that does not exist and only slow down support.
- **Collaborative visibility as in ADR 011**: rejected; case-level clinical data is not shared across
  hospitals.

## References

- [002-hospital-permission-bitmask.md](002-hospital-permission-bitmask.md)
- [011-collaborative-explore-allocation-visibility.md](011-collaborative-explore-allocation-visibility.md)
- [026-encounter-data-context-and-exchange-format.md](026-encounter-data-context-and-exchange-format.md)
- [027-encounter-pseudonym-key.md](027-encounter-pseudonym-key.md)
- [../permission-model.md](../permission-model.md)
- Issues #1044, #1046
