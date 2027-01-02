# Console commands

Symfony console commands for operations, repair, and development. Shell scripts in `bin/ops/` are documented separately in [../05-operations/backup-restore.md](../05-operations/backup-restore.md).

## Conventions

These rules hold for every `app:*` command, development and demo commands included (#953). New commands follow them;
a command that cannot is listed as an exception here.

### Naming

```text
app:<context-or-group>:<verb-noun>
app:<context-or-group>:<subject>:<verb-noun>   # sub-features, e.g. app:statistics:explorer-views:sync
```

- The middle part is the bounded context (`import`, `statistics`, `encounter`, `user`, …) or one of the operator
  groups `geo`, `media`, `backup`, `reference`, `demo`, `generate`, `dev`, `database` and `fixtures`.
- Read-only diagnostics of any context live under `app:check:<subject>` ([Checks](#checks)). Checks that belong to
  one tool stay in its group: `app:generate:check-catalog`, `app:backup:verify`, `app:reference:validate`,
  `app:generate:patterns:validate`.
- `app:demo:*`, `app:generate:*` and `app:dev:*` exist only in development, test and demo environments.
- Names are not kept as aliases when a command is renamed; [upgrading.md](../05-operations/upgrading.md) lists the old
  names.
- Since Symfony 8.2 a command can also be called with spaces instead of colons: `bin/console app check health`
  runs `app:check:health`. Scripts and docs use the colon form. The application defines no grouped parent commands
  (#2462).

### Arguments and options

The same concept has the same option in every command:

| Concept | Option | Notes |
|---|---|---|
| One entity the command acts on | positional argument with the integer ID | `app:import:start <id>`, `app:user:delete <user>`, `app:generate:run:show <run>` |
| Scope or filter | `--hospital=<id>`, `--dispatch-area=<id>`, `--state=<id>`, `--import=<id>`, `--user=<id>`, `--notify-user=<id>` | Always the integer ID, never a public id, hash, username or name. Repeatable where a command takes several. |
| Day range | `--from=YYYY-MM-DD`, `--to=YYYY-MM-DD`, `--days=N` | Both days inclusive. `--from` without `--to` runs through yesterday; `--to` needs `--from`; `--days` is the relative shortcut and cannot be combined with `--from`; at most 366 days. Shared helper: `App\Shared\UI\Console\Input\DayRange` (also part of the plugin API). |
| Month range | `--from=YYYY-MM`, `--to=YYYY-MM` | Generator commands only; both months inclusive. |
| Write the changes | `--apply` | See [Preview and `--apply`](#preview-and---apply). |
| Replace existing values or files | `--overwrite` | Never means "execute". |
| Output file / directory | `--output=<file>`, `--output-dir=<dir>` | |
| Output format | `--format=table\|json` | `table` is the default. |
| Number of rows | `--limit=N` | |

Retired option names: `--dry-run`, `--execute`, `--force`, `--persist`, `--send`, `--run`, `--confirm-destructive`,
`--yes` (all replaced by `--apply` or `--overwrite`), `--json` (`--format=json`), `--date` (`--from`/`--to`),
`--*-id` (`--hospital`, `--dispatch-area`, `--state`, …), `--dir` (`--output-dir`).

### Preview and `--apply`

A command that changes persistent state (database rows, stored results, queued messages, sent emails, deleted files)
only shows what it would do and changes nothing unless `--apply` is given.

- The preview shows the scope and, where the service can compute it without writing, the counts. It ends with a
  `Dry run: …` note that names `--apply`. A preview exits with `0`.
- `--apply` never skips validation: invalid options and failed checks stop the command with or without it.
- Commands that ask before something destructive (`app:backup:restore`, `app:dev:reset-operational-data`, `app:hospital:remove-data`) still ask
  with `--apply`; with `--no-interaction`, `--apply` counts as the confirmation. `app:demo:hospital:create` asks
  interactively and writes without asking with `--apply`; with `--no-interaction` and without `--apply` it only shows
  the summary.
- The scheduled jobs call the services, not the commands, and are not affected by `--apply`
  ([Scheduler equivalents](#scheduler-equivalents)).

Exceptions that act without `--apply`:

| Command | Why |
|---|---|
| `app:maintenance on\|off` | The argument is the action |
| `app:fixtures:load` | Creates the first sample data without a question; asks before it deletes existing data, or takes `--replace-data` |
| `app:fixtures:load-plugins` | Adds missing sample data of the plugins and deletes nothing |
| `app:backup:create` | Writes a new backup and changes nothing else |
| `app:user:create`, `app:user:delete`, `app:user:promote-admin`, `app:user:demote-admin`, `app:user:reset-two-factor`, `app:user:unlock` | Interactive; ask for confirmation and show the username |
| `app:import:start <id>`, `app:generate:run:retry <run>` | One explicit action on one import or run |
| File writers: `app:demo:csv`, `app:generate:encounter-files`, `app:generate:patterns:write-defaults`, `app:dev:generate-encoding-csv`, `app:reference:export`, `app:reference:propose-from-rejects`, `app:encounter:curation:export` | Write files only and change no state; `app:generate:patterns:write-defaults` replaces an existing file only with `--overwrite` |

Read-only commands (`app:check:*`, lists, `show` and `verify` commands without `--apply`) never write.

### Output

- `SymfonyStyle`: a `title` where the command does several steps, `table` or `definitionList` for results, `note` for
  the preview, `success`, `warning` and `error` for the outcome.
- A summary names what was processed, skipped, failed or queued.
- A progress bar only when the total is known anyway; otherwise one message per phase.
- `--format=json` writes only the JSON document to standard output.

### Exit codes

| Code | Meaning |
|---|---|
| `0` | Success, including a preview and "nothing to do" |
| `1` | Failure or partial failure |
| `2` | Invalid input or a missing prerequisite (`Command::INVALID`) |

Documented special codes: `app:import:requeue-all` (`2` also for a stop by signal or too many retries),
`app:import:start`, and `app:check:health` (`0` healthy, `1` degraded, `2` unhealthy, `3` unknown format). Each
command names its codes in its description.

### Example

```bash
php bin/console app:kpi:aggregate --from=2026-11-01              # preview: 1 November through yesterday
php bin/console app:kpi:aggregate --from=2026-11-01 --apply      # write
php bin/console app:geo:geocode-hospitals --state=7 --apply --overwrite
php bin/console app:check:health --format=json
```

### Registration

Commands are invokable classes with `#[AsCommand]` and autoconfiguration via `config/services.yaml`; logic lives in application services, the command only reads the input and renders the result. DataFixtures commands are registered only in `dev`, `test` and `demo` via `config/services/foundry.yaml`; some are further limited with `#[When]` or an environment check.

---

## Command reference

### Checks

Read-only diagnostics. They never write data or repair anything and need no `--apply`.

| Command | Purpose |
|---|---|
| `app:check:environment` | Validate required environment variables (`--check-profile=prod\|beta\|dev`, `--skip-database`). Exit code `1` when a check fails, `2` for an unknown profile. See [configuration.md](configuration.md#appcheckenvironment), [../05-operations/deployment.md](../05-operations/deployment.md). |
| `app:database:confirm-reset` | First step of `make purge` and `make reset`. Fails outside `dev` and `demo`, fails in `dev` when the database holds real imports, and asks before an existing installation is deleted. `--replace-data` replaces only the question. Changes nothing itself. |
| `app:check:health` | Run the checks of `GET /health` locally and show every result, including checks that could not run. `--format=json` for scripts. Exit codes `0` healthy, `1` degraded, `2` unhealthy, `3` unknown format. See [../05-operations/health-check.md](../05-operations/health-check.md#console-appcheckhealth). |
| `app:check:dispatch-areas` | List dispatch areas with allocations but no complete map shape, and districts assigned across a state border. Exit code `1` if an area with allocations has no complete shape. See [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md). |
| `app:check:indication-review` | Consistency of the indication raw review data (legacy migration, allocations, projection). `--format=json`, `--show-samples`. Exit code `1` when a FAIL check reports issues. See [../04-features/allocation/indication-normalization.md](../04-features/allocation/indication-normalization.md). |
| `app:check:closure-volume` | Closure volume data (ADR 015): reference quality per scope, derived coverage and gaps, closures at export boundaries, and events that would be provisional with a symmetric window (`--weeks`, default 4). `--hospital=<id>` limits the scope. |

### Import

| Command | Purpose |
|---|---|
| `app:import:start <importId>` | Dispatch a single import job via Messenger. The import type is resolved from the Import. The worker records the run in `job_run` with trigger `console`. `--notify-user=<user id>` sets the run initiator. Dispatches at once (an explicit single action, no `--apply`). |
| `app:import:requeue-all` | Re-queue allocation imports sequentially with resume/checkpoint support, with `--apply`; without it the command only lists what it would dispatch. `--import=<id>` (repeatable or comma-separated) limits the imports, `--notify-user=<user id>` sets the run initiator. See [../04-features/import/batch-requeue.md](../04-features/import/batch-requeue.md). |
| `app:import:derive-export-periods` | Derive `import.export_starts_at` / `export_ends_at` from imported rows (allocations first, then closures). Dry run by default; `--apply` writes and requests a closure rebuild per changed hospital. `--hospital=<id>` limits the scope, `--show-unchanged` lists every import. Manual periods are kept. See [../04-features/statistics/closure-architecture.md](../04-features/statistics/closure-architecture.md). |
| `app:import:derive-data-coverage` | Calculate the data coverage summary of completed imports that have none yet. Dry run by default; `--apply` writes. `--hospital=<id>` limits the scope, `--all` recalculates stored summaries too. See [../04-features/import/data-coverage.md](../04-features/import/data-coverage.md). |
| `app:import:format-profiles` | Summarise the file format variants (encoding, line endings, quoting, …) of allocation and closure imports per hospital and import type, from the stored format profiles. Read only. `--hospital=<id>` and `--type=allocation\|closure` limit the scope. See [../04-features/import/format-profile.md](../04-features/import/format-profile.md). |
| `app:import:backfill-short-names` | Collect the IVENA hospital short names from the stored allocation and closure files and store them; clear cases are assigned to a hospital, the rest stays unassigned and is listed per hospital with the rows that imports skip. Dry run by default; `--apply` writes. Names assigned before keep their hospital. See [../04-features/allocation/hospital-short-names.md](../04-features/allocation/hospital-short-names.md). |
| `app:import:analyze-rejects` | Aggregate and export import rejects for transformer planning. See [../04-features/import/reject-analysis.md](../04-features/import/reject-analysis.md). |

### Reference catalog

| Command | Purpose |
|---|---|
| `app:reference:import` | Import a JSON reference catalog package (`--source=`, default `catalog.json` in `app.backup.reference_dir`, i.e. `var/reference/catalog.json`). `--mode=add` (default) validates it, matches rows by id then natural key, creates missing rows with the package ids and never changes existing ones; one conflict stops it before any write. `--mode=replace` restores the whole catalog from a complete package in one transaction; it refuses while operational data, permissions, projections or saved views refer to the catalog, while queues hold messages, or while another restore or reset runs. Without `--apply` it only prints the plan; `--user=<user id>` sets `createdBy` (default: the active administrator with the lowest ID). Clears the reference data cache. See [../04-features/import/reference-catalog.md](../04-features/import/reference-catalog.md). |
| `app:reference:export` | Write the current DB catalog into one JSON package (`--output=`, default `catalog-<timestamp>.json` in `app.backup.reference_dir`, i.e. `var/reference/`; optional `--types=`, `--notes=`). Rows carry their public ids and refer to each other by id. The package is checked like `app:reference:validate` before it is written; nothing is written when the data has problems. See [ADR 020](../02-architecture/decisions/020-portable-reference-catalog.md). |
| `app:reference:validate` | Check a JSON reference catalog package (`--source=`, default `catalog.json` in `app.backup.reference_dir`, i.e. `var/reference/catalog.json`) without importing it: format and version, types, field rules, ids, references, counts and checksum. Lists every problem with its path in the file. See [ADR 020](../02-architecture/decisions/020-portable-reference-catalog.md). |
| `app:reference:propose-from-rejects` | Read-only on rejects: write a report directory (`report.md`, requeue ID list) with catalog values that rejects miss. Add them through the admin pages, then requeue. |

### Encounter curation

| Command | Purpose |
|---|---|
| `app:encounter:curation:export` | Write the curated MTS catalog (curated entries, aliases to them, assignments) and the plausibility problem areas (PZC codes, rules) into one JSON package (`--output=`, default `var/encounter/curation-<Ymd-His>.json`; `--notes=`). No provisional entries, snapshots, counts or hospital data. Validated before it is written. See [curation-package.md](https://github.com/nplhse/cois-ed-visit/blob/main/docs/curation-package.md) of the ED visit plugin. |
| `app:encounter:curation:import` | Add a curation package to this instance (`--source=`, required): adds missing rows, skips identical ones, reports every difference as a conflict; one conflict stops it before any write. Never changes, moves or deletes. Rebuilds the seed draft when areas changed; activation stays manual. Without `--apply` it only prints the plan; `--user=<user id>` (default: the user `admin`) is the audit actor. |

### Encounter

Writing commands preview without `--apply`. `--hospital` is the integer hospital ID; `--from`/`--to` of the matcher commands are arrival days (`YYYY-MM-DD`, both inclusive; without `--to` through yesterday). Details: [../04-features/encounter/README.md](../04-features/encounter/README.md).

| Command | Purpose |
|---|---|
| `app:encounter:match --hospital=<id> --from=<day> [--to=<day>]` | Link ED visits with the IVENA allocations of a hospital and period (production matcher); existing links and decisions stay. |
| `app:encounter:evaluate-matcher --hospital=<id> --from=<day>` | Replay the matcher with changed thresholds or points and report correct links per score band. Read-only. |
| `app:encounter:learn-plausibility [--from=<day>] [--to=<day>]` | Learn a draft snapshot of the plausibility table (ADR 033); activation stays manual. |
| `app:encounter:retry-assignments [--hospital=<id>]` | Retry further encounter records that wait without encounter. |
| `app:encounter:clean-up [--hospital=<id>]` | Remove encounters without clinical records (the IVENA allocation stays). |
| `app:encounter:delete-expired-source-files` | Delete encounter upload files past the retention period (the scheduler runs it daily). |
| `app:encounter:mts-catalog:backfill-first-seen` | Create provisional MTS catalog entries for stored codes that resolve to nothing (ADR 032). |

### Allocation

| Command | Purpose |
|---|---|
| `app:hospital:remove-data <id>` | Remove all data of a hospital; the hospital row stays, no longer participates and loses its responsible person (#1539). Previews the rows per step; with `--apply` it asks for the hospital's name (with `--no-interaction`, `--apply` counts as the confirmation) and queues the removal. See [hospital-data-removal.md](../05-operations/hospital-data-removal.md). |
| `app:allocation:backfill-indications` | Repair tool: sync normalized indication fields (not for routine use), with `--apply`; without it the command only counts the rows. After matching a raw in the UI, prefer the `async_priority_low` backfill job; use `--rebuild-projection` if updating the projection too. See [../04-features/allocation/indication-normalization.md](../04-features/allocation/indication-normalization.md) and the STEMI path-B steps in [../04-features/import/repair-indication-corruption.md](../04-features/import/repair-indication-corruption.md). |
| `app:allocation:evaluate-free-text` | Count fill rate, lengths, keyword and personal-data patterns and EMS radio call signs in the IVENA free text `allocation.notes` (#1571). Prints counts only, never text; counts from 1 to 9 in breakdowns are shown as `< 10` (`--min-cell`). `--hospital=<id>`, `--from`/`--to`, `--by=total\|hospital\|month`, `--format=json`. Read only. Exit code `2` for invalid options. See [../04-features/allocation/free-text-evaluation.md](../04-features/allocation/free-text-evaluation.md). |
| `app:allocation:extract-free-text` | Free-text extraction (ADR 054). Without `--apply` a dry run over every stored free text that writes nothing; with `--apply` the backfill of the allocations not yet extracted with the current extractor version (vehicle links and version, in batches of 5,000; can be repeated). Prints counts only, never text, call signs or codes. See [../04-features/allocation/free-text-extraction.md](../04-features/allocation/free-text-extraction.md). |

### Geographic data

| Command | Purpose |
|---|---|
| `app:geo:geocode-hospitals` | Geocode hospital street addresses via OpenRouteService. Scope: exactly one of `--hospital`, `--dispatch-area`, `--state`. Optional `--participating-only` for area/state. Default: dry-run. Writes only with `--apply`. Existing coordinates are skipped unless `--overwrite`. Runbook: [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md). |
| `app:geo:fetch-isochrones` | Fetch destination isochrones (5–50 minutes) and store GeoJSON under `var/geo/hospital-isochrones/{stateId}/{publicId}.geojson`. Same scope options as geocode. Skips an existing file only when its stored origin still matches the hospital coordinates. Rate-limit abort is resumable. Runbook: [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md). |
| `app:geo:prepare-location <slug>` | Prepare a location for offline use (demo): coordinates from an address (`--street`, `--postal-code`, `--city`; geocoded), a manual pin (`--lat`, `--lng`) or an existing hospital (`--from-hospital`), plus destination isochrones. Stores `var/geo/prepared-locations/<slug>.json`. Default: dry-run; `--apply` calls OpenRouteService when needed (at most 2 requests) and writes; `--overwrite` replaces an existing slug. Runbook: [../05-operations/hospital-geodata.md](../05-operations/hospital-geodata.md#prepared-locations-offline-use). |
| `app:geo:list-prepared-locations` | List prepared locations (slug, label, address, coordinates, bands, date). Read-only, offline. |
| `app:geo:apply-prepared-location <slug> --hospital=` | Apply a prepared location to a hospital without network access: sets coordinates, fills an empty address, writes the isochrone file. Default: dry-run; `--apply` writes; different existing coordinates need `--overwrite`. |

### Statistics

| Command | Purpose |
|---|---|
| `app:statistics:rebuild-projection` | Truncate and rebuild `allocation_stats_projection` per import (with `--apply`; without it the command only counts the imports). Recorded as one `job_run` (job `allocation_projection_full_rebuild`, trigger `console`). See [../04-features/statistics/projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md). |
| `app:statistics:rebuild-closure-volume-projection` | Rebuild closure analysis and `closure_volume_hour` for every hospital, or only `--hospital=<id>` (repeatable), with `--apply`; without it the command only shows the scope. `--reference-window=backward` uses all reference weeks before the event instead of the symmetric window, for comparison runs only. Prints duration, the retained partition heap and the process peak memory; `job_run.metrics` records the window. See [../04-features/statistics/closure-architecture.md](../04-features/statistics/closure-architecture.md). |
| `app:statistics:closure-rebuild-requests` | List unconsumed closure rebuild requests (read-only without `--apply`) with hospital, changed range (or whole hospital) and state. `--hospital=<id>` filters; with `--apply`, `--retry-failed` re-queues parked requests, `--run` processes the open requests now as the worker does (incremental where they carry a range) and prints the step profile. |
| `app:statistics:refresh-mviews` | Refresh materialized views manually (`--overview` for the overview group) with `--apply`; without it the command only names the views. |
| `app:statistics:warm-caches` | Queue the warming of the default views of Benchmarking, Case Flow, the overview, closed department assignments, the transport time profile and Closure Analytics for the worker, with `--apply`. Every deploy runs it. See [result cache](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection). |
| `app:statistics:deduplicate-projection` | Report duplicate projection/allocation rows; `--apply` removes them and refreshes the overview views. |
| `app:statistics:explorer-views:sync` | Seed or update Analysis Explorer system demo views with `--apply`; without it the command only counts what it would create, update or skip. See [../04-features/statistics/analysis-explorer.md](../04-features/statistics/analysis-explorer.md). |

### KPI, analytics, and engagement

| Command | Purpose |
|---|---|
| `app:kpi:aggregate` | Aggregate daily KPIs into `kpi_daily` for `--from`/`--to` or the last `--days` (default 30) ending yesterday, with `--apply`; without it the command only lists the days. Scheduler equivalent; see [../04-features/kpi/kpi-aggregation.md](../04-features/kpi/kpi-aggregation.md). |
| `app:analytics:aggregate` | Aggregate completed usage-analytics days (`--from`/`--to` or the last `--days`, default 1) and purge expired raw events, with `--apply`; without it both are previewed. Scheduler equivalent; see [../04-features/analytics/aggregation-and-retention.md](../04-features/analytics/aggregation-and-retention.md). |
| `app:reminder:send --hospital=ID` | Show the monthly submission reminder email of a hospital (HTML, or `--output=<file>`); `--apply` sends it to the owner. `--date` sets the reference date (absolute or relative, e.g. `-1 month`). |

### Storage

| Command | Purpose |
|---|---|
| `app:storage:analyze` | Measure storage usage now and print it by category and location. Dry run by default; `--apply` stores today's measurement like the scheduled job and triggers storage alerts and the daily report unless `--no-notify` is given. `--format=json`, `-v` lists every contributor. Exit code `1` when files or database could not be measured or another measurement is running. See [../04-features/storage/README.md](../04-features/storage/README.md). |

### Backup

| Command | Purpose |
|---|---|
| `app:backup:create` | Create a full backup (database and files) with a manifest and checksums in `--output-dir` (default `BACKUP_DIR` or `var/backups`). Shows the plan and asks; `--no-interaction` for cron. Writes no application data, so it needs no `--apply`. See [../05-operations/backup-restore.md](../05-operations/backup-restore.md). |
| `app:backup:verify [backup]` | Verify a backup: manifest, checksums, database dump and file archives. Read-only. |
| `app:backup:restore [backup]` | Show the restore plan; with `--apply` replace the database and the file directories (asks unless `--no-interaction`). `--keep-previous` keeps the current state until the restore is complete. |

### Feedback

| Command | Purpose |
|---|---|
| `app:feedback:quarantine-summary` | Count the quarantined feedback since the last summary; `--apply` sends the summary now. |
| `app:feedback:reclassify` | Check existing feedback against the spam rules; `--apply` moves matches into quarantine. |
| `app:feedback:purge-quarantine` | Count quarantined feedback past its retention; `--apply` deletes it. |

### Maintenance

| Command | Purpose |
|---|---|
| `app:maintenance on\|off\|status` | Switch the maintenance mode or show its status (ADR 046). An explicit action, so no `--apply`; Deployer switches it on and off. |

### Notification

| Command | Purpose |
|---|---|
| `app:notification:reconcile` | Publish the notifications of business outcomes in a time range again (`--from`, `--to` as absolute dates or relative to the application clock, e.g. `-2 days`; default: the last 24 hours) and dispatch deliveries that are still pending, with `--apply`; without it the command only checks the range. Deduplication prevents duplicates. The range may not reach further back than the shortest deduplication period (7 days by default). The hourly scheduler job does the same for the default range. See [../04-features/notification/README.md](../04-features/notification/README.md#recovery). |

### Research

| Command | Purpose |
|---|---|
| `app:research:grant-export-access` | Limit the export role of data extract requests (`RESEARCH_DATABASE_URL`) to `SELECT` on the allowlisted columns and revoke everything else, with `--apply`; without it the command only lists the statements. Deployer runs it with `--apply` after the migrations. See [../04-features/research/README.md](../04-features/research/README.md). |

### Content

| Command | Purpose |
|---|---|
| `app:media:verify` | Verify the media files against the media library (existence, size, rolling SHA-256; `--full` hashes all) and, with `--apply`, delete files no media item refers to after 24 hours and store the result; without it the command only reports. Exit code `1` when files are missing or damaged. The scheduler runs the same check daily. See [../04-features/content/media-storage.md](../04-features/content/media-storage.md). |

### User

| Command | Purpose |
|---|---|
| `app:user:create` | Interactively create an enabled, email-verified user. Optionally grant `ROLE_ADMIN`. No default credentials. When the online check for leaked passwords is not reachable, only the rules for length and strength apply, and the command says so. See [../05-operations/deployment.md](../05-operations/deployment.md). |
| `app:user:promote-admin <user>` | Grant `ROLE_ADMIN` to an existing user identified by its **ID**. Asks for confirmation. |
| `app:user:demote-admin <user>` | Remove `ROLE_ADMIN` from an existing user identified by its **ID**. Asks for confirmation. Refuses when no other administrator remains who can sign in (enabled, verified, not removed). |
| `app:user:delete <user>` | Delete an existing user identified by its **ID**, for registrations without history such as spam accounts. Asks for confirmation. Refuses when the user is an administrator and no other administrator remains who can sign in, still owns hospitals, or has history: it lists every table and column that refers to the account (`AccountHistoryQuery`, ADR 052). Accounts with history are removed with *Remove account* in the admin instead. |
| `app:user:reset-two-factor <user>` | Switch off two-factor authentication (#1357, ADR 040) of a user identified by its **ID**, for an administrator who lost the authenticator app and the backup codes and has no other administrator to reset it. Asks for confirmation, writes an audit entry (`user.two_factor.reset_by_console`) and tells the user by mail. |
| `app:user:unlock <user>` | Lift the sign-in lock (#1762, #2506) of a user identified by its **ID**, when the page *Sign-in security* in the admin area cannot be reached. Asks for confirmation and writes the same audit entry as that page (`user.login.account_unlocked`). An account without a current lock needs nothing. |

### Doctrine / ad-hoc SQL

| Command | Purpose |
|---|---|
| `dbal:run-sql '…'` | Run a single SQL statement (ops one-offs). Examples: reset cookie consents after introducing the `analytics` preference; delete historical admin UI rows from `analytics_request` — see [../04-features/analytics/usage-analytics.md](../04-features/analytics/usage-analytics.md). |

### DataFixtures (dev/test only)

| Command | Purpose |
|---|---|
| `app:dev:reset-operational-data` | Delete everything that blocks a catalog restore: allocations, MCI cases, imports and rejects, closures, projections, KPIs, reminder dispatches, access grants, hospital owners, hospital job runs and notifications, saved user views. Users and the reference catalog stay. One transaction, then materialized views are refreshed. Refuses outside `dev`/`test`/`demo`, while queues hold messages, or while a restore runs (shared lock). Without `--apply` it only lists the rows; with `--apply` it asks before deleting unless `--no-interaction`. See [ADR 020](../02-architecture/decisions/020-portable-reference-catalog.md). |
| `app:dev:generate-encoding-csv` | dev/test: generate CSV encoding test fixtures into `tests/Import/Fixtures/csv` (tracked, read by the encoding unit tests), or into `--output-dir`. Its test writes into a temporary directory and compares the bytes with the tracked files (#2014). |
| `app:fixtures:load [dev\|demo]` | dev/demo: replace the content of the database with the sample data. Runs the check of `app:database:confirm-reset`, creates the database if it is missing, runs the migrations, loads the fixture group `dev` and runs `app:fixtures:load-plugins`. Asks instead of using `--apply`; `--replace-data` replaces only the question. The argument stops the command when the application runs in another environment. See [fixtures.md](../03-development/fixtures.md#protection-of-existing-data). |
| `app:fixtures:load-plugins` | dev/test/demo: let the plugins add their sample data to the existing sample data, then rebuild the closure volume projection and refresh the materialized views. Deletes nothing and can run again. Leaves out hospitals with real imports in the period. See [fixtures.md](../03-development/fixtures.md#sample-data-of-plugins). |
| `app:generate:check-catalog` | dev/test, read-only: check that the installed reference catalog has every name and PZC code the generator writes. Lists per type what resolves, what is missing and what is ambiguous, with the fix; `--mapping=<file>` instead of `FIXTURES_CATALOG_MAPPING`, `--all` lists every resolved name. The fixtures and the other `app:generate:` commands run the same check first. See [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#generator-on-another-catalog). |
| `app:generate:dataset` | dev/test/demo: generate a shared period for `--hospital=<id>` (repeatable) or `--all-participating`, each hospital with its own profile, as a tracked generation run (projections in the worker). `--from`/`--to` as months `YYYY-MM`, both inclusive (default: `--months`, 12, up to the month before last; `--from` without `--to` runs up to the month before last), `--seed`, `--patterns`, `--existing=refuse\|fill\|replace` (default `refuse`; real imports are never touched), `--annual-volume`/`--closure-share`/`--configuration` for one hospital or `--profiles=<json>` (hospital ID → profile fields) for several; without `--apply` it only shows the plan; `--skip-blocked` leaves blocked hospitals out, `--notify`, `--retry=<run id> --apply` generates the hospitals of a run again that failed during generation. See [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#datasets-for-several-hospitals-and-months). |
| `app:generate:imports` | Add a synthetic allocation import and closure import for one month: `--hospital=<id>` (repeatable), `--month=YYYY-MM`, optional `--seed`; without `--apply` it only shows the planned counts. The table shows each hospital's profile: configuration, expected allocations per day before weekday and season, and share of closed department-hours (see [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#hospital-profiles)). Refuses a month after the last day (`FIXTURES_UNTIL` or yesterday) and a month that already has allocations, closures or a synthetic import for the hospital. Runs the new imports through the pipeline: allocation projection, closure analysis and closure volume projection of the hospitals, materialized views. `--async` tracks a generation run and leaves this to a Messenger worker, `--notify` (with `--async`) notifies the hospital owners when it is done. See [ADR 022](../02-architecture/decisions/022-synthetic-data-generation.md). |
| `app:generate:run:list` | dev/test/demo: recent generation runs with status, stage and hospital results. See [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#generation-runs). |
| `app:generate:run:show` | dev/test/demo: one generation run (newest without an argument): one block per hospital with counts, imports and failures (errors shortened to their first line; `-v` shows them in full and the run settings), stale runs, and the `job_run` rows of its background stages. |
| `app:generate:run:retry` | dev/test/demo: dispatch the background projections again for hospitals of a run that failed after generating data or were left open; writes no data. |
| `app:demo:hospital:create` | Demo (also dev and test): the presenter's wizard (#791). Asks for a new synthetic hospital (name, care tier, beds → size, dispatch area, location) or an existing hospital of the demo database (master data kept), then annual EMS allocations, period (6, 12 or 24 months up to the month before last) and the share of closed department-hours. Names environment and database and warns outside demo. Creates an active synthetic participant (`demo`, `demo2`, … with `<login>@demo.invalid` and the known demo password `Ivena!1234`), the hospital or what an existing one lacks (participation, owner or a full access grant), keeps existing geodata or applies a prepared location offline or fetches it online with an OpenRouteService key (missing geodata is only information), and generates the dataset as a generation run with live progress; the projections continue in the worker. Every answer also as option (`--name`, `--tier`, `--beds`, `--dispatch-area`, `--location-type`, `--hospital`, `--annual-volume`, `--months`, `--closure-share`, `--location`, `--latitude`/`--longitude`, `--existing=refuse\|replace`, `--watch`). Interactive, it asks before writing; with `--no-interaction` it only shows the summary unless `--apply` is given, and `--apply` also skips the question. `--hospital` and `--dispatch-area` take IDs. Afterwards it offers to follow the background stage in a self-updating overview with the step of each hospital and worker detection. See [demo-environment.md](../05-operations/demo-environment.md#create-the-presented-hospital). |
| `app:demo:csv` | Demo (also dev and test): write one synthetic month of a hospital as two IVENA CSV files, allocations and closures, for the normal upload: `--hospital=<id>`, optional `--month=YYYY-MM` (default: the month after the hospital's newest allocation or closure), `--seed`, `--output-dir` (default `var/demo/csv`). The rows are the ones `app:generate:imports` would write. Refuses a month that is not complete by the last day (`FIXTURES_UNTIL` or yesterday) or already has data for the hospital. Writes nothing into the database. See [demo-environment.md](../05-operations/demo-environment.md#upload-a-month-during-the-presentation). |
| `app:generate:scenario` | Lay a scenario over existing synthetic data: `mci`, `icy-road`, `flu-wave` or `heat`; without a name it lists them. `--dispatch-area=<id>` or `--hospital=<id>` (repeatable), `--at=YYYY-MM-DD`, optional `--seed`; without `--apply` it only shows the planned counts. Writes one import per hospital (and closures for the flu wave), refuses a second application for the same hospital and start day, then runs the processing pipeline. `--remove --at=YYYY-MM-DD` lists the imports of the scenario, `--remove --apply` deletes them. |
| `app:generate:patterns:write-defaults` | dev/test: write the code defaults of the allocation patterns as a pattern package (`--output`, default `var/patterns/defaults.json`; `--overwrite` replaces an existing file). See [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#pattern-packages). |
| `app:generate:patterns:validate <file>` | dev/test: check a pattern package (a path or a file name in `var/patterns/`) against the format and, unless `--no-catalog`, against the installed reference catalog and the catalog mapping. See [synthetic-data-generator.md](../03-development/synthetic-data-generator.md#pattern-packages). |

To load single fixture groups, use `doctrine:fixtures:load` — see [../03-development/fixtures.md](../03-development/fixtures.md).

---

## Scheduler equivalents

Some commands mirror scheduled Messenger jobs:

| Schedule | Message | CLI equivalent |
|---|---|---|
| Every 6 hours | `GenerateDailyKpisMessage` | `app:kpi:aggregate --days=2 --apply` (similar window) |
| Daily 08:00 Europe/Berlin | `SendMonthlySubmissionRemindersMessage` | `app:reminder:send --hospital=ID --apply` (per hospital) |
| Daily 02:15 Europe/Berlin | `AggregateDailyAnalyticsMessage` | `app:analytics:aggregate --apply` (yesterday + cleanup; the job also catches up older days) |
| First day of the month 01:10 Europe/Berlin | `RunCommandMessage` | `cache:pool:prune` |
| First day of the month 01:20 Europe/Berlin | `RefreshStatisticsCaches` | `app:statistics:warm-caches --apply` |
| Daily 03:30 Europe/Berlin | `MeasureStorageMessage` | `app:storage:analyze --apply` |
| Daily 05:10 Europe/Berlin | `CheckMediaIntegrityMessage` | `app:media:verify --apply` |
| Daily 05:40 Europe/Berlin | `CleanUpReactionsMessage` | none ([reactions](../04-features/content/reactions.md#cleanup)) |
| Daily 05:50 Europe/Berlin | `DeleteUnusedReferringTermsMessage` | none ([free-text extraction](../04-features/allocation/free-text-extraction.md#cleanup-of-referring-terms)) |
| Saturdays 05:15 Europe/Berlin | `RefreshPageStatisticsMessage` | none ([statistics on pages](../04-features/content/page-translations.md#statistics-on-pages)) |
| Hourly at minute 17 | `ReconcileNotificationsMessage` | `app:notification:reconcile --apply` (last 24 hours) |
