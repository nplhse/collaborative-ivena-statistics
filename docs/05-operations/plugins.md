# Plugins

**Audience:** Operators and maintainers.

A plugin is a Composer package that requires `nplhse/cois-plugin-api` and ships a Symfony bundle
([ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md)). Installing, updating and removing a
plugin is a deployment with a changed `composer.json` and `composer.lock`; the web interface has no actions for it.
Removing a plugin never deletes its data. To remove a plugin, take its bundle out of `config/bundles.php` and remove
its package with Composer: a package whose bundle is not registered counts as removed, but `app:plugin:status
--strict` reports it as an unfinished removal.

Install only plugins whose code you have reviewed, and review every update the same way. A plugin has the same trust
as the application and can read and change all of its data
([Trust and obligations](../02-architecture/plugin-api.md#trust-and-obligations)).

## Page "Plugins"

Admin, **System → Plugins** (`/admin/operations/plugins`, administrators only). Read-only.

- **Header:** number of installed plugins and the plugin API version of the application.
- **Installed plugins:** package, plugin key (marked when the key is recorded for another package; "Bundle not
  registered" when the package has no registered plugin bundle), installed version, the plugin API range the plugin requires and whether it is
  compatible ("API not declared" when the package requires no range, #3278), its components (for example encounter schemas; none for a plugin without one), and its migrations:
  executed, new, and executed with the class no longer available.
- **Data without installed plugin:** encounter schemas with imports whose plugin is not installed (with the number
  of imports), and executed migrations of a namespace that no migrations path names any more. After a plugin was
  removed with its data kept, this is the expected state, not an error.

The page shows the installation and integration state. It does not say whether a plugin works.

## `app:plugin:status`

```bash
bin/console app:plugin:status
bin/console app:plugin:status --strict
```

The same data on the console. Without `--strict` it always exits with 0 and prints problems as a warning. With
`--strict` it exits with 1 when an installed plugin

- requires a plugin API range that does not include the version of the application,
- does not declare a plugin API range (#3278): its bundle is registered, but its package does not require
  `nplhse/cois-plugin-api`,
- has migrations that have not run,
- has executed migrations whose class is not available,
- has no registered plugin bundle (package present, bundle not in `config/bundles.php`, #2906),
- declares a plugin key that is recorded for another package, or
- breaks a plugin obligation (#2893): an encounter plugin has no hospital data remover, a column of a mapped table
  refers to user accounts but no personal data reference lists it, or the plugin's data tables do not match the
  database (#2888, [Data tables](../02-architecture/plugin-api.md#data-tables)).

Every deploy runs the command with `--strict` after the migrations ([deployment.md](deployment.md#what-happens-on-deploy)),
and so does `make upgrade-prod`. If you deploy another way, run it yourself after the migrations.

Tables of a removed plugin do not count for the personal data check: they stay without code after a removal.

Data without an installed plugin does not make it fail.

The command records every plugin key it sees for the first time with the Composer package of its bundle, with or
without `--strict` (table `plugin`, [Plugin key](../02-architecture/plugin-api.md#plugin-key)). On every run it also
stores the plugin's current data table list with the key, unless the key is recorded for another package
([Data tables](../02-architecture/plugin-api.md#data-tables)). The record stays
when the plugin is removed, so another package can never take over the key and with it the permissions of the old
plugin. A wrong record can only be corrected in the database. The plugin operations of ADR 057 run it with `--strict`
after the migrations (#2758).

## Removing a plugin

The recommended way removes the data first ([ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md#removal-of-a-plugin)):

1. Let the worker handle the messages of the plugin, so its queue is empty (**Admin → System → Monitoring →
   Messenger**, [messenger-monitoring.md](messenger-monitoring.md)).
2. Purge the data of the plugin (#2752).
3. Remove the package with Composer and deploy.

Removing the package with its data kept is a shortcut for a temporary deactivation, for example after a security
problem or with an incompatible dependency. It is not the intended way, and it has consequences:

- The health check `plugins` is `degraded` until the plugin is reinstalled or its data is purged
  ([health check](health-check.md#checks)). The page "Plugins" lists the data under **Data without installed plugin**.
- A backup with migrations of the removed plugin can be restored. The plan warns and names the plugin
  ([backup and restore](backup-restore.md#restore-command), #2873).
- Messages of the plugin that were still waiting have no handler any more. They end up in the `failed` transport;
  remove them there by hand (`php bin/console messenger:failed:remove`).
- User accounts keep the roles the plugin declares ([Roles](../02-architecture/plugin-api.md#roles), #2887). The roles
  have no effect and are not visible in the user administration. They take effect again when the plugin is reinstalled.
- Audit entries of the plugin's classes stay in the audit log with their class name.
- The removal of a hospital's data and *Settings → Privacy* (`/settings/personal-data`) use the plugin's data tables
  that the last deploy with the plugin stored ([hospital data removal](hospital-data-removal.md#starting-it),
  [Data tables](../02-architecture/plugin-api.md#data-tables), #2888). Remove a plugin only after a deploy of
  version 0.5 or later with the plugin installed: an earlier deploy stored no list, and the plugin's data would then be
  left out of both.

## Read-only mode

Plugin operations start in the read-only maintenance mode: administrators can read the backend, but no change goes
through the web interface (`app:maintenance read-only`, Deployer `maintenance:read-only`). After the technical steps
passed, they switch to the normal maintenance mode (`app:maintenance on`), so administrators can finish their work.
Details: [deployment.md](deployment.md#maintenance-mode).
