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

## Common problems

| Symptom | Likely cause | Quick fix |
|---|---|---|
| Imports/mail stuck in queue | Worker not running | Start/restart worker and inspect queue |
| `/health` shows `messenger_stalled` or `messenger_backlog` | Worker stopped, or one long job blocks a queue | [messenger-monitoring.md](messenger-monitoring.md#messenger_stalled-or-messenger_backlog) |
| `/health` shows `scheduled_jobs: overdue` | Worker does not consume `scheduler_default`, or the job fails | [messenger-monitoring.md](messenger-monitoring.md#scheduled_jobs) |
| Excel upload rejected on import form | `.xls` / `.xlsx` not supported (CSV-only importer) | Export as CSV (`.csv` or `.txt`); see [import-pipeline.md](../04-features/import/import-pipeline.md#upload-validation) |
| `import.failed.precondition` | Missing CSV or invalid path | Verify import file path and file availability |
| Requeue exits with code `2` | Critical error / retry limit | Fix affected import, retry |
| Statistics look outdated | Messenger worker not processing projection rebuild, manual projection SQL, hospital metadata changed, or a failed view refresh (`statistics_materialized_view.refresh_deferred`, `RefreshOverviewMaterializedViews` in the `failed` transport) | Check worker queue and the last `statistics_mv_consistency` run (`views_drifted`, status); run `app:statistics:refresh-mviews --overview` to repair at once |
| Hospital STEMIs missing after May 2025 while NSTEMI looks fine | Mixed-quote IVENA CSV stored `STEMI / \OMI\""` as an unreviewed raw; stats join `indication_normalized_id` | Production runbook: [repair-indication-corruption.md](../04-features/import/repair-indication-corruption.md) |
| Audit log full of `Assessment` / `create` entries | Assessments were audited during import before fix #288 | `app:audit:purge-import-assessments --dry-run`, then `--execute`; see [audit-log-maintenance.md](audit-log-maintenance.md) |
| Feedback saved, no admin mail | No eligible recipients, or the admins switched the email off | Check that an enabled, verified user has the Admin role and has *Feedback received* → E-Mail ticked under Settings → Notifications |
| Cannot delete a user in EasyAdmin | User still owns a hospital or other rows reference the account | Reassign hospital ownership; disable the account if it must stay; see [admin-entity-coverage.md](admin-entity-coverage.md#user-accounts) |
| Visitors get "Temporarily unavailable" (503) on every page, `/health` shows `database: unreachable` | PostgreSQL down or `DATABASE_URL` wrong | Start the database or fix the variable. The error page needs no database (#1684): its links come from a copy that normal pages keep, so right after `cache:clear` it shows none |
| Mail links point to `localhost` | Missing/wrong `APP_URL` in prod | Fix `APP_URL`, clear cache, restart worker |
| Navigation entry missing, in the wrong place or not marked active | Permission of the entry or a parent, provider order, or a route not claimed by the entry | **Admin → System → Configuration → Navigation tree**: find the entry and its visibility reason, or check the route; evaluate for the affected user. See [extension-points.md](../02-architecture/extension-points.md#navigation-tree) |

## Import-specific diagnosis

- Check import logs (channel `import`)
- Inspect reject file and `ImportReject` entries
- For batch runs, optionally:

```bash
./scripts/import/requeue-all-until-done.sh
```

- Analyse reject patterns:

```bash
php bin/console app:import:analyze-rejects --format=md
```

## Recovering statistics data

Statistics read `allocation_stats_projection` and the overview materialized views. Both are derived from the allocations and can be rebuilt at any time. What reaches them (#578):

- Only allocations of accepted rows. Rejected rows stay in `import_reject` and the reject file and are never counted.
- The valid rows of a `PARTIAL` import (5 % to < 35 % rejected) count. A `FAILED` run removes the rows it wrote; an import that shows `FAILED` after a reprocess stopped at a precondition keeps the rows of its last successful run ([import-runs.md](../04-features/import/import-runs.md)).
- Duplicates are removed after every successful import; the newest import wins. Match decisions of a removed duplicate move to the kept allocation ([carry-over](../04-features/encounter/README.md#carry-over-on-reprocess)).
- Deleting an import removes its allocations, projection rows and rejects, and refreshes the overview views when a hospital leaves the projection.

When numbers look wrong or outdated, go through these steps in order and stop once they are right:

1. **Worker and scheduled jobs.** Check the queues (see [Quick checks](#quick-checks)) and the last runs of `allocation_projection_rebuild` and `statistics_mv_consistency` under **Admin → System → Monitoring → Job runs** ([messenger-monitoring.md](messenger-monitoring.md)).
2. **Overview views only.** `php bin/console app:statistics:refresh-mviews --overview` repairs state, dispatch area and hospital dimension views without touching the projection ([projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md)).
3. **Failed imports that still hold rows.** `php bin/console app:import:discard-failed-rows` lists them; `--force` removes the rows marked `discard` ([import-runs.md](../04-features/import/import-runs.md#cleaning-up-older-failed-imports)). Run this before a full rebuild, which includes every import that still has allocations.
4. **Duplicates.** `php bin/console app:statistics:deduplicate-projection --dry-run`, then without `--dry-run`.
5. **Full rebuild.** `php bin/console app:statistics:rebuild-projection` truncates the projection, rebuilds it import by import and refreshes the overview views. Statistics are incomplete while it runs; a measured full rebuild of 2.3 million rows took about two minutes, so prefer a quiet hour or maintenance mode. Progress and failures are recorded as job `allocation_projection_full_rebuild` ([observability-sentry.md](observability-sentry.md)).
6. **Rejected rows.** `php bin/console app:import:analyze-rejects --format=md` exports reject patterns ([reject-analysis.md](../04-features/import/reject-analysis.md)). After fixing the cause (catalog entry, mapping), reprocess the affected imports on their detail page or with `app:import:start`; only reprocessing brings rejected rows into the statistics.

## Symfony-specific pitfalls

- Cache not cleared after configuration changes
- Missing or inconsistently changed `APP_SECRET`
- Re-imported cases counted twice after a secret change: `APP_HASH_KEY` was changed or was empty while `APP_SECRET` was rotated ([secrets and rotation](../06-reference/configuration.md#secrets-and-rotation))
- Different Messenger routing between `dev`, `test`, and `prod`
- Database wiped unexpectedly: `make warmup` no longer runs `setup-env`. Avoid `make purge`, `make reset`, `symfony composer setup-database`, `make install-dev` and `make fixtures` if you need to keep an existing mirror DB; use `make upgrade-dev` instead.
- `upgrade-dev` fails on test DB with `Duplicate table` (e.g. `messenger_messages`): the test database was likely created with `schema:create` and is out of sync with migrations. Run `make upgrade-dev` again after updating to the current workflow, or manually `symfony composer setup-test-env` to recreate the test DB. Your dev/mirror database is not affected.
- Functional tests fail after a dependency upgrade with `Class "Symfony\Component\VarExporter\Internal\Hydrator" not found` (often when rendering UX Icons): the test cache in `var/cache/test` is stale. Run `bin/console cache:clear --env=test` once, or `symfony composer setup-test-env` (also clears the test cache). `make upgrade-dev` runs `setup-test-env` automatically.

## Further reading

- Deployment / ops: [deployment.md](deployment.md)
- Import flow: [../04-features/import/import-pipeline.md](../04-features/import/import-pipeline.md)
- Sentry / observability: [observability-sentry.md](observability-sentry.md)
- CSP report-only / Sentry triage: [content-security-policy.md](content-security-policy.md)
