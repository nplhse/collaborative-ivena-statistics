# Upgrading an existing installation

Steps for moving a running production installation to a new release. A new server follows [deployment.md](deployment.md#bootstrap-order-on-a-new-server) instead.

Deployer runs the database migrations and restarts the worker on every deploy ([deployment.md](deployment.md#what-happens-on-deploy)). This page lists what a deploy does **not** do: configuration changes, preconditions and one-time commands. Run the commands from the current release:

```bash
cd <deploy_path>/current
```

`<deploy_path>` is the `deploy_path` of the host in your `hosts.yaml`, on Uberspace u8 usually `~/www` ([paths on the server](deployment.md#paths-on-the-server)).

Commands that write data preview by default. Run them without `--apply` first, read the output, then apply. A command that finds nothing to do can be skipped.

## v0.5.x-beta → v0.6-beta

### The application contains no plugin any more (#2758)

The ED visit plugin has its own repository, [cois-ed-visit](https://github.com/nplhse/cois-ed-visit). An instance that
uses ED visits must not be deployed from the repository of the application alone: the ED pages, imports and matching
would be missing. The ED data would stay in the database. Such an instance becomes an installation of its own that requires
the application and the plugin ([ADR 061](../02-architecture/decisions/061-application-installations-and-plugins.md)).

An instance without ED data needs no step.

### Commands that delete data (#2757)

No step for a running installation. Replace these commands in your own scripts:

| Removed | Use instead |
|---|---|
| `composer setup-database` | `make purge` |
| `app:install:confirm-sample-data` | `app:database:confirm-reset` |

`composer load-fixtures`, `make fixtures`, `make purge` and `make reset` now ask first and refuse a database with real
imports ([protection](../03-development/fixtures.md#protection-of-existing-data)).

## v0.5.1-beta → v0.5.2-beta

Hotfix for the review tools (#3518, #3519, #3524) and the first visit of the closure overview (#3517). No migration, no configuration changes and no one-time commands.

After the deploy, open **Tools → Vehicle review**. It ended with a timeout before. The filter "Vehicle type" of the
allocation list finds only confirmed vehicles, so it stays empty until spellings are confirmed there.

Check indications that were matched by picking a suggestion since v0.4.5-beta: if another target was already proposed, the
picked suggestion could be ignored and the proposed target was saved.

## v0.5.0-beta → v0.5.1-beta

Storage hotfix (#3507): the closure volume projection was the largest table (2.9 GB of 7 GB on the production
instance). It moves into two compact tables, `closure_volume_population` and `closure_volume_population_hour`, and needs
about a fifth of the space before. The view `closure_volume_hour` keeps its columns, and the closure analytics show the
same figures with one exception: the total volume of closure profiles and its deviation from the reference.

- When several events start together, the total is now always calculated from the same event (#3512). It could change
  slightly between two calls before.
- Profiles over several hospitals now add up the hours of all hospitals (#3515). Before, the same hour of several hospitals
  counted only once, so the total was too low. Expect clearly higher totals there. Profiles of one hospital do not change
  because of this.

One migration, no configuration changes and no one-time commands.

### Before the deploy

1. **Back up** the database and files ([backup-restore.md](backup-restore.md)).
2. **Free space:** while the migration runs, the old table and the new ones exist side by side, and PostgreSQL sorts on
   disk. On a copy of the production data the new tables took 0.45 GB, and the migration wrote 1.8 GB of temporary files
   (not all at the same time) and 0.5 GB of transaction log. Check that about 2.5 GB are free.
3. Do not start a full rebuild of the closure volume before the deploy: it needs several GB more.

### Deploy

```bash
vendor/bin/dep deploy -o keep_maintenance=true
```

The migration converts the rows inside PostgreSQL and drops the old table. It took 30 to 41 s on that copy (3.3 million
rows) and 28 MB of PHP memory. It first checks that the new tables can store every row unchanged.

If it stops with "closure_volume_population_hour contradicts itself", nothing was changed: the message lists the hospitals.
Rebuild them with the former release, which is still in `<deploy_path>/current`, then deploy again:

```bash
php bin/console app:statistics:rebuild-closure-volume-projection --apply --hospital=<id>
```

After the deploy, switch the maintenance mode off:

```bash
vendor/bin/dep maintenance:off      # or on the server: php bin/console app:maintenance off
```

Going back: `php bin/console doctrine:migrations:migrate prev` restores the former table with every row the pages read
(about 1 minute; it needs the space of the old table again). The rows of the scope `hospital` and of metrics an event did
not close only come back with a rebuild; v0.5.0-beta shows them only in the reference quality of
`app:check:closure-volume`.

### Check

- `GET /health` reports `healthy` and the footer shows `v0.5.1-beta`.
- `php bin/console dbal:run-sql "SELECT pg_size_pretty(pg_total_relation_size('closure_volume_population_hour') + pg_total_relation_size('closure_volume_population'))"`
  shows the new size, and *Closure analytics* shows the same events and figures as before.
- `php bin/console app:check:closure-volume` no longer lists the scope `hospital`.

### Later: full rebuilds

A full rebuild (`app:statistics:rebuild-closure-volume-projection --apply`) still needs several times the size of the
projection as temporary space: 3.8 GB on that copy (3.0 GB tables, 0.8 GB temporary files), plus the transaction log.
Before v0.7-beta, start one only with at least 5 GB free. Rebuild single hospitals with `--hospital=<id>` when the storage
is short. Imports rebuild single hospitals only.

## v0.4.x-beta → v0.5-beta

This release needs PHP 8.5. It contains database migrations (two of them from the plugin `ed-visit`), a renamed
environment variable, and one-time commands after the deploy. Two migrations cannot be reverted: they remove the
infection "I-" ([#3413](#infection-i--3413)) and old storage notifications
([#2742](#storage-notifications-in-the-readers-language-2742)), so take the backup before the deploy.

Deploy with the [maintenance mode](deployment.md#maintenance-mode) kept on until the short names are assigned. Imports skip
rows with an unknown short name, so no hospital should import before that:

```bash
vendor/bin/dep deploy -o keep_maintenance=true
```

Run the deploy from an up-to-date checkout of `main`: Deployer uses the `deploy.php` of the local checkout.

In this order:

1. **Before the deploy**
   - Switch the account to PHP 8.5.14 or newer ([#1744](#before-the-deploy-php-85-1744)) and check the extensions ([#2633](#before-the-deploy-php-extensions-2633)).
   - Rename `APP_URL` to `DEFAULT_URI` in `shared/.env.local` ([#2685](#before-the-deploy-rename-app_url-to-default_uri-2685)).
   - Check that the queues hold no old messages ([#2837](#before-the-deploy-empty-queues-2837)).
   - **Back up** the database and files ([backup-restore.md](backup-restore.md)).
2. **Deploy** `main` with `-o keep_maintenance=true`. The migrations need no input. The deploy stops if a plugin has a problem ([#3107](#deploy-check-of-the-plugins-3107)). The What's new card for v0.5 starts with the migration ([card](#deploy-whats-new-card-for-v05)).
3. **After the deploy, during the maintenance**
   - Fill and assign the short names ([#2646](#after-the-deploy-ivena-short-names-2646)). This is required.
   - Process imports with rows of other hospitals again ([#2647](#after-the-deploy-rows-of-other-hospitals-in-allocation-files-2647)).
   - Update the system views of the Analysis Explorer ([#2997](#after-the-deploy-system-views-of-the-analysis-explorer-2997)).
   - Read the facts from the stored free texts ([#2557](#after-the-deploy-facts-from-the-free-text-2557)).
   - Check the content icons ([#2569](#after-the-deploy-content-icons-from-a-list-2569)).
   - Publish a homepage if guests should see one ([#433](#after-the-deploy-the-homepage-is-a-page-of-the-editor-433)).
4. **Check** the installation ([check](#after-the-deploy-check)) and switch the maintenance mode off with `vendor/bin/dep maintenance:off`.

The sections below describe each step. The sections after the check describe changed behaviour that needs no step.

### Before the deploy: PHP 8.5 (#1744)

v0.5-beta requires PHP 8.5 ([ADR 053](../02-architecture/decisions/053-platform-support-policy.md)). Switch the PHP
version of the account to 8.5 with the Uberspace tools before the deploy and check it with `php -v` in a new shell.
The web server, the worker and cron jobs must use 8.5 as well. A deploy on PHP 8.4 stops at `composer install`,
because the lock file requires 8.5.

The minimum is PHP 8.5.14: older 8.5 releases have known security issues, and `roave/security-advisories` refuses
to install on them.

### Before the deploy: PHP extensions (#2633)

`composer.json` now lists the PHP extensions the application needs: `ctype`, `dom`, `filter`, `iconv`, `intl`,
`libxml`, `mbstring` and `pdo_pgsql`. A deploy on a PHP without one of them stops at `composer install`. Check the
server before the deploy, with the PHP version the deploy uses:

```bash
composer check-platform-reqs --no-dev
```

`sodium` (two-factor authentication), `zlib` (verifying and restoring backups, compressed data extract packages) and
`phar` are only suggested; check `sodium` and `zlib` as well if these features are in use. Without `sodium`, accounts
that already use two-factor authentication can sign in only with a backup code
([local setup](../01-getting-started/local-setup.md), #2652).

### Before the deploy: rename APP_URL to DEFAULT_URI (#2685)

The base URL for links built without a request is now read from `DEFAULT_URI`, the name the Symfony routing recipe
uses. `APP_URL` is no longer read. Rename the variable in `shared/.env.local` before the deploy, and in
`shared/.env.demo.local` on a demo server; keep the value:

```bash
sed -i 's/^APP_URL=/DEFAULT_URI=/' shared/.env.local
```

Without the rename, password reset and notification mail from the worker and absolute URLs from console commands
point to `http://localhost`. `bin/console app:check:environment` names a leftover `APP_URL`.

`DEFAULT_URI` now applies in every environment, not only in production. In development and on the demo server, mail
from the worker and console commands also build their links from it (`.env`: `http://127.0.0.1:8000`, `.env.demo`:
`http://127.0.0.1:8001`).

### Before the deploy: empty queues (#2837)

Import messages without a run id, queued before import runs existed, are no longer processed. Check that the import
queue holds none: `php bin/console messenger:stats` shows no pending `async_priority_high` messages, and
`php bin/console messenger:failed:show` lists no `ImportAllocationsMessage` or `ImportClosuresMessage`. Drain the queue
as usual before the deploy ([import-runs.md](../04-features/import/import-runs.md#deployment)).

`messenger:failed:show` must not list `App\Encounter\Application\Message\MatchEncountersMessage` either. This is the old
name of a message of the ED visit plugin, and v0.5-beta no longer knows it. Remove such an entry with
`php bin/console messenger:failed:remove <id>`.

### Deploy: check of the plugins (#3107)

The deploy now runs `app:plugin:status --strict` after the migrations. When it finds a problem, the deploy stops before
the switch to the new release. The migrations have already run then, and the maintenance mode stays on. Read the
output, correct the problem and deploy again ([plugins.md](plugins.md#apppluginstatus)). The plugin `ed-visit` of this
repository needs no preparation. A plugin of your own must declare the plugin API range it supports (#3278).

### Deploy: What's new card for v0.5

A migration installs the card for v0.5 on the dashboard. It replaces the card for v0.4 for every account that exists at this
time. No step is needed. Items and audience: [whats-new.md](../04-features/onboarding/whats-new.md#items-of-v05).

### After the deploy: IVENA short names (#2646)

The migration creates the empty tables `hospital_short_name` and `hospital_short_name_sighting`. Fill them from the
stored import files, first as a dry run, then for real:

```bash
php bin/console app:import:backfill-short-names
php bin/console app:import:backfill-short-names --apply
```

**Do this before the next import.** Imports skip rows whose short name belongs to no hospital (#3404), so a hospital
with unassigned names loses these rows in new and reprocessed imports:

1. Keep the maintenance mode on, so that no hospital uploads or reprocesses a file. As an administrator, do not start an
   import either.
2. Run the command as above.
3. Read the section "Unassigned names per hospital" of the report. It lists each hospital with its open names and the
   rows that imports would skip.
4. Assign the names that belong to the hospital, and leave names of hospitals that do not take part unassigned.
5. Run the command again without `--apply` until only names remain that are left out on purpose. Imports can run again
   from then on.

The report covers only hospitals with stored files. For another hospital, the next import assigns the name if it is the
only one in the file and does not clearly belong to another hospital; otherwise the import page lists the open names.

Check the report: names it leaves unassigned are assigned in the admin area (Data › IVENA aliases; the interface
calls the short names aliases) or by users with the import permission in the hospital settings; warnings name catalog
entries that carry another hospital's IVENA short name. The command reads every stored file once and changes no
import. The hospital data removal now also deletes the short name counts of the hospital (routine version 2). See
[hospital-short-names.md](../04-features/allocation/hospital-short-names.md).

### After the deploy: rows of other hospitals in allocation files (#2647)

The migration adds the column `import.short_name_report`. Run the backfill above **before** allocation imports run
again: from now on every allocation run skips rows whose IVENA short name belongs to another hospital or to no hospital
(#3404), so names left unassigned and wrongly assigned names drop correct rows.

- Reprocessing an existing import (also bulk reprocess and `app:import:start`) applies the check, so its row count
  and the statistics of the hospital can go down. Nothing is requeued automatically; correcting imports stored for
  the wrong hospital stays a separate data correction.
- Imports from before this version can still hold rows of other hospitals. After step 5 of the backfill, its report lists
  them under "Imports with rows of other hospitals" (#3448). Process them again so that the rows no longer count for the
  wrong hospital: allocation imports with the printed `app:import:requeue-all --import=<ids>` (preview first, then
  `--apply`), closure imports one by one with `app:import:start <id>`. Afterwards the import page says whether the other
  hospital already has these allocations. Imports without a stored file are not listed.
- The import page names the other hospitals and offers **Create import** to administrators and to the user
  who uploaded the file, if they have the import permission for them (#3403).
- After a run with unknown names the worker on `async_priority_low` stores them unassigned
  (`StoreUnknownShortNamesMessage`).
- Sentry gets the warning log `import.other_hospital_rows` and the `import.rows` results
  `other_hospital` and `unknown_short_name`; add an alert on them if wanted.

### After the deploy: system views of the Analysis Explorer (#2997)

Two system views, "Allocations over time" and "Allocations by gender over time", use the new chronological month. Update
them, first as a preview:

```bash
php bin/console app:statistics:explorer-views:sync
php bin/console app:statistics:explorer-views:sync --apply
```

The command can report more than two updated views (44 in the upgrade test), because it compares the whole stored
configuration of every system view. Views saved by users are not changed
([behaviour change](#time-units-in-the-analysis-explorer-2997)).

### After the deploy: facts from the free text (#2557)

The migrations add empty tables and columns for vehicles, pathogens and referring hospitals that are named in the IVENA
free text. New imports fill them. Fill them once for the stored allocations, first as a dry run:

```bash
php bin/console app:allocation:extract-free-text
php bin/console app:allocation:extract-free-text --apply
```

The commands print counts only, never text. On a copy of the mirror with 654,000 filled free texts the dry run took about
20 seconds and the run with `--apply` 2.5 minutes. It can be stopped and repeated. No existing number in the statistics
changes.

Tell the hospital owners about the two new review tools for vehicles and referring terms. The filter by vehicle type
finds nothing until vehicle spellings are confirmed there. See
[free-text-extraction.md](../04-features/allocation/free-text-extraction.md).

### After the deploy: content icons from a list (#2569)

Editors now choose the icons of pages, help articles, highlight blocks and cards from a list instead of typing the
name. No migration. Stored icons outside the list stay as they are. After the deploy, run:

```bash
bin/console app:content:check-icons
```

It lists stored icons that are not in the list (they stay valid) and icons that are not installed (exit code 1). An
icon that is not installed cannot be saved again; choose another icon for that page in the admin area.

### After the deploy: the homepage is a page of the editor (#433)

The built-in public start page is gone. Until a homepage is published, guests who open `/` are redirected to the sign-in
page. Signed-in users see the dashboard as before.

To have a public start page, create it after the deploy:

1. Deploy with `-o keep_maintenance=true`, so guests do not see the sign-in page in the meantime. Administrators can work during
   the maintenance mode.
2. Upload the images to the media library with the visibility "public".
3. Create a page with the page key "Homepage" and the visibility "public", fill in and publish its translations
   ([homepage.md](../04-features/content/homepage.md)). The blocks "Hero", "Key figures" and "Features" are made for it.
4. Check it as an administrator at its own path, then switch the maintenance mode off with `vendor/bin/dep maintenance:off`.

The texts of the old start page are in `translations/content+intl-icu.*.xlf` of v0.4 under `public.home`, its images in
`assets/images/home/`.

### After the deploy: check

- `GET /health` reports `healthy` and the footer shows `v0.5.0-beta`.
- **Admin → System → Plugins** shows no problem.
- The dashboard, a statistics page and the Analysis Explorer open without an error. The first call of a statistics page can
  be slow until the worker has filled the cache. The deploy queues this work (#3205).
- An import with a known short name runs to the end.

### Infection "I-" (#3413)

`I-` means "not infectious", but it was stored like an infection. The migration removes it from allocations, MCI cases and
the statistics projection. No rebuild and no command is needed. The infection rate and the filter "infectious" show fewer
cases afterwards, also for past periods. The migration cannot be undone, so make the usual backup first. The entry `I-`
stays in the catalog of infections; an administrator can delete it.

### Time units in the Analysis Explorer (#2997)

- **Month, week and quarter with their year** are new and the default for new analyses.
- **The former units are called "seasonal".** They add up the same month, week or quarter of all years, as before. Saved
  views keep this unit and their numbers. Their titles are not rewritten, so a seasonal view can still be called "over
  time".
- **A period without data** is a gap in the chart and "–" in the table, no longer 0.

### More values are hidden in the statistics (#2869, #3292)

Means, medians and percentiles are now judged by the number of their valid values, and more lists and charts follow the
rule for small groups. Some figures that were shown before are hidden, and charts mark them as hidden. The rules are in
[statistics-filter-and-scope.md](../04-features/statistics/statistics-filter-and-scope.md#small-cells-1858).

### Benchmarking needs the benchmarking permission (#3029)

On the benchmarking page a hospital counts only for users who have the benchmarking permission for it. Before, the statistics
permission was enough. For users with the statistics permission only, "My hospitals" has fewer cases there or is not
offered. Grant the benchmarking permission in the access settings of the hospital if they need it. Owners and
administrators see the same figures as before.

### Rows of other hospitals in closure files (#2669)

No migration and no command. Closure imports now check rows against the IVENA short names like allocation imports
(run the backfill above first): rows of another hospital are skipped and reported on the import page, with **Create
import** for a closure import of the same file. The former closure rejects `HOSPITAL_CONFLICT` and
`HOSPITAL_MISMATCH` are no longer written. Reprocessing an existing closure import applies the check, so its rows and the closure
statistics of the hospital can go down or, for formerly rejected rows, up. Nothing is requeued automatically.

### Shared source files (#2648)

No migration and no command. From now on an allocation or closure upload with the same content as a stored file of
the same type refers to that file instead of storing it again, and **Create import** uses the source import's
file. Deleting an import, removing a hospital's data and the raw data retention keep a file as long as another import
with raw data uses it. Files stored twice before stay as they are.

### Aliases of catalog entries

Aliases of departments and specialities can be edited in the admin area, and assignments, occasions and infections can
have aliases now. The migrations add the empty tables `assignment_alias`, `occasion_alias` and `infection_alias`;
nothing has to be configured. Aliases apply to new and reprocessed imports.

Reference packages are exported in format version 3. Packages in version 1 and 2 can still be imported. An older
release cannot read a version 3 package.

### Account status is checked on every request (#3289)

A disabled account, or an account whose email address is not verified, is signed out on its next request.

### Sign-out only by POST (#2461)

- **`/logout` no longer signs out on GET.** The user menu, the two-factor code form and the terms page send a POST with
  a CSRF token. Bookmarks or scripts that open `/logout` get a 404 and stay signed in.
- **The admin area has no logout entry any more.** Sign out from the user menu of the application.

### Impersonation only by POST (#2572)

- **Links with `?_switch_user=` no longer switch the user.** Impersonation starts with the button on the user's detail
  page in the admin area and ends with the button in the user menu; both send a POST to `/impersonate` with a CSRF
  token. Old links or bookmarks do nothing, and the user list no longer offers the action.
- **Administrators without two-factor authentication** who must set it up and impersonate someone now see a page with
  the button that ends the impersonation, instead of being signed out of the impersonation by a redirect.

### Re-authentication through the login page (#2455)

No action needed. Sensitive actions (two-factor and sign-in settings, deleting the own account, the personal data
downloads, access grants, hospital data removal, deleting imports, account removal and two-factor reset in the admin
area, comment redactions) now need a sign-in within the last two hours. Open sessions that signed in earlier, and
sessions restored from the remember-me cookie, are asked for the password on the login page before such an action,
and for the code of the second factor when it is on. The page `/login/confirm` is gone. Reprocessing imports and
granting the participant role no longer ask for the password. See
[authentication.md](../04-features/user/authentication.md#re-authentication).

### Email change waits for the confirmation (#2712)

The migration adds the empty column `user.pending_email`; no command. A new address entered in the settings is now
kept as pending until the link sent to it is opened, and the current address gets a notice. Accounts that changed
their address before the deploy keep the old behaviour: they stay unverified until the link from that time is opened,
or an administrator marks them as verified. See [authentication.md](../04-features/user/authentication.md#email-change).

### ED visit files: `gender` instead of `sex` (#2934)

The column `sex` of the exchange format is called `gender`. Files with the old column name are still accepted. The
migrations rename the stored column; no command is needed.

### Symfony 8.2 (#654)

- **4xx errors are logged as `warning`**, no longer as `error`. In production they no longer trigger the
  `fingers_crossed` handler, so a 404, for example, no longer writes the buffered log of the request. Server errors (5xx)
  are logged as before.
- **"Make participant" links from older registration mails stop working.** The signed link in the admin mail about a
  new registration now carries Symfony's own expiry (`_expiration`) instead of our `expires` parameter. Links sent
  before the deploy are rejected; grant the role in the admin area instead.

### Health status in Sentry (#2588)

No migration and no command.

- **`/health` answers 503 during a maintenance**, with `"status": "maintenance"` and `Retry-After: 300`, no longer
  200 `degraded`. The uptime monitor opens an issue when a maintenance lasts longer than its failure tolerance; keep
  the default of 3 failed checks in a row, and resolve the issue after the work. The maintenance of this deploy may
  already open one if it lasts longer than 3 minutes.
- **`app:maintenance on` and `off` log** `maintenance.enabled` and `maintenance.disabled` to Sentry Logs.
- **Failing internal checks open Sentry issues.** Every 15 minutes the worker on `scheduler_default` reports checks
  that got `degraded` or `unhealthy` as a warning event, one issue per check (`Health check <check> is <status>`).
  Add an issue alert for them if wanted. See
  [observability-sentry.md](observability-sentry.md#health-watch).

### Peak memory per message type (#2702)

A migration adds `messenger_metric.memory_peak_bytes_max`; no command. Existing rows start at 0, and **Admin → System
→ Monitoring → Messenger** shows "–" for them. The worker records the peak of each handling attempt from the deploy
on, so the value fills in for the new hours only.

### Correlation id for background runs (#2701)

A migration adds the column `job_run.correlation_id` with an index; no command. Existing job runs keep `null`. From
the deploy on, Messenger messages carry a correlation id, and the worker writes it to its logs
(`extra.correlation_id`), as the Sentry tag `messenger.correlation_id` and into the job runs it records. Messages still
queued during the deploy get a new id when the worker receives them. See
[messenger-monitoring.md](messenger-monitoring.md#following-one-run-by-its-correlation-id).

### Storage notifications in the reader's language (#2742)

A migration deletes all existing storage notifications (`storage.capacity_alert`, `storage.daily_report`) with their
email deliveries and lowers the unread counters of their recipients; no command. These entries stored sizes as
English text ("256.0 MB"). Administrators lose the older storage alerts and daily reports in their inbox. The next
daily report and the next alert arrive as usual and show sizes in the reader's language ("256,0 MB" in German). The
migration cannot be reverted.

### Plugin data tables (#2888)

The migration renames the table `plugin_key` to `plugin` and adds the column `data_tables`. `app:plugin:status`, which
the deploy runs after the migrations, stores the data tables of every installed plugin there. From then on, the
removal of a hospital's data and *Settings → Privacy* also cover a plugin that is removed with its data kept, and the
removal no longer refuses to start while such a plugin exists. Remove a plugin only after this deploy, so that its list
is stored. The hospital data removal has a new first step for these tables (routine version 3).

### Installation commands (#3225)

No step for a running installation. Replace these commands in your own scripts:

| Removed | Use instead |
|---|---|
| `make install` | `composer setup-instance` (keeps an existing database) |
| `make install-dev`, `composer setup-env` | `composer setup-dev` |
| `make demo-install` | `APP_ENV=demo composer setup-demo` |
| `composer upgrade-test-env` | `composer setup-test-env` |
| `make vendor` | `composer install --no-dev` |
| `make compile`, `make asset` | `make warmup` |
| `bin/ops/demo-reset.sh` | none; a permanent demo installation is no longer supported |

## v0.4.5-beta → v0.4.6-beta

Security hotfix: `twig/twig` (templates) is updated to a release without the four security advisories published on
21 December 2026 (#2951). No migrations, no configuration changes and no one-time commands.

### Before the deploy

- **Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.6-beta`.
- The start page, a statistics page and the admin dashboard open without an error.

## v0.4.4-beta → v0.4.5-beta

Patch release: the content security policy is enforced. No migrations, no configuration changes and no one-time
commands.

The compare mode of the Analysis Explorer's hospitals data source shows corrected figures per participation group
(#2820): totals, averages, minimum and maximum change, the hospital counts stay the same. Explorer results are not
cached, so the corrected figures appear right after the deploy.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### After the deploy: the content security policy is enforced (#580)

Production now sends `Content-Security-Policy` instead of `Content-Security-Policy-Report-Only`, with the same
directives plus `frame-ancestors 'none'`. Browsers block what the policy does not allow; reports still reach Sentry
through `/monitoring/csp-report` while `SENTRY_DSN` is set. No configuration changes.

Check after the deploy:

```bash
curl -sI https://<APP_URL>/login | grep -i content-security-policy
```

The output shows `content-security-policy:` with `frame-ancestors 'none'` and no `content-security-policy-report-only:`.
Then open a statistics page with a map, the admin dashboard and an admin edit form with the browser console open: no
`Refused to …` message should appear. Watch the CSP issues in Sentry (`event.type:csp`) for the next days
([triage](content-security-policy.md#triage-checklist-beta)).

If a page breaks because of the policy, switch back to report-only until it is fixed: in
`config/packages/nelmio_security.yaml` rename `enforce:` under `when@prod` → `csp` to `report:`, deploy, and record the
blocked source in an issue.

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.5-beta`.

## v0.4.3-beta → v0.4.4-beta

Security hotfix: `scheb/2fa-bundle` (two-factor authentication) is updated to 8.10.0, which fixes the published
security advisories. No migrations, no configuration changes and no one-time commands. Users with two-factor
authentication sign in as before, and sessions stay valid.

### Before the deploy

- **Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.4-beta`.
- An account with two-factor authentication signs in with password and code.

## v0.4.2-beta → v0.4.3-beta

Security hotfix: Symfony and Symfony UX are updated to patch releases that fix the published security advisories. No
migrations, no configuration changes and no one-time commands.

Symfony now binds remember-me cookies and login links to their purpose. After the deploy, existing remember-me
cookies and login links that were sent but not used yet are no longer valid: users without an active session sign in
again, and a login link has to be requested again.

### Before the deploy

- **Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.3-beta`.

## v0.4.1-beta → v0.4.2-beta

Patch release with security and bug fixes. No migrations, no configuration changes. One optional one-time command
reprocesses imports that failed because their uploader had lost the import permission.

### Before the deploy

- **Back up** the database and files ([backup-restore.md](backup-restore.md)).
- Check that `APP_HASH_KEY` is set: `php bin/console app:check:environment --check-profile=prod`. If it is missing,
  set it to the current value of `APP_SECRET` first ([key of the stored hashes](#before-the-deploy-key-of-the-stored-hashes-1706)).

### Deploy

Deploy as usual.

### After the deploy: reprocess imports in the DOS code page CP850 (#2653)

Some IVENA exports are encoded in CP850. Before v0.5-beta they were read as ISO-8859-1: every umlaut was lost, the
columns `Sekundäranlass` and `Ansteckungsfähig` were not read, and values with umlauts did not match the catalog: an
occasion stayed empty, a department or speciality rejected the row. New uploads are read correctly; stored imports change only when they are
processed again. List the allocation imports whose format profile shows the lost umlauts:

```bash
php bin/console dbal:run-sql "SELECT i.id, i.name FROM import i WHERE i.format_profile::jsonb->>'encoding' = 'ISO-8859-1' AND (jsonb_exists(i.format_profile::jsonb->'unknown_columns', 'sekund_ranlass') OR jsonb_exists(i.format_profile::jsonb->'unknown_columns', 'ansteckungsf_hig')) ORDER BY i.id"
```

Reprocess them with the commands of the next section (`app:import:requeue-all --import=<id>,<id>`, preview first).
Imports without a format profile are not found by this query. After the reprocess the secondary indication, the
infection flag and fields with umlauts are filled, and rows rejected only for a lost umlaut are imported, so case
numbers and the statistics on these fields can change for the affected hospitals and months.

### After the deploy: reprocess imports of a former uploader (#2545)

A reprocess now needs the import permission of the user who starts it, and a console run needs none
([import-runs.md](../04-features/import/import-runs.md#who-may-process-a-run)). Imports whose last run failed with
`missing_import_permission` can be processed again. List them:

```bash
php bin/console dbal:run-sql "SELECT i.id, i.name FROM import i JOIN import_run r ON r.id = i.current_run_id WHERE r.reason_code = 'missing_import_permission' ORDER BY i.id"
```

Preview, then apply with the listed ids (allocation imports; closure imports one by one with `app:import:start <id>`):

```bash
php bin/console app:import:requeue-all --import=<id>,<id>
php bin/console app:import:requeue-all --import=<id>,<id> --apply
```

The preview marks imports that would still fail before reading a row (`would_skip: file_not_found`, …); `--apply`
skips them. Rows of these imports return to the statistics, so case numbers of the affected hospitals can rise in the
months of these imports.

The v0.4-beta upgrade also left out the imports with rows of Kreis Offenbach whose uploader had lost the import
permission ([#2109](#before-the-deploy-dispatch-area-kreis-offenbach-2109)). They can be reprocessed now; this lists
those with a source file, as a comma-separated list for the commands above:

```bash
php bin/console dbal:run-sql "SELECT i.id, i.file_path FROM import i JOIN hospital h ON h.id = i.hospital_id JOIN \"user\" u ON u.id = i.created_by_id WHERE (EXISTS (SELECT 1 FROM allocation a JOIN dispatch_area d ON d.id = a.dispatch_area_id WHERE a.import_id = i.id AND d.name = 'Offenbach') OR EXISTS (SELECT 1 FROM mci_case m JOIN dispatch_area d ON d.id = m.dispatch_area_id WHERE m.import_id = i.id AND d.name = 'Offenbach')) AND NOT (u.roles::text LIKE '%ROLE_ADMIN%' OR h.owner_id = u.id OR EXISTS (SELECT 1 FROM hospital_access_grant g WHERE g.user_id = u.id AND g.hospital_id = h.id AND (g.permissions & 4) = 4)) ORDER BY i.id" \
  | awk '$2 ~ /^var\// {print $1, $2}' | while read -r id path; do [ -f "$path" ] && echo "$id"; done | paste -sd, -
```

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.2-beta`.
- The import list shows no import whose last run failed with `missing_import_permission`, except those skipped above.

## v0.4-beta → v0.4.1-beta

Bug fix hotfix: two icons used by stored page content are shipped, so `/publications` renders again. No
configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.4.1-beta`.
- `/publications` and `/veroeffentlichungen` load and show the icons of their highlight blocks.

## v0.3.5-beta → v0.4-beta

This release contains 33 database migrations (three of them from the plugin `ed-visit`), steps before the deploy,
one-time commands afterwards and changed console commands. Two migrations replace stored copies of usernames and e-mail addresses by account references
([#553](#deploy-notifications-and-reminders-reference-accounts-553)). The first run of the new daily
job `audit_connection_data_retention` removes IP addresses and user agents from audit entries older than 90 days for
good ([#1573](#after-the-deploy-ip-addresses-and-user-agents-leave-old-audit-entries-1573)), so take the regular backup
before the deploy. Use the [maintenance mode](deployment.md#maintenance-mode) for the deploy and the commands after it:
one migration rewrites 14 tables ([#1398](#deploy-public-ids-are-stored-as-uuid-1398)). On a copy of production (2.4
million allocations, local machine) the migrations took 24 seconds and the commands after the deploy about 65 minutes.

Check the free disk space first. On the copy of production the database grew by about 1 GB for good. The migration of
the public ids and the rebuild of the closure volume projection each need additional space while they run; plan 2 to 3
GB for it. The database stops when the disk or the quota is full.

Run the deploy from an up-to-date checkout of `main`: Deployer uses the `deploy.php` of the local checkout.

In this order:

1. **Before the deploy**
   - Set `APP_HASH_KEY` in `shared/.env.local` to the current value of `APP_SECRET` ([#1706](#before-the-deploy-key-of-the-stored-hashes-1706)).
   - Create the dispatch area **Kreis Offenbach** and assign district and hospitals ([#2109](#before-the-deploy-dispatch-area-kreis-offenbach-2109)).
   - Check that every allocation and MCI case has a public id ([#2354](#before-the-deploy-every-allocation-and-mci-case-has-a-public-id-2354)).
   - Count the users whose consent is asked again ([consent v3](#deploy-browser-error-and-performance-measurement-consent-v3-974), step 3).
   - Remove `SENTRY_CSP_REPORT_URI` from `shared/.env.local`, turn on *Prevent Storing of IP Addresses* in Sentry and set the Sentry variables on the deploying machine ([CSP reports](#deploy-csp-reports-and-browser-events-through-the-application-974), [Sentry releases](#deploy-scheduler-heartbeat-and-sentry-releases-974)).
   - Update the privacy policy in the CMS (browser measurement, opened items of the What's new card).
   - Update scripts and notes of your own that call changed console commands ([removed](#console-commands-removed-one-time-commands-953), [preview by default](#console-commands-preview-by-default-953), [renamed](#console-commands-renamed-commands-953)).
   - Take the regular backup.
2. **Deploy** `main`. The migrations need no input; check the index afterwards ([#1197](#deploy-index-on-allocationcreated_at-1197)). The What's new card for v0.4 starts with the migration ([#2477](#deploy-whats-new-card-for-v04-2477)).
3. **After the deploy**
   - Reprocess the imports with rows of Kreis Offenbach ([#2109](#before-the-deploy-dispatch-area-kreis-offenbach-2109)).
   - Start the closure imports again that lost every row to the hospital name check ([#2491](#after-the-deploy-run-closure-imports-again-that-lost-every-row-to-the-hospital-name-check-2491)) and those that lost line breaks ([#1987](#after-the-deploy-run-closure-imports-again-that-lost-line-breaks-1987)).
   - When the queues are empty: rebuild the closure volume projection once. This is required; one run covers [#1018 and #2325](#after-the-deploy-rebuild-the-closure-volume-projection-once-1018-2325) and [#2301](#after-the-deploy-rebuild-the-closure-volume-projection-if-it-failed-2301).
   - Re-aggregate the daily KPIs ([#1912](#after-the-deploy-re-aggregate-the-daily-kpis-1912)).
   - Check CSP reports, the browser measurement, the scheduler heartbeat and the Sentry release ([#974](#deploy-csp-reports-and-browser-events-through-the-application-974)).
   - Optional: check `work_mem` ([#1196](#optional-check-work_mem-1196)).

The sections below describe each step.

### Before the deploy: key of the stored hashes (#1706)

v0.4-beta keys the case-ID hashes of allocations and the analytics user keys with a dedicated secret, `APP_HASH_KEY`,
instead of `APP_SECRET` ([ADR 048](../02-architecture/decisions/048-dedicated-key-for-persistent-hashes.md)). It is
required in production ([configuration.md](../06-reference/configuration.md)). Set it in `shared/.env.local` to the
current value of `APP_SECRET`, so every stored hash keeps matching:

```dotenv
APP_HASH_KEY=<current value of APP_SECRET>
```

Keep the value with your backup of the configuration and never change it afterwards: a new value makes re-imports miss
earlier cases and breaks the series of the access statistics.

Without the variable the application falls back to `APP_SECRET`, so the upgrade itself works and the hashes still
match. But the configuration check fails, and a later rotation of `APP_SECRET` would change the hashes. Check after
setting it:

```bash
php bin/console app:check:environment --check-profile=prod
```

An installation that already runs v0.4-beta without `APP_HASH_KEY` sets it the same way now, as long as `APP_SECRET`
has not changed since the upgrade.

### Before the deploy: dispatch area Kreis Offenbach (#2109)

The import keeps the district of Offenbach as its own dispatch area **Kreis Offenbach**; rows of `Leitstelle Kreis
Offenbach` no longer fall into **Offenbach** (the city). Import resolves dispatch areas by name, so the area must exist
before the deploy, or new rows of that Leitstelle are rejected (`ReferenceNotFound` for `dispatchArea`). In the admin
under **Data**:

1. **Dispatch Areas:** create **Kreis Offenbach** in the state Hessen. Keep the name exactly; **Offenbach** keeps its
   name and stays the area of the city.
2. **Districts:** assign district `06438` (Offenbach, Landkreis) to **Kreis Offenbach**; `06413` (Offenbach am Main)
   stays with **Offenbach**. The boundary stays as it is, so the map shows both areas at once.
3. **Hospitals:** give hospitals in the district (not in the city of Offenbach am Main) the dispatch area **Kreis
   Offenbach**. Check the list with
   `php bin/console dbal:run-sql "SELECT h.id, h.name, h.address_city FROM hospital h JOIN dispatch_area d ON d.id = h.dispatch_area_id WHERE d.name = 'Offenbach' ORDER BY h.name"`.

Existing allocations and MCI cases keep the area **Offenbach** until their import is reprocessed: the raw
`Zuweisung durch` is not stored, so only a reprocess of the stored source file assigns them again. Two groups of imports
cannot be reprocessed; the run would only set them to *Failed*, so leave them out:

- **The source file is missing** in `var/imports`. If you have the file elsewhere, put it back to the path in
  `import.file_path` before the deploy. Otherwise the rows stay with **Offenbach**, and the time series of both areas
  has a break there.
- **The user who uploaded the file no longer has the import permission** for the hospital
  ([#2545](https://github.com/nplhse/collaborative-ivena-statistics/issues/2545)). The preview does not show this.

This lists the imports with rows in the area that can be reprocessed, as a comma-separated list. Run it in the
application directory:

```bash
php bin/console dbal:run-sql "SELECT i.id, i.file_path FROM import i JOIN hospital h ON h.id = i.hospital_id JOIN \"user\" u ON u.id = i.created_by_id WHERE (EXISTS (SELECT 1 FROM allocation a JOIN dispatch_area d ON d.id = a.dispatch_area_id WHERE a.import_id = i.id AND d.name = 'Offenbach') OR EXISTS (SELECT 1 FROM mci_case m JOIN dispatch_area d ON d.id = m.dispatch_area_id WHERE m.import_id = i.id AND d.name = 'Offenbach')) AND (u.roles::text LIKE '%ROLE_ADMIN%' OR h.owner_id = u.id OR EXISTS (SELECT 1 FROM hospital_access_grant g WHERE g.user_id = u.id AND g.hospital_id = h.id AND (g.permissions & 4) = 4)) ORDER BY i.id" \
  | awk '$2 ~ /^var\// {print $1, $2}' | while read -r id path; do [ -f "$path" ] && echo "$id"; done | paste -sd, -
```

Reprocess them after the deploy; the reprocess also refreshes the projection and views:

```bash
php bin/console app:import:requeue-all --import=<ids>          # preview
php bin/console app:import:requeue-all --import=<ids> --apply
```

On the copy of production, 218 imports (738,000 rows) took about 50 minutes including the follow-up jobs. The current
reader can store rows that an earlier run rejected or did not read, so totals of these imports can rise slightly.

### Before the deploy: every allocation and MCI case has a public id (#2354)

A migration makes `public_id` required on `allocation` and `mci_case`. It stops without changing anything if a row
has none; every row got one from the backfill of the v0.2-beta upgrade. Check beforehand that both counts are `0`:

```bash
php bin/console dbal:run-sql "SELECT 'allocation' AS table_name, COUNT(*) FROM allocation WHERE public_id IS NULL UNION ALL SELECT 'mci_case', COUNT(*) FROM mci_case WHERE public_id IS NULL"
```

If a count is not `0`, give those rows an id before the deploy (the backfill did the same):

```bash
php bin/console dbal:run-sql "UPDATE allocation SET public_id = gen_random_uuid() WHERE public_id IS NULL"
php bin/console dbal:run-sql "UPDATE mci_case SET public_id = gen_random_uuid() WHERE public_id IS NULL"
```

The migration reads both tables once under an exclusive lock and rewrites nothing; on `allocation` this takes
seconds.

### Deploy: public ids are stored as uuid (#1398)

The migration `Version20261127115529` changes `public_id` from text to `uuid` on 14 tables, `allocation` among them. It
rewrites these tables and rebuilds their indexes under an exclusive lock, and needs free disk space for a second copy
of the largest table while it runs. On 2.4 million allocations it took 21 seconds. It stops without changing anything
if a `public_id` is not a lowercase UUID.

### Deploy: index on `allocation.created_at` (#1197)

The migration `Version20261207222811` builds the index `idx_allocation_created_at` for the admin allocation list with
`CREATE INDEX CONCURRENTLY`: imports can keep writing while it is built, and it runs outside a transaction. On 2.1
million synthetic allocations it took about one second. If the migration is interrupted, PostgreSQL can leave an
invalid index behind, which `IF NOT EXISTS` then skips; check after the deploy:

```bash
php bin/console dbal:run-sql "SELECT indexrelid::regclass, indisvalid FROM pg_index WHERE indexrelid = 'idx_allocation_created_at'::regclass"
```

If `indisvalid` is false, drop it (`DROP INDEX CONCURRENTLY idx_allocation_created_at`) and run the migration again
(`php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20261207222811' --up`).

### Optional: check `work_mem` (#1196)

Some statistics aggregates sort more data than PostgreSQL's default `work_mem` of 4 MB holds and then sort on disk.
On synthetic data (211,000 projection rows), the summary of the indication detail page spilled 5.6 MB
(`Sort Method: external merge`) and took 245 ms. Since v0.4-beta these results are cached until the projection changes
([projection-and-materialized-views.md](../04-features/statistics/projection-and-materialized-views.md#result-cache-tied-to-the-projection)), so only the
first request after an import pays for it. Check the setting of the production database:

```bash
php bin/console dbal:run-sql "SHOW work_mem"
```

If it is still 4 MB and the server has memory to spare, 16 to 32 MB usually keeps these sorts in memory. `work_mem`
applies per sort and hash operation of every connection, so size it against `max_connections`. This is a database
setting, not part of the deploy; nothing in the application depends on it.

### Deploy: format profile of import files (#1993)

The migration `Version20261208163709` adds the nullable column `import.format_profile`; it changes no data. Every run
that reads a source file records its [format profile](../04-features/import/format-profile.md) from then on. Existing
imports show *Not recorded yet* on the admin import detail page and count as "without a format profile" in
`app:import:format-profiles` until they run again. Reprocessing them is optional and only needed to see the variants
of older files; a reprocess also re-imports the rows, so do it at a quiet time if at all.

### After the deploy: rebuild the closure volume projection if it failed (#2301)

Before v0.4-beta, `app:statistics:rebuild-closure-volume-projection` failed when a closure or one of its comparison
windows reached exactly 02:00 in the night the clocks go back (last Sunday of October), with
`could not create unique index "uniq_closure_volume_hour_build_grain"`. The rebuild is all or nothing, so
`closure_volume_hour` then kept its previous content, or stayed empty after a first build, and the volume burden cards
showed "unavailable". Failed scheduled rebuilds are parked after three attempts. Check after the deploy:

```bash
php bin/console app:statistics:closure-rebuild-requests
php bin/console dbal:run-sql "SELECT COUNT(*) FROM closure_volume_hour"
```

If a request is marked failed, the table is empty although closures were imported, or the last rebuild in the job log
failed with that error, rebuild once (it also returns the closure burden cache to the new data):

```bash
php bin/console app:statistics:rebuild-closure-volume-projection --apply
php bin/console app:statistics:closure-rebuild-requests --retry-failed --apply
```

A projection that was built without that error has no such hour and keeps the same numbers.

### After the deploy: rebuild the closure volume projection once (#1018, #2325)

Two changes alter the stored rows around closures:

- The context of a closure is also cut at the edges of the 1 and 3 hour windows (#1018), so that these windows count
  their allocations exactly. This can change the 1 and 3 hour windows of every closure that does not start or end on
  the full hour.
- The 6 hour context and the 1, 3 and 6 hour windows count elapsed hours (#2325). Before, those of closures within about
  6 hours of a daylight-saving switch could cover 7 hours (autumn) or 5 hours (spring).

Stored rows keep the old rules until the next rebuild. Imports only rebuild their own hospital, so without a full rebuild
hospitals calculated by old and new rules stand side by side. Rebuild once after the deploy, when the closure imports
below are done and the queues are empty (this also covers the step of #2301 above):

```bash
php bin/console app:statistics:rebuild-closure-volume-projection          # preview
php bin/console app:statistics:rebuild-closure-volume-projection --apply
```

On the copy of production (7,600 closure events) this took 9 minutes. `closure_volume_hour` grows, there by 11 to 15 %
per hospital.

### After the deploy: re-aggregate the daily KPIs (#1912)

Cancelled imports no longer count in the daily KPIs: neither as imports nor with their rows
([kpi-aggregation.md](../04-features/kpi/kpi-aggregation.md#admin-kpi-row)). Days aggregated before the deploy still
contain them, so the admin dashboard cards "Records imported" and "Rejection rate", the imports chart and the
rejection-rate delta in the monthly reminder and the monthly report compare old and new numbers until those days are
aggregated again. The scheduled job only re-aggregates yesterday and today. Re-aggregate every dashboard period
(30, 90 and 365 days):

```bash
php bin/console app:kpi:aggregate --days=365          # preview: shows the range of days
php bin/console app:kpi:aggregate --days=365 --apply
```

The command is idempotent per day, so it can be repeated. Older days are re-aggregated with
`--from=YYYY-MM-DD --to=YYYY-MM-DD --apply` if needed
([Manual command](../04-features/kpi/kpi-aggregation.md#manual-command)).

### Deploy: removed accounts (#553)

The migration adds `user.deleted_at`; no existing account is marked. Nothing to run. Administrators remove accounts
with *Remove account* on the user detail page; the removal cannot be undone
([account-removal.md](../04-features/user/account-removal.md)).

### Deploy: notifications and reminders reference accounts (#553)

The migration replaces copied usernames in stored notifications by the account id where it is known (registrations,
feedback, hospital assignment requests, ownership transfers) and `monthly_reminder_dispatch.recipient_email` by
`recipient_id`, matched by address. Reminder dispatches whose address matches no account (changed since, or the account
was deleted) keep no recipient. Nothing to run.

### Deploy: removing a hospital's data (#1539)

The migration adds `hospital.data_removal_requested_at` and `hospital.data_removed_at`; it changes no data. The
removal runs on `async_priority_low`, which the workers already consume. Nothing to run. Operators start it with
`app:hospital:remove-data` ([hospital-data-removal.md](hospital-data-removal.md)).

### Deploy: comment redaction (#553)

The migration adds the nullable column `redacted_at` to `post_comment` and `data_request_comment`; it changes no
data. Nothing to run. Administrators redact personal details from a comment on request
([account-removal.md](../04-features/user/account-removal.md#redacting-comments-on-request)).

### Deploy: onboarding overview and opened items of the What's new card (#2476)

The migration adds the table `user_whats_new_item_click`; it changes no data. From now on the buttons of the "What's
new for you" card record the first click per user, release and item. Nothing to run. The admin menu entry *Users →
Onboarding steps* is replaced by *Users → Onboarding*
([onboarding-overview.md](../04-features/onboarding/onboarding-overview.md)). The privacy policy in the CMS should
mention the new records (proposal in the pull request).

### Deploy: What's new card for v0.4 (#2477)

The migration inserts the row `v0.4` into `whats_new_release` with the time it runs. Accounts created before that see
the card "What's new for you" until they hide it (#2488: no time limit, and the v0.3 card is not shown again) with the items submission rhythm (owners whose hospital has no rhythm yet)
and personal data overview; accounts created later do not. Nothing to run. Deploy only once this release is meant to
reach the users, since the time of the migration starts the card ([whats-new.md](../04-features/onboarding/whats-new.md#items-of-v04)).

### After the deploy: run closure imports again that lost every row to the hospital name check (#2491)

Closure files with more than one spelling of the hospital's short name used to reject every row
(`HOSPITAL_MISMATCH`) when none of the spellings was the catalog name. They are stored now. Find the affected
failed closure imports on the import list (status *Failed*, type closures, reject reason `HOSPITAL_MISMATCH`) and
start each of them again; the source file must still be on disk:

```bash
php bin/console app:import:start <IMPORT_ID>
```

A successful run schedules the closure analysis of the hospital. Start these imports before the rebuild of the closure
volume projection.

### After the deploy: run closure imports again that lost line breaks (#1987)

Before v0.2.1-beta the reader joined the lines of a multi-line remark without a separator (#1006). Closure imports
processed before that release keep such remarks until they run again; no statistic reads them. Start each of them
again, if its source file is still on disk:

```bash
php bin/console app:import:start <IMPORT_ID>
```

### After the deploy: IP addresses and user agents leave old audit entries (#1573)

The new daily job `audit_connection_data_retention` (04:35, on `async_priority_low`) removes `clientIp` and
`userAgent` from the metadata of every audit entry older than 90 days. Its first run clears the whole backlog in
batches of 5,000 entries; this cannot be undone, so take the regular backup before the deploy if you still need
those values. Nothing to run; the scheduler worker picks it up ([audit-log.md](audit-log.md#access-and-sensitive-data)).

### Deploy: raw data retention of imports (#1574)

The migration adds the nullable columns `import.raw_data_removed_at` and `import.reject_reason_counts`; it changes no
data. The new daily job `import_raw_data_retention` is off (`app.import.raw_data_retention.auto_purge: false`) and only
records `skip_reason: disabled`. Nothing to run now. Turn it on with v1.0 as described in
[import-raw-data-retention.md](import-raw-data-retention.md#turning-it-on).

### Deploy: CSP reports and browser events through the application (#974)

CSP violation reports no longer go from the browser to Sentry directly. While `SENTRY_DSN` is set, the CSP header
names the application's endpoint `/monitoring/csp-report`, which forwards the reports to Sentry
([content-security-policy.md](content-security-policy.md#reports-through-the-application-974)); the browser SDK uses
`/monitoring/tunnel` the same way ([observability-sentry.md](observability-sentry.md#browser-tunnel-and-csp-reports)).

1. Remove `SENTRY_CSP_REPORT_URI` from `shared/.env.local`; it is no longer read.
2. The server must reach the Sentry host of `SENTRY_DSN` over HTTPS (it already does for backend errors).
3. In Sentry, turn on **Project Settings → Security & Privacy → Prevent Storing of IP Addresses**: forwarded events
   carry the server's address instead of the visitor's.
4. After the deploy: `curl -sI https://<APP_URL>/login | grep -i content-security-policy` shows
   `report-uri /monitoring/csp-report`, and a test violation ([content-security-policy.md](content-security-policy.md#manual-violation-browser-console))
   appears in Sentry.

### Deploy: browser error and performance measurement, consent v3 (#974)

Signed-in users who agree to the error and performance measurement now also send JavaScript errors, page loads and
Web Vitals from their browser, through `/monitoring/tunnel`
([observability-sentry.md](observability-sentry.md#browser-sdk)).

1. Nothing to configure. Optional: `SENTRY_BROWSER_TRACES_SAMPLE_RATE` (default `0.1`) in `shared/.env.local`.
2. The deploy installs the new importmap packages (`@sentry/browser` and its modules) with `composer install`
   (`importmap:install`); the server needs `cdn.jsdelivr.net` for that, as for the other packages.
3. The consent texts are now `v3`. While Sentry is used, users who had agreed to the performance option see the
   cookie banner once more; everyone else keeps their choice
   ([usage-analytics.md](../04-features/analytics/usage-analytics.md#consent-version-and-the-performance-option)).
   Count them before the deploy:
   `php bin/console dbal:run-sql "SELECT consent_version, COUNT(*) FROM cookie_consent WHERE preferences->>'performance' = 'true' GROUP BY consent_version"`.
4. Update the privacy policy in the CMS (browser measurement, tunnel) before or with the deploy.
5. After the deploy, as a user with the measurement allowed: the page source has `<meta name="sentry-browser"`, a
   `POST /monitoring/tunnel` answers `200` in **Network**, and a `pageload` transaction appears in Sentry.

### Deploy: scheduler heartbeat and Sentry releases (#974)

1. Nothing to do on the server for the heartbeat: the worker sends the first check-in of `scheduler-heartbeat` within
   15 minutes after the deploy and Sentry creates the cron monitor
   ([observability-sentry.md](observability-sentry.md#scheduler-heartbeat)). Check it under **Crons** in Sentry and
   route its issues with an alert.
2. On the machine that deploys, set `SENTRY_AUTH_TOKEN` (scopes `project:releases`, `org:read`), `SENTRY_ORG`,
   `SENTRY_PROJECT` and, for the EU region, `SENTRY_URL=https://de.sentry.io`
   ([configuration.md](../06-reference/configuration.md#deploying-machine-not-the-server)). Commits are linked when
   the Sentry organization has the GitHub integration for the repository.
3. After the deploy, `dep deploy` prints `Sentry: release … deployed to …`, and the release shows the deploy under
   **Releases** in Sentry.

### Console commands: removed one-time commands (#953)

These commands served upgrades and repairs that are complete on every supported installation. They are removed
without replacement; nothing scheduled calls them. Scripts or notes of your own that call them must be updated.

| Removed command | Was used for |
|---|---|
| `app:user:normalize-usernames` | v0.1-beta → v0.2-beta |
| `app:hospital:backfill-participating-since` | v0.1-beta → v0.2-beta |
| `app:user:backfill-created-at` | v0.1-beta → v0.2-beta |
| `app:user-activity:backfill` | v0.1-beta → v0.2-beta |
| `app:explore:backfill-public-ids` and `bin/backfill-public-ids-until-done` | v0.1-beta → v0.2-beta |
| `app:audit:purge-import-assessments` | v0.1-beta → v0.2-beta |
| `app:analytics:classify-accesses` | v0.2.7-beta → v0.3-beta |
| `app:audit:backfill-derived` | v0.2.7-beta → v0.3-beta |
| `app:import:repair-indication-corruption` | repair of issue 521 |
| `app:statistics:closure-volume-snapshot` | comparison runs during the closure volume rework (ADR 015) |
| `app:content:analyze-page-images` and the Deployer task `content:analyze-page-images` | migration of page image sizes |

### Console commands: preview by default (#953)

These commands now only preview what they would do and change nothing unless `--apply` is given. Add `--apply` to
scripts, cron jobs or notes of your own that run them. Deployer (`research:grant-export-access` after the
migrations), the Make targets and the composer scripts already pass it; the scheduled jobs do not use the commands.

| Command | What changed |
|---|---|
| `app:kpi:aggregate` | needs `--apply`; `--date=YYYY-MM-DD` is replaced by `--from` and `--to` (both inclusive); `--days` stays |
| `app:analytics:aggregate` | needs `--apply`, which replaces `--dry-run`; `--date` is replaced by `--from` and `--to` |
| `app:storage:analyze` | `--apply` replaces `--persist` |
| `app:notification:reconcile` | needs `--apply` |
| `app:statistics:rebuild-projection` | needs `--apply` |
| `app:statistics:rebuild-closure-volume-projection` | needs `--apply` |
| `app:statistics:refresh-mviews` | needs `--apply` |
| `app:research:grant-export-access` | needs `--apply`, which replaces `--dry-run` |
| `app:import:requeue-all` | needs `--apply`, which replaces `--dry-run`; `--only-id` and `--only-ids` are replaced by `--import` (repeatable or comma-separated); `--notify-user` takes the user ID instead of the username. `bin/requeue-all-until-done` passes `--apply` |
| `app:import:start` | `--notify-user` takes the user ID instead of the username (the command still dispatches at once) |
| `app:import:discard-failed-rows` | `--apply` replaces `--force` |
| `app:statistics:closure-rebuild-requests` | `--retry-failed` and `--run` need `--apply`; the list stays read-only |
| `app:statistics:deduplicate-projection` | needs `--apply`, which replaces `--dry-run` |
| `app:statistics:explorer-views:sync` | needs `--apply` |
| `app:geo:geocode-hospitals`, `app:geo:fetch-isochrones` | `--hospital`, `--dispatch-area`, `--state` replace `--hospital-id`, `--dispatch-area-id`, `--state-id`; `--overwrite` replaces `--force`; `--dry-run` is gone (preview is the default) |
| `app:geo:prepare-location` | `--from-hospital` replaces `--from-hospital-id`; `--overwrite` replaces `--force`; `--dry-run` is gone |
| `app:geo:apply-prepared-location` | `--hospital` replaces `--hospital-id`; `--overwrite` replaces `--force`; `--dry-run` is gone |
| `app:reference:import` | needs `--apply`, which replaces `--dry-run`; `--user` takes the user ID (default: the user `admin`) |
| `app:reference:propose-from-rejects` | `--output-dir` replaces `--output` (it names a directory) |
| `app:allocation:backfill-indications` | needs `--apply`, which replaces `--dry-run` |
| `app:user:delete`, `app:user:promote-admin`, `app:user:demote-admin` | take the user ID as argument (`app:user:delete 7`) instead of asking for the username; they still ask for confirmation and show the username |
| `app:user:reset-two-factor` | takes the user ID instead of the username |
| `app:backup:create` | `--output-dir` replaces `--target-dir` (`bin/ops/scheduled-backup.sh` keeps its own `--target-dir` option) |
| `app:backup:restore` | needs `--apply`, which replaces `--confirm-destructive`; with `--apply` it still asks unless `--no-interaction` is given. `make backup-restore` and `bin/ops/demo-reset.sh` pass it |
| `app:feedback:quarantine-summary` | needs `--apply`, which replaces `--dry-run` |
| `app:encounter:match`, `app:encounter:learn-plausibility`, `app:encounter:retry-assignments`, `app:encounter:clean-up`, `app:encounter:mts-catalog:backfill-first-seen` | need `--apply` |
| `app:encounter:delete-expired-source-files` | needs `--apply`, which replaces `--dry-run`; the daily scheduled job is unaffected |
| `app:encounter:match`, `app:encounter:evaluate-matcher` | `--from` without `--to` now runs through yesterday (before: only the `--from` day), as in every command with a day range; pass `--to` for a single day |
| `app:encounter:curation:import` | needs `--apply`, which replaces `--dry-run`; `--user` takes the user ID (default: the user `admin`) |
| `app:generate:dataset`, `app:generate:imports` | need `--apply`, which replaces `--dry-run`; `--hospital` takes the hospital ID instead of the public id, and so do the keys of the `--profiles` file of `app:generate:dataset`; `app:generate:dataset --from` without `--to` now runs up to the month before last (before: refused) |
| `app:generate:scenario` | needs `--apply`, which replaces `--dry-run`; `--remove` also needs `--apply` (without it lists the imports); `--dispatch-area` and `--hospital` take IDs instead of the dispatch area name and the hospital public id |
| `app:demo:hospital:create` | `--apply` replaces `--yes`; with `--no-interaction` and without `--apply` it only shows the summary (before: it wrote); `--hospital` and `--dispatch-area` take IDs instead of the public id and the name |
| `app:demo:csv`, `app:generate:encounter-files` | `--hospital` takes the hospital ID instead of the public id; `--output-dir` replaces `--dir` |
| `app:dev:reset-operational-data` | needs `--apply`, which replaces `--dry-run` and `--force`; with `--apply` it still asks unless `--no-interaction` is given |

Invalid options of `app:kpi:aggregate` and `app:analytics:aggregate` now exit with `2` instead of `1`; so does a value
that is not an ID (for example a public id or a name) in the `--hospital`, `--dispatch-area` and `--user` options.

### Console commands: renamed commands (#953)

Read-only diagnostics are grouped under `app:check:*`, the pattern package commands under `app:generate:patterns:*`.
The old names are gone; there are no aliases. Update scripts or notes of your own that call them; nothing scheduled
calls them.

| Old command | New command |
|---|---|
| `app:env:check` | `app:check:environment` (an unknown `--check-profile` now exits with `2`) |
| `app:geo:check-dispatch-areas` | `app:check:dispatch-areas` |
| `app:allocation:audit-indication-review` | `app:check:indication-review` (`--json` is now `--format=json`) |
| `app:statistics:closure-volume-diagnostics` | `app:check:closure-volume` |
| `app:media:check` | `app:media:verify` (only reports without `--apply`; with `--apply` it deletes orphans and stores the result like the scheduled job) |
| `app:reminder:preview --hospital-id=<id> --send` | `app:reminder:send --hospital=<id> --apply` (without `--apply` it shows the email) |
| `app:patterns:write-defaults` | `app:generate:patterns:write-defaults` (`--overwrite` replaces `--force`) |
| `app:patterns:validate` | `app:generate:patterns:validate` |
| `app:generate:encoding-csv` | `app:dev:generate-encoding-csv` |

New: `app:check:health` runs the checks of `GET /health` on the server and shows every result
([health-check.md](health-check.md#console-appcheckhealth)).

The rules behind these changes (names, options, preview and `--apply`, exit codes) are in
[console-commands.md](../06-reference/console-commands.md#conventions).

## v0.3.4-beta → v0.3.5-beta

Security hotfix: nelmio/security-bundle 3.9.1 for the advisories of 2026-12-08. No configuration changes, no
migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.3.5-beta`.
- The response headers of a page still contain `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`,
  `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security` and
  `Content-Security-Policy-Report-Only`.

## v0.3.3-beta → v0.3.4-beta

Security hotfix: spomky-labs/otphp 11.5.2 for the advisory of 2026-12-05, and two npm security updates. No
configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.3.4-beta`.
- Sign in with an account that uses two-factor authentication, and open the two-factor setup page of an account
  without it: the QR code is shown.

## v0.3.2-beta → v0.3.3-beta

Storage hotfix (#2110): `closure_volume_hour` had become the largest table (3.5 GB of 7.4 GB on the production
instance). Its rows move into `closure_volume_population_hour`, one row per population-hour with the five metrics as
columns, and `closure_volume_hour` becomes a view with the former columns. The projection needs about 40 % of the space
before; the shown closure analytics stay the same. One migration, no configuration changes and no one-time commands.

### Before the deploy

1. **Back up** the database and files ([backup-restore.md](backup-restore.md)).
2. **Free space:** while the migration runs, the old table and the new one (about 40 % of the old size) exist side by
   side. Check that at least that much is free; on the production instance about 1.5 GB.

### Deploy

```bash
vendor/bin/dep deploy -o keep_maintenance=true
```

The migration copies the projection into the new table and drops the old one; it locks the closure tables for about
a minute (34–45 s on a copy of the production data with 7.4 million rows). Then switch the maintenance mode off:

```bash
vendor/bin/dep maintenance:off      # or on the server: php bin/console app:maintenance off
```

Going back: `php bin/console doctrine:migrations:migrate prev` restores the former table with the same rows (needs
the space of the old table again).

### Check

- `GET /health` reports `ok` and the footer shows `v0.3.3-beta`.
- `php bin/console dbal:run-sql "SELECT pg_size_pretty(pg_total_relation_size('closure_volume_population_hour'))"`
  shows the new size, and *Closure analytics* shows the same events and figures as before.

### Optional: give back space of other tables

Rows that imports, rebuilds and clean-ups replaced leave free space inside the table files ("bloat"). PostgreSQL reuses
it, but does not give it back to the file system. `VACUUM FULL` rewrites a table compactly. It locks the table while it
runs and temporarily needs free space of the table's new size, so run it in the maintenance mode, one table at a time,
largest last:

```bash
php bin/console app:maintenance on
php bin/console dbal:run-sql "VACUUM (FULL, ANALYZE) import_reject"
php bin/console dbal:run-sql "VACUUM (FULL, ANALYZE) audit_log"
php bin/console dbal:run-sql "VACUUM (FULL, ANALYZE) allocation_stats_projection"
php bin/console dbal:run-sql "VACUUM (FULL, ANALYZE) allocation"
php bin/console app:maintenance off
```

On the production data of 2026-12-02 this gives back about 1 GB (the tables measured 2.0 GB less in a fresh restore of
the same backup). The storage page in the admin area shows the table sizes before and after.

## v0.3.1-beta → v0.3.2-beta

Security hotfix: the board members block shows visitors without the participant role display names only, never usernames (#1711). No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.3.2-beta`.
- Open a page with the board members block in a private window: it shows display names or "Board Member", no usernames.

## v0.3-beta → v0.3.1-beta

Security hotfix: easycorp/easyadmin-bundle 5.10.4 for the advisories of 2026-11-25. No configuration changes, no migrations and no one-time commands.

An installation still on v0.2.x follows the [v0.2.7-beta → v0.3-beta](#v027-beta--v03-beta) section and deploys v0.3.1-beta directly.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.3.1-beta`.
- Sign in as an administrator, open the admin dashboard, a user detail page and the media library without errors.

## v0.2.7-beta → v0.3-beta

This release contains 59 database migrations, some of which remove data for good. It moves the media files into a new
storage, takes the dispatch-area geography over into the database, requires two-factor authentication for
administrators and needs a few one-time commands. Plan a maintenance window of about an hour: the migrations, the media
copy and the geography takeover take seconds (about four seconds on a copy of the production database with 2.3 million allocations), the one-time commands
and checks the rest. From the switch to the new release on, the [maintenance mode](deployment.md#maintenance-mode)
keeps everyone but administrators out.

Run the deploy from an up-to-date checkout of `main`: Deployer uses the `deploy.php` of the local checkout. An installation still on v0.2.6-beta follows the same steps; v0.2.7-beta changed no schema or configuration.

### Before the deploy

**1. Check the requirements**, from `<deploy_path>/current`:

```bash
php -m | grep pcntl                  # without it, stopping the worker interrupts the running message
systemctl --user cat messenger       # must consume async_priority_high async_priority_low async_mail scheduler_default
php bin/console messenger:stats --env=prod
php -m | grep -i -E '^(phar|zlib)$'  # data extract archives: lists both Phar and zlib
php -r 'var_dump(class_exists("PharData"));'  # must print bool(true)
grep _ro ~/.pgpass                   # read-only database user for data extract requests (Uberspace)
```

Reaction notifications, boundary fetches, data extract exports and several background jobs need a worker on
`async_priority_low`.

**2. Resolve data that would block or break the upgrade:**

```bash
# Must be empty, otherwise a migration stops the deploy. Rename the affected users.
php bin/console dbal:run-sql --env=prod "SELECT lower(username), count(*) FROM \"user\" GROUP BY 1 HAVING count(*) > 1"
# Must be 0, otherwise these users cannot sign in with their email address.
php bin/console dbal:run-sql --env=prod "SELECT count(*) FROM \"user\" WHERE email <> lower(email)"
# Rename these users: profiles of digits-only usernames return 404.
php bin/console dbal:run-sql --env=prod "SELECT id, username FROM \"user\" WHERE username ~ '^[0-9]+$'"
# Must be 0, otherwise the new help section hides these pages.
php bin/console dbal:run-sql --env=prod "SELECT id, slug FROM page_translation WHERE slug IN ('help','glossary','data-catalog')"
```

**3. Back up.** `app:backup:create` is only available from v0.3 on. For this upgrade, stop the worker and use the
database script plus an archive of all data directories:

```bash
systemctl --user stop messenger
mkdir -p ~/backups/v0.3-pre && chmod 700 ~/backups/v0.3-pre
cd <deploy_path>/current
BACKUP_DIR=~/backups/v0.3-pre ./bin/ops/backup-database.sh
tar -czf ~/backups/v0.3-pre/ivena-stats-files.tar.gz -C <deploy_path>/shared var/imports var/reference var/geo/hospital-isochrones public/uploads/media
cp <deploy_path>/shared/.env.local ~/backups/v0.3-pre/env-local.bak && chmod 600 ~/backups/v0.3-pre/env-local.bak
```

The deploy starts the worker again.

**4. Know what is removed.** If you still need any of this, export it now:

- Analytics of the removed Filters, Adoption, Journeys and Performance pages, including request durations.
- The role `ROLE_CLOSURE_BETA`. Closure Analytics and closure imports are available to everyone with the matching
  hospital grants.

Saved Explorer views are rewritten: the period `all` becomes `last_12_months` with the same numbers. The age groups
`0_18` and `19_29` become `0_17` and `18_29`, so their numbers change by the 18-year-olds.

**5. Configuration** in `shared/.env.local`:

- **`APP_TWO_FACTOR_KEY`** (required in practice): two-factor authentication is new and required for administrators
  (#1357, #1567, [ADR 040](../02-architecture/decisions/040-two-factor-authentication.md)). Create the key with
  `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'` and keep a copy with the other secrets. Without it two-factor
  authentication is not offered and the obligation has no effect. Tell the administrators to have an authenticator app
  at hand.
- **`RESEARCH_DATABASE_URL`**: the read-only user for data extract requests, on Uberspace `<account>_ro` with its
  password from `~/.pgpass` (not the password of the normal user):
  `postgresql://<account>_ro:<password>@127.0.0.1:5432/<account>?serverVersion=18&charset=utf8`. Without it the
  extract queries cannot run; the rest of the application works. Leave `RESEARCH_EXPECT_READ_ONLY` at its default `1`.
- **`APP_TERMS_VERSION`**: leave it empty for this release (see after the deploy).
- Not hosted on Uberspace: set `APP_UBERSPACE_CREDIT=false`.
- Optional: `SENTRY_DATA_LOCATION` (`eu`, `us`, `self_hosted`). If you use Sentry, name it as a processor in your
  privacy policy; the consent text is now version `v2`.
- A local configuration that still sets `app.meta.hoster` must drop it, or the container build fails.

**6. Free space** for a second copy of the media files. The old directory stays until v0.4.

**7. Announce** a short maintenance window to the users.

### Deploy

```bash
vendor/bin/dep deploy -o keep_maintenance=true
```

Besides the usual steps, the deploy switches the maintenance mode on, stops the worker, runs the migrations, copies the
media into `shared/var/media`, takes over the district geography and verifies it
([ADR 041](../02-architecture/decisions/041-dispatch-area-geography-as-master-data.md)), then switches to the new
release and starts the worker. The maintenance mode stays on.

v0.2.7-beta does not know the maintenance mode: during the migrations themselves requests still reach the old release
and may fail. From the switch to v0.3-beta on, users see the maintenance page and administrators can work alone.

If the media copy or the geography check fails, the deploy stops before the switch and the worker starts again. The
previous release then runs on the **already migrated** database, where parts of it no longer work. Fix the cause and
deploy again; both steps continue where they stopped. If you cannot fix it soon, go back as described below.

### After the deploy

Sign in as an administrator. You are sent to `/settings/two-factor` and set up two-factor authentication first; keep
the backup codes. Then run from `<deploy_path>/current`, in this order, with `--env=prod`. Commands with `--apply`
preview without it.

**1. Configuration:** `php bin/console app:env:check --check-profile=prod`.

**2. Access statistics**, on the day of the deploy. Raw data past the retention is deleted every night and cannot be
counted afterwards:

```bash
php bin/console app:analytics:classify-accesses
php bin/console app:analytics:classify-accesses --apply
php bin/console app:analytics:aggregate --days=31 --no-cleanup
```

**3. Audit log:**

```bash
php bin/console app:audit:backfill-derived
php bin/console app:audit:backfill-derived --apply
```

**4. Feedback quarantine.** Review the listed entries in the admin area before applying:

```bash
php bin/console app:feedback:reclassify
php bin/console app:feedback:reclassify --apply
```

**5. Closure imports** rejected for the removed beta role, if there are any:

```bash
php bin/console dbal:run-sql "SELECT DISTINCT import_id FROM import_run WHERE reason_code = 'missing_closure_role'"
php bin/console app:import:start <import id>
```

**6. Rows of failed imports.** Review the dry run first. It lists hospitals that leave the comparison groups. Rows are
kept when the source file is missing or when they belong to the last successful run. The numbers of the listed hospitals
go down, so tell their users. Run this before any reprocessing:

```bash
php bin/console app:import:discard-failed-rows
php bin/console app:import:discard-failed-rows --force
```

If the command lists older imports to reprocess, run them afterwards, one by one:

```bash
php bin/console app:import:start <import id>
```

**7. Content URLs**, only once the release works. After this step a return to v0.2 shows broken images in the
rewritten content:

```bash
php bin/console app:media:rewrite-content-urls
php bin/console app:media:rewrite-content-urls --apply
```

Old file names listed by the preview have no moved media item; their URLs keep working through the redirect until v0.4.

**8. Data extract requests** (#1635, [ADR 045](../02-architecture/decisions/045-data-extract-requests.md),
[feature docs](../04-features/research/README.md)): give the Board members the role "Board member" on their user page
in the admin backend. Only they vote; administrators do the formal check and write the queries. Deployer created
`shared/var/research/exports` for the archives (seven days each); it holds pseudonymised data and is not part of the
backups. The new notification category "Data extract requests" has seven types; "Request submitted" is off by default.

**9. Backups**, which run automatically from this release on (#1568,
[scheduled backups](backup-restore.md#scheduled-backups)):

1. On the server, run `bin/ops/scheduled-backup.sh --dry-run` once from `current`, then add the weekly crontab line
   (Wednesdays 03:00 UTC) and remove old cron lines that call `bin/ops/backup-*.sh`.
2. On the operator's machine, run `bin/ops/pull-backups.sh … --delete-from-server` once by hand, then install the
   `launchd` job for the off-site copy ([off-site copy](backup-restore.md#off-site-copy)). From then on the server
   holds only the newest backup until it is copied.

**10. Your own content pages.** The texts of the application now call the allocation data pseudonymised and comparisons
aggregated. Check that your terms of use, privacy policy and other CMS pages do not promise anonymised data. Publish the
help article on data extract requests and the terms section on research and data extracts with this release.

### What changes for users

- **Terms of use** (#1564, [ADR 043](../02-architecture/decisions/043-terms-of-use-version-by-configuration.md)): new
  registrations store their acceptance. Once the revised terms are published on the terms page, set
  `APP_TERMS_VERSION` (for example `2026-12`) in `shared/.env.local`; everyone is then asked to accept at their next
  login. Neither a release nor a cache clear is needed.
- **Upload authority** (#1565): every upload for a hospital needs a stored confirmation "I am authorised to upload data
  for this hospital", asked once per hospital at the next upload. Nothing is backfilled; administrators are not asked.
  After a new terms version, the acceptance page at login renews it. Hospital assignment requests offer the same
  sentence; an approval with the import permission stores it.
- **Encounter uploads** ask for one extended confirmation (tool, no direct identifiers, participation agreed with the
  hospital's data protection) and store it with the terms version (#1563). Earlier uploads show "No".
- **Explore** shows individual allocations only for the viewer's own hospitals (#1566, ADR 044): owner or any hospital
  grant; administrators still see all. MCI cases and the data catalog's coverage figures stay visible across
  hospitals. Announce this to participants.
- **Remembered sign-ins** end once: the remember-me cookie now also covers the state of two-factor authentication
  (#1695), so every cookie issued before the upgrade is invalid and users sign in again.
- **Export** moved from the top navigation into Tools ("Zuweisungen exportieren", `/tools/allocation-export`); the old
  URLs under `/hospitals/export/allocations` redirect until v0.4-beta (#1633).

### Check

```bash
php bin/console doctrine:migrations:status
php bin/console app:media:migrate-storage --dry-run   # "Every media item is in the media storage."
php bin/console app:media:check --full                # exit code 0
php bin/console app:geo:check-dispatch-areas
php bin/console debug:scheduler                       # 18 recurring jobs
php bin/console messenger:failed:show
```

`GET /health` answers 200 and the footer shows `v0.3-beta`; while the maintenance mode is on, the status is `degraded`.
On the admin dashboard, `two_factor` reports `ok` (not `disabled`), `research_export` reports `read_only` (`writable`
means the URL uses a user that can change data, `disabled` that it is empty), and `maintenance` reports `on`. Every
administrator has two-factor authentication switched on (user list in the admin).

Open a page and a blog post with images: they load from `/media/…`, and an old `/uploads/media/<file>` link redirects.
The dispatch-area maps show their areas with the BKG attribution.

Media items whose file was already missing before the deploy stay outside the storage. The dry run then says "No file
left to move, but N media item(s) have no file". Restore their files into `shared/public/uploads/media` and run
`app:media:migrate-storage --legacy-dir=<deploy_path>/shared/public/uploads/media` again, or delete the media items.

When every check passes, switch the maintenance mode off and open a page as a regular user:

```bash
vendor/bin/dep maintenance:off      # or on the server: php bin/console app:maintenance off
```

`/health` then reports `healthy` and the `maintenance` check `off`. The job run log shows the first runs of the new
scheduler jobs over the next day.

### Going back

`vendor/bin/dep rollback` alone is not enough, because v0.2.7 needs the columns the migrations removed. v0.2.7 ignores
the maintenance mode. Stop the worker, roll back, restore the database from the backup and start the worker:

```bash
systemctl --user stop messenger
vendor/bin/dep rollback                # on your machine
cd <deploy_path>/current
RESTORE_CONFIRM=yes BACKUP_FILE=~/backups/v0.3-pre/ivena-stats-db-<time>.dump ./bin/ops/restore-database.sh
php bin/console cache:clear --env=prod
rm -f <deploy_path>/shared/var/maintenance/enabled
systemctl --user start messenger
```

Data written after the backup is lost. If the content URLs were already rewritten (step 7), restore the files archive as
well.

## v0.2.6-beta → v0.2.7-beta

Security hotfix: the Symfony components 8.1.12 for the advisories of 2026-11-25. No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.7-beta`.
- Sign in and out, open the start page, a blog post, the statistics overview and the admin dashboard without errors.

## v0.2.5-beta → v0.2.6-beta

Security hotfix: twig/twig and twig/html-extra 3.31.1 for the advisories of 2026-11-23 and 2026-11-24. No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.6-beta`.
- The start page, a blog post and the statistics overview open without errors.

## v0.2.4-beta → v0.2.5-beta

Security hotfix: symfony/ux-icons and symfony/ux-live-component 3.8.1 for the advisories of 2026-11-24. No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.5-beta`.
- The icons in the navigation show.
- The selection forms of the Analysis Explorer and of Benchmarking update after a change.

## v0.2.3-beta → v0.2.4-beta

Security hotfix: EasyAdmin 5.10.2 for the advisories of 2026-11-17. No configuration changes, no migrations and no one-time commands. The admin backend has EasyAdmin's refreshed design from 5.9.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual. The deploy installs the new EasyAdmin assets into `public/bundles`.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.4-beta`.
- `/admin` and `/admin/user` open for an administrator.

## v0.2.2-beta → v0.2.3-beta

Security hotfix for the admin feedback views. Deployer now keeps two releases instead of ten ([deployment.md](deployment.md#host-options)). No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

The deploy deletes all releases except the new one and the current one. Make sure nothing on the server still depends on an older release:

- Media uploads are in `<deploy_path>/shared/public/uploads/media`. If that directory is missing or empty, run the one-time `media:migrate-to-shared` first ([deployment.md of v0.2.3-beta](https://github.com/nplhse/collaborative-ivena-statistics/blob/v0.2.3-beta/docs/05-operations/deployment.md#media-uploads-shared-across-releases)).
- No backup, export or worker unit points at a fixed `<deploy_path>/releases/N` path.

To keep more releases on a host, set `keep_releases` in its `hosts.yaml` entry.

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.3-beta`.
- `/admin/feedback` opens for an administrator.
- `ls <deploy_path>/releases` lists two releases.

## v0.2.1-beta → v0.2.2-beta

Hotfix for the closure analytics overview, which ran out of PHP memory ([#1011](https://github.com/nplhse/collaborative-ivena-statistics/issues/1011)), and Symfony 8.1.11 for the security advisories of 2026-11-04. No configuration changes, no migrations and no one-time commands.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.2-beta`.
- `/statistics/closure-analytics` opens for a participant and for an administrator. The two volume cards show a skeleton first and then their values.

## v0.2-beta → v0.2.1-beta

Hotfix for closure-list imports ([#1003](https://github.com/nplhse/collaborative-ivena-statistics/issues/1003), [#1004](https://github.com/nplhse/collaborative-ivena-statistics/issues/1004)). No configuration changes and no migrations.

### Before the deploy

**Back up** the database and files ([backup-restore.md](backup-restore.md)).

### Deploy

Deploy as usual.

### After the deploy

Closure imports that failed before the hotfix keep their old result until they run again. Two kinds are affected:

- grouped exports (one record per closure unit) that failed with almost every row rejected;
- imports with `DURATION_MISMATCH` rejects for closures across a daylight saving time switch.

1. **Find them** (read only):

   ```bash
   php bin/console dbal:run-sql "SELECT i.id, i.status, i.rows_rejected FROM import i WHERE i.type = 'Closure' AND (i.status = 'Failed' OR EXISTS (SELECT 1 FROM import_reject r WHERE r.import_id = i.id AND r.messages::text LIKE '%DURATION_MISMATCH%')) ORDER BY i.id"
   ```

2. **Run each of them again.** `app:import:requeue-all` only handles allocation imports, so start closure imports one by one. The command dispatches right away; the source file must still be on disk ([closure-import.md](../04-features/import/closure-import.md#requeue)):

   ```bash
   php bin/console app:import:start <IMPORT_ID>
   ```

   A worker must consume `async_priority_high`. Each successful run schedules one closure analysis rebuild for its hospital.

Allocation imports do not need to run again. Text fields stored before the hotfix may have lost their line breaks; that is tracked in [#1006](https://github.com/nplhse/collaborative-ivena-statistics/issues/1006).

### Check

- `GET /health` reports `ok` and the footer shows `v0.2.1-beta`.
- The re-run closure imports end as `Completed` or `Partial`. Remaining rejects are unknown departments or reasons, not `GROUPED_LIST_MISMATCH` or `DURATION_MISMATCH` ([closure-import.md](../04-features/import/closure-import.md#rejects)).
- Closure Analytics lists the closures of the affected hospitals.

## v0.1-beta → v0.2-beta

### Before the deploy

1. **Back up** the database and files ([backup-restore.md](backup-restore.md)).
2. **Move the storage budget** in `shared/.env.local` from `APP_ADMIN_STORAGE_LIMIT_BYTES` to `STORAGE_BUDGET_BYTES` (same value in bytes). v0.2 still reads the old name as a fallback; a later release drops it ([ADR 017](../02-architecture/decisions/017-storage-monitoring.md)).
3. **Remove `MAILER_BULK_DELAY_MS`** from `shared/.env.local` if it is set. It is no longer read; the rate limiter of the `async_mail` transport spaces emails ([notification README](../04-features/notification/README.md#email-delivery)).
4. **Review the new optional variables** in [configuration.md](../06-reference/configuration.md): `ANALYTICS_RAW_RETENTION_DAYS` (default 30), `STORAGE_CAPACITY_SOURCE`, `OPENROUTESERVICE_API_KEY` (only for geocoding and isochrones, see step 8 after the deploy), `MAP_TILE_URL` / `MAP_TILE_ATTRIBUTION` / `MAP_TILE_MAX_ZOOM`, `SENTRY_TRACES_SAMPLE_RATE`, `SENTRY_CSP_REPORT_URI`. The defaults work without changes.
5. **Let the import queue run empty.** Import messages queued before the deploy carry no import run and are processed without run history and without notifications ([ADR 016](../02-architecture/decisions/016-notification-system.md#transition-for-queued-import-messages)). Wait until `php bin/console messenger:stats` shows no pending messages in `async_priority_high`, then deploy. The v0.2 deploy only asks the worker to stop right before the switch, after the migrations, and systemd starts it again; to keep the worker away from the migrations, stop it yourself first (`systemctl --user stop messenger`; the deploy starts it again). From v0.3 on the deploy stops the service before the migrations (#1544).

The worker command line and the systemd unit are unchanged ([messenger-workers.md](messenger-workers.md)). The new Deployer shared directories `var/reference` and `var/geo/hospital-isochrones` are created by the deploy.

### Deploy

Deploy as usual. The deploy applies 39 migrations. Besides new tables and indexes, they change existing data:

- The roles `ROLE_RECEIVES_NOTIFICATION` and `ROLE_FEEDBACK_RECIPIENT` become notification preferences of the affected administrators, and the monthly reminder opt-out becomes a preference override.
- Users who already have a successful import get their first-import milestone, so they are not congratulated again.
- Every enabled user gets one in-app notification that announces the notification system. No email is sent for it.
- Reference tables without a `public_id` get one, and the column becomes required.

### After the deploy

Run once, in this order:

1. **Configuration:** `php bin/console app:env:check --check-profile=prod`.
2. **Usernames:** a username policy applies since v0.2. Rename existing names that break it:

   ```bash
   php bin/console app:user:normalize-usernames
   php bin/console app:user:normalize-usernames --apply
   ```

   Names listed as `collision` or `still_invalid` are not changed; rename them by hand.
3. **Participation dates** for the participating-hospitals history on the dashboard:

   ```bash
   php bin/console app:hospital:backfill-participating-since
   php bin/console app:hospital:backfill-participating-since --apply
   ```

4. **Export periods of existing imports**, used as coverage by closure analytics ([closure-architecture.md](../04-features/statistics/closure-architecture.md)):

   ```bash
   php bin/console app:import:derive-export-periods
   php bin/console app:import:derive-export-periods --apply
   ```

5. **Data coverage of existing imports**, shown on the import detail pages ([data-coverage.md](../04-features/import/data-coverage.md#backfill)):

   ```bash
   php bin/console app:import:derive-data-coverage
   php bin/console app:import:derive-data-coverage --apply
   ```

6. **Usage analytics history:** raw events since the analytics rollout are aggregated into daily tables. The nightly job catches up 30 days per run; to finish at once, cover the days since the rollout (at most 366), for example:

   ```bash
   php bin/console app:analytics:aggregate --days=120
   ```

   Raw rows are deleted only for days that were aggregated ([aggregation-and-retention.md](../04-features/analytics/aggregation-and-retention.md)).
7. **First storage measurement**, so storage health is not `unavailable` until the nightly run: `php bin/console app:storage:analyze --persist`.
8. **Maps (optional):** geocode hospitals and fetch isochrones for the allocation and catchment maps; needs `OPENROUTESERVICE_API_KEY` ([hospital-geodata.md](hospital-geodata.md)).
9. **Reference catalog snapshot:** the repository no longer contains the curated catalog; the production database is its source ([ADR 020](../02-architecture/decisions/020-portable-reference-catalog.md)). Export a snapshot and keep a copy outside the server: `php bin/console app:reference:export`.

Repairs for data imported before the fixes in v0.2. Check with the preview and skip when there is nothing to do:

- **Indication corruption (issue 521):** imports that ran before the fix can hide cases from statistics. Follow the runbook [repair-indication-corruption.md](../04-features/import/repair-indication-corruption.md).

One-time tools from earlier releases, if they have not run on this installation yet:

- `app:user:backfill-created-at --apply` and `app:user-activity:backfill --apply` ([console-commands.md](../06-reference/console-commands.md#user))
- `app:explore:backfill-public-ids` for `allocation` and `mci_case` ([explore-public-ids.md](../04-features/allocation/explore-public-ids.md))
- `app:audit:purge-import-assessments` ([audit-log-maintenance.md](audit-log-maintenance.md))

### Check

- `GET /health` reports `ok` ([health-check.md](health-check.md)).
- **Admin → System → Messenger** shows a running worker and no failed messages; **Job runs** lists the scheduler jobs ([messenger-monitoring.md](messenger-monitoring.md)).
- The notification bell shows the announcement.
- One upload or reprocess finishes and its import notification appears in the bell ([import-runs.md](../04-features/import/import-runs.md)).
