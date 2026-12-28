# Removing a hospital's data

A hospital that leaves the project can ask for its data to be deleted. The removal deletes all data of the hospital;
the hospital row itself stays, because its existence is public ([ADR 052](../02-architecture/decisions/052-account-removal-by-pseudonymisation-in-place.md),
section 9, #1539). It cannot be undone.

## Starting it

The hospital's responsible person and the administrators start it on the hospital edit pages under **Data deletion**
(`/hospitals/{id}/edit/data-removal`); there is no separate entry in the admin. The page shows the rows per step that
would be removed and what stays; the button is enabled once the hospital's name is typed, and a dialog asks once more.
Everyone, administrators included, confirms with the hospital's name, their current password and, when their
two-factor authentication is on, a code from the authenticator app or a backup code (#2515), as for the
[account removal](../04-features/user/account-removal.md). A backup code given together with the right password is
used up (#2528). Wrong values are reported per field and nothing is
queued; five attempts per account within 15 minutes are allowed, counted together with the account removal
(`account_deletion_attempt`). Operators can do the same on the console, which asks only for the hospital's name, and
only when it runs interactively: with `--no-interaction`, for example in a script, `--apply` queues the removal without
asking.

```bash
php bin/console app:hospital:remove-data <hospital-id>            # preview: rows per step
php bin/console app:hospital:remove-data <hospital-id> --apply    # asks for the hospital's name (not with --no-interaction), then queues it
```

Starting it changes the hospital at once:

- it no longer participates and has no responsible person;
- uploads are refused, also for administrators (`hospital.data_removal_requested_at` is set).

The request locks the hospital row until it is stored, so parallel requests start one removal only; the others are
refused as already running (#2690).

The removal also covers plugins that were removed with their data kept
([plugins.md](plugins.md#removing-a-plugin)). The step "Data of removed plugins" runs first. It reads the plugin's
tables from the list that the last deploy with the plugin stored ([Data tables](../02-architecture/plugin-api.md#data-tables)),
empties the audit changes of the plugin's audited rows of the hospital, and deletes the rows of the hospital table by
table, in batches of 10,000 rows (#2888). A table that no longer exists is left out. An installed plugin removes its
data itself, as before.

The data is removed by a worker (`RemoveHospitalDataMessage` on `async_priority_low`). A run
(`hospital_data_removal_run`) records who started it and the state of each step (pending, running, waiting,
completed with the rows removed, failed), so that person and the administrators can follow it like an import: the
page `/hospitals/data-removal/{run}` ticks off the steps as they finish and reloads itself until the run is finished
or failed. The person who started it keeps access to the page although the hospital is no longer theirs, and is told
by the notification `hospital_data_removal.finished` how it ended. While an import of the hospital is still running, its step waits and the job
retries; a retry skips the steps that finished. When it has finished:

- `hospital.data_removed_at` is set and the request time is cleared, so the hospital could take part again later;
- the audit entry `hospital.data_removed` records the rows per step, the routine version and the outcome
  ([audit-log.md](audit-log.md)).

When a step fails, Messenger retries the job (`async_priority_low`, up to three times). Between the attempts the page
shows the step as failed while the run is still running, and no audit entry or notification is written; a retry runs
the failed step again and skips the completed ones. Only when no retry follows does the run end as failed
(`HospitalDataRemovalRetriesExhaustedListener`, #2693): the audit entry records the outcome `failed` and the step
name, and the person who started the removal is told once. The message then stays in the failure transport
([messenger-monitoring.md](messenger-monitoring.md)). Every step can run again, so retrying the message from there
finishes the removal; the success then gets its own audit entry and notification.

## What is removed

The participants run in this order ([extension points](../02-architecture/extension-points.md#hospital-data-removal-participants)):

| Step | Removes |
|------|---------|
| `removed_plugins` | the hospital's rows in the stored data tables of plugins removed with their data kept, in batches, after emptying their audit changes (#2888) |
| `encounters` | encounter imports (attaching schemas first, as the key change), plugin data (ED visit: validation samples, matches, carry-overs, visits), encounters, pending assignments, decisions, key state, encounter grants |
| `imports` | every other import with its allocations, MCI cases, closures, projection rows, rejects, source and reject files, batch run items |
| `allocation` | allocations with their assessments, MCI cases and closures left after the `imports` step (in imports of other hospitals, for example from fixtures), hospital access grants, hospital assignment requests, the counts of IVENA short names found in the hospital's files (the short names assigned to the hospital stay, like its name) |
| `engagement` | upload reminder dispatches |
| `notifications` | notifications scoped to the hospital, naming its id or referring to it (`hospital:<id>`) |
| `statistics` | the hospital's projection rows and closure analysis and volume rows; then the overview materialized views are refreshed (or deferred) and the closure volume cache is cleared |
| `user` | confirmations of the upload authority for the hospital |
| `kpi` | recomputes the daily KPIs of every day the hospital had KPIs, platform totals included |

An installed plugin without encounter schema adds a step of its own, named with its plugin key, in the place its
priority gives it (#2894).

The audit entries stay. Those about every audited row deleted with the hospital lose their `changes`; action,
entity, time, actor and outcome stay (ADR 052, section 9). These are:

| Step | Audited rows whose entries lose their `changes` |
|------|-------------------------------------------------|
| `encounters` | encounter imports (`Import` with its rejected rows, and `EncounterImport`, which allocation imports have too), key state, encounter grants; ED visit plugin: matches, validation samples and validation items |
| `imports` | imports, rejected rows (`ImportReject`), allocations, assessments, MCI cases, closures (`ClosureInterval`) |
| `allocation` | allocations with their assessments, MCI cases and closures left after the `imports` step (in imports of other hospitals, for example from fixtures), hospital access grants, hospital assignment requests |
| `engagement` | upload reminder dispatches |
| `user` | upload authority confirmations (`TermsAcceptance`) |

Rows that are removed together with others (encounter imports and plugin rows with their imports; rejects,
allocations, assessments, MCI cases and closures with their import, or with the hospital when they are left after it)
are cleared just before that deletion, while they can still be found; a step that is retried clears and deletes what
is left. The `allocation` step deletes the allocations left and their assessments in one transaction, so a retry
cannot leave the assessments behind. Import runs write no entries for allocations, assessments, MCI cases, closures
and rejected rows, so these entries come from manual and administrator edits. Catalog rows the hospital's allocations
referred to (for example raw indications) are shared by all hospitals and stay, with their entries.

Referring hospital terms from the free text (`referring_term`) are shared as well. The daily job `referring_term_cleanup`
deletes the open terms that no allocation links to any more, so they are gone at most one day after the removal, or
two days if the term was created on the day of the removal. Terms decided in the review stay
([ADR 054](../02-architecture/decisions/054-free-text-extraction.md#7-referring-hospital-candidate), #3279).

## Beyond the database

| Place | Assessment |
|-------|------------|
| Import source files and rejected rows (`var/imports`, `var/imports/rejects`), encounter upload files | deleted with each import (`ImportFileStorage`) |
| Pending uploads (`PendingImportUploadStore`) | stored per user, not per hospital; expire on their own (`PurgePendingImportUploadsMessage`) |
| Research exports (`var/research/exports`) | aggregates; the hospital column is checked against the minimum and not written. Archives expire after 7 days. Exports that were already released and downloaded are outside the platform |
| Caches | projection results and list counts are keyed by table write versions and recompute after the deletion; the hospital data status cache is invalidated per hospital; the closure volume cache is cleared. Without Redis this is `cache.app` on disk, with Redis the same pools there |
| Messenger messages (`messenger_messages`, failure transport) | import, encounter and rebuild messages that still refer to a deleted import find no import and end without writing. Uploads are refused while the removal runs, so no new import messages for the hospital appear |
| Monitoring (`job_run.hospital_id`) | operational record of scheduled jobs with the id only; stays |
| Closure rebuild queue (`closure_rebuild_request.hospital_id`) | past rebuild requests with the hospital id and the time range they covered, no closure or allocation data; stays |
| Sentry (ADR 034) | `send_default_pii: false`; events can name the hospital in a context. They cannot be removed from the platform; delete them in Sentry if needed, otherwise they expire with the Sentry retention |
| Backups (ADR 038) | stay until the backup retention ends (planned: up to 90 days). A restore re-runs no removal; restore only with the removal in mind |
| Saved explorer views of users that filter on the hospital | stay; they show no data for it any more |

## Effect on statistics

The hospital's allocations, closures and KPIs leave every statistic: populations, numerators and denominators no
longer contain them, for every period. Comparison groups are recomputed from the remaining hospitals; a group that
falls below the minimum of three hospitals is hidden by the existing rules. Released data extracts are not changed.
