# Explore MCI cases

Route: `/explore/mci_case` (`app_explore_mci_case_list`). Detail: `/explore/mci_case/{publicId}` (`app_explore_mci_case_show`).

Requires `ROLE_PARTICIPANT` (`access_control` on `/explore`). This list is already MCI-only: import rows with `manv` or `manv_id` are stored as `mci_case`, not as `allocation`.

## MCI ID

`mci_case.mci_id` keeps the source value (`manv_id`). It groups cases that belong to the same incident, including cases at different hospitals. It is not a unique key and is not treated as a global identity.

Lookup index: `idx_mci_case_mci_id` (non-unique). `allocation_stats_projection` has no MCI column; MCI cases stay outside statistics.

## Filters

Search stays in the page header (`search`, case-insensitive substring on `mci_id` or `mci_title`). The filter drawer offers catalog choices:

| Group | Query |
|---|---|
| Hospital | `hospital` |
| Geography | `state`, `dispatchArea` |
| Arrival | `arrivalFrom`, `arrivalUntil` (`Y-m-d`, inclusive) |
| Care | `urgency`, `transportType`, `speciality`, `department`, `departmentWasClosed` |
| Clinical | `indication` (normalized code), `occasion` (`none` or id), `infection` (`none`, `any`, or id), clinical flags including `isWithPhysician` |

The clinical flags and `departmentWasClosed` are selects with three states (#2822): empty is all cases, `1` yes, `0`
no. MCI cases often leave a flag unknown (`NULL`); "no" keeps only cases where the flag is recorded as no, so yes and
no together can be fewer than all cases.

An invalid filter value is dropped silently and the list shows all cases for that filter (#2874, see
[Invalid query values](explore-allocation-list.md#invalid-query-values)).

`mciId` is an exact match set by the MCI-ID links. `importId` is set from the import detail page. Neither is a select in the drawer. Both stay active when other drawer filters are applied and show up as badges (the import badge uses the import name). Reset clears them together with the other filters.

Opening the list without these parameters shows every accessible MCI case.

**Visible across hospitals by design** ([ADR 044](../../02-architecture/decisions/044-explore-restricted-to-own-hospitals.md), decision 4): unlike allocations, a participant sees MCI cases for every hospital already in the dataset. An MCI only makes sense across all receiving hospitals, and its cases carry very little information beyond the incident itself. The hospital select lists that catalog. The ID filter keeps that visibility model.
