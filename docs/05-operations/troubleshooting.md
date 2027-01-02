# Troubleshooting

## Quick checks

```bash
php bin/console messenger:stats
php bin/console messenger:failed:show
php bin/console about
```

In production, also:

```bash
systemctl --user status messenger
journalctl --user -u messenger -f
```

Logs, Sentry events, the audit log and EasyAdmin name objects by their internal numeric ID. Administrators see that ID in the header of every Explore detail page and can open an object by it: `/explore/{type}/{id}`, for example `/explore/hospital/40` or `/explore/user/12`, redirects to the detail page (#1354).

## System diagnostics in the admin backend

**System → System diagnostics** (`/admin/operations/system-diagnostics`, administrators only, #2666) shows without
SSH access whether the technical basis is in order. Each line has a rating: OK, info (shown without a rating),
warning or error. The page is read-only. The left column shows the runtime (versions, PHP configuration,
extensions), the right column what the application works with (database, security, integrations, directories).

| Section | Lines | Rating |
|---|---|---|
| Health checks | the banner of the admin dashboard (`HealthCheckService`, as `app:check:health`), with links to the monitoring pages | as the checks |
| Versions | application, deployed commit (the `REVISION` file Deployer writes into each release), PHP and SAPI, the `php` constraint of `composer.json`, Symfony, PostgreSQL | info; Composer's platform check already stops an older PHP |
| PHP configuration | upload limit of imports (`app.imports_max_size`), `upload_max_filesize`, `post_max_size`, `memory_limit`, `max_execution_time`, `date.timezone`, `APP_ENV`, `APP_DEBUG` | upload or post limit below the import limit: warning; debug on in `prod`: warning; the rest is info |
| PHP extensions | every `ext-*` in `require` and `suggest` of `composer.json`, OPcache | missing required: error; missing optional: warning; OPcache off in `prod`: warning |
| Database | connection, server time zone and encoding, difference between PHP and database time, pending migrations, schema against the mapping | unreachable: error; more than 5 s difference, pending migrations or schema differences: warning |
| Security | two-factor authentication: available or why not (key missing or invalid, `sodium` missing, demo environment); obligation for administrators (`app.security.two_factor.required_for_admins`); sign-in lock after wrong passwords (`app.security.account_lock.enabled`) | two-factor authentication available: OK; not available: warning, in the demo environment info; obligation on without effect: warning; the rest is info (#2728) |
| Integrations | mail delivery, Sentry, openrouteservice: configured or not | info |
| Writable directories | cache, logs, import files, media library, data extracts, backups, maintenance switch | not writable: error; not created yet: info |

The schema comparison counts the statements `doctrine:schema:update --dump-sql` would run. It can take seconds, so the
page loads it after the rest; run `php bin/console doctrine:schema:validate` for the details.

The page shows no secret: no DSN, password, key, token, host name or environment value, and no `phpinfo()`. The
security lines read only configuration: no key fingerprint and nothing about single accounts. Whether the two-factor
key decrypts the stored secrets is part of the health checks (`two_factor`), not of these lines.
**Copy as text** puts the report into the clipboard in English, for a bug report; the schema comparison is not part of
it.

## Common problems

| Symptom | Likely cause | Quick fix |
|---|---|---|
| Imports/mail stuck in queue | Worker not running | Start/restart worker and inspect queue |
| `/health` shows `messenger_stalled` or `messenger_backlog` | Worker stopped, or one long job blocks a queue | [messenger-monitoring.md](messenger-monitoring.md#messenger_stalled-or-messenger_backlog) |
| `/health` shows `scheduled_jobs: overdue` | Worker does not consume `scheduler_default`, or the job fails | [messenger-monitoring.md](messenger-monitoring.md#scheduled_jobs) |
| Excel upload rejected on import form | `.xls` / `.xlsx` not supported (CSV-only importer) | Export as CSV (`.csv` or `.txt`); see [import-pipeline.md](../04-features/import/import-pipeline.md#upload-validation) |
| `import.run.failed` with reason `file_not_found`, `missing_file_path` or `invalid_file_path` | Missing CSV or invalid path | Verify import file path and file availability |
| Requeue exits with code `2` | Critical error / retry limit | Fix affected import, retry |
| Statistics look outdated | Messenger worker not processing projection rebuild, manual projection SQL, hospital metadata changed, or a failed view refresh (`statistics_materialized_view.refresh_deferred`, `RefreshOverviewMaterializedViews` in the `failed` transport) | Check worker queue and the last `statistics_mv_consistency` run (`views_drifted`, status); run `app:statistics:refresh-mviews --overview --apply` to repair at once |
| Hospital STEMIs missing after May 2025 while NSTEMI looks fine | Mixed-quote IVENA CSV stored `STEMI / \OMI\""` as an unreviewed raw; stats join `indication_normalized_id` | Match the garbled raw in the indication review; see [repair-indication-corruption.md](../04-features/import/repair-indication-corruption.md#a-garbled-raw-that-is-matched-later) |
| Feedback saved, no admin mail | No eligible recipients, or the admins switched the email off | Check that an enabled, verified user has the Admin role and has *Feedback received* → E-Mail ticked under Settings → Notifications |
| Cannot delete a user in EasyAdmin | User still owns a hospital or other rows reference the account | Reassign hospital ownership; disable the account if it must stay; see [admin-entity-coverage.md](admin-entity-coverage.md#user-accounts) |
| Visitors get "Temporarily unavailable" (503) on every page, `/health` shows `database: unreachable` | PostgreSQL down or `DATABASE_URL` wrong | Start the database or fix the variable. The error page needs no database (#1684): its links come from a copy that normal pages keep, so right after `cache:clear` it shows none |
| Mail links point to `localhost` | Missing/wrong `DEFAULT_URI` in prod | Fix `DEFAULT_URI`, clear cache, restart worker |
| Navigation entry missing, in the wrong place or not marked active | Permission of the entry or a parent, provider order, or a route not claimed by the entry | **Admin → System → Configuration → Navigation tree**: find the entry and its visibility reason, or check the route; evaluate for the affected user. See [extension-points.md](../02-architecture/extension-points.md#navigation-tree) |

## Import-specific diagnosis

- Check import logs (channel `import`)
- Inspect reject file and `ImportReject` entries
- For batch runs, optionally:

```bash
./bin/requeue-all-until-done
```

- Analyse reject patterns:

```bash
php bin/console app:import:analyze-rejects --format=md
```

## Recovering statistics data

Statistics read `allocation_stats_projection` and the overview materialized views. Both are derived from the allocations and can be rebuilt at any time. What reaches them (#578):

- Only allocations of accepted rows. Rejected rows stay in `import_reject` and the reject file and are never counted.
- The valid rows of a `PARTIAL` import (5 % to < 35 % rejected) count. A `FAILED` run removes the rows it wrote; an import that shows `FAILED` after a reprocess stopped at a precondition keeps the rows of its last successful run ([import-runs.md](../04-features/import/import-runs.md)).
- Duplicates are removed after every successful import; the newest import wins. Match decisions of a removed duplicate move to the kept allocation ([carry-over](https://github.com/nplhse/cois-ed-visit/blob/main/docs/matching-runs.md#carry-over-on-reprocess)).
- Deleting an import removes its allocations, projection rows and rejects, and refreshes the overview views when a hospital leaves the projection.

When numbers look wrong or outdated, go through these steps in order and stop once they are right:

1. **Worker and scheduled jobs.** Check the queues (see [Quick checks](#quick-checks)) and the last runs of `allocation_projection_rebuild` and `statistics_mv_consistency` under **Admin → System → Monitoring → Job runs** ([messenger-monitoring.md](messenger-monitoring.md)).
2. **Overview views only.** `php bin/console app:statistics:refresh-mviews --overview --apply` repairs state, dispatch area and hospital dimension views without touching the projection ([projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md)).
3. **Failed imports that still hold rows.** `php bin/console app:import:discard-failed-rows` lists them; `--apply` removes the rows marked `discard` ([import-runs.md](../04-features/import/import-runs.md#cleaning-up-older-failed-imports)). Run this before a full rebuild, which includes every import that still has allocations.
4. **Duplicates.** `php bin/console app:statistics:deduplicate-projection` reports them, `--apply` removes them.
5. **Full rebuild.** `php bin/console app:statistics:rebuild-projection --apply` truncates the projection, rebuilds it import by import and refreshes the overview views. Statistics are incomplete while it runs; a measured full rebuild of 2.3 million rows took about two minutes, so prefer a quiet hour or maintenance mode. Progress and failures are recorded as job `allocation_projection_full_rebuild` ([observability-sentry.md](observability-sentry.md)).
6. **Rejected rows.** `php bin/console app:import:analyze-rejects --format=md` exports reject patterns ([reject-analysis.md](../04-features/import/reject-analysis.md)). After fixing the cause (catalog entry, mapping), reprocess the affected imports on their detail page or with `app:import:start`; only reprocessing brings rejected rows into the statistics.

## Symfony-specific pitfalls

- Cache not cleared after configuration changes
- Missing or inconsistently changed `APP_SECRET`
- Re-imported cases counted twice after a secret change: `APP_HASH_KEY` was changed or was empty while `APP_SECRET` was rotated ([secrets and rotation](../06-reference/configuration.md#secrets-and-rotation))
- Different Messenger routing between `dev`, `test`, and `prod`
- Database wiped unexpectedly: `make purge`, `make reset`, `make fixtures`, `composer load-fixtures` and `composer setup-dev` replace the database after a question. They refuse a database with real imports, such as a mirror of production, but not one without. Answer no to keep the data; use `make upgrade-dev` instead.
- `upgrade-dev` fails on test DB with `Duplicate table` (e.g. `messenger_messages`): the test database was likely created with `schema:create` and is out of sync with migrations. Run `make upgrade-dev` again after updating to the current workflow, or manually `symfony composer setup-test-env` to recreate the test DB. Your dev/mirror database is not affected.
- Functional tests fail after a dependency upgrade with `Class "Symfony\Component\VarExporter\Internal\Hydrator" not found` (often when rendering UX Icons): the test cache in `var/cache/test` is stale. Run `bin/console cache:clear --env=test` once, or `symfony composer setup-test-env` (also clears the test cache). `make upgrade-dev` runs `setup-test-env` automatically.

## Further reading

- Deployment / ops: [deployment.md](deployment.md)
- Import flow: [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md)
- Sentry / observability: [observability-sentry.md](observability-sentry.md)
- CSP / Sentry triage: [content-security-policy.md](content-security-policy.md)
