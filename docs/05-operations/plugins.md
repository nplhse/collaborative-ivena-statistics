# Plugins

**Audience:** Operators and maintainers.

A plugin is a Composer package that requires `nplhse/cois-plugin-api` and ships a Symfony bundle
([ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md)). Installing, updating and removing a
plugin is a deployment with a changed `composer.json` and `composer.lock`; the web interface has no actions for it.
Removing a plugin never deletes its data. To remove a plugin, take its bundle out of `config/bundles.php` and remove
its package with Composer: a package whose bundle is not registered counts as removed, but `app:plugin:status
--strict` reports it as an unfinished removal.

## Page "Plugins"

Admin, **System → Plugins** (`/admin/operations/plugins`, administrators only). Read-only.

- **Header:** number of installed plugins and the plugin API version of the application.
- **Installed plugins:** package, plugin key (marked when the key is recorded for another package; "Bundle not
  registered" when the package has no registered plugin bundle), installed version, the plugin API range the plugin requires and whether it is
  compatible, its components (for example encounter schemas; none for a plugin without one), and its migrations:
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
- has migrations that have not run, or
- has executed migrations whose class is not available,
- has no registered plugin bundle (package present, bundle not in `config/bundles.php`, #2906), or
- declares a plugin key that is recorded for another package.

Data without an installed plugin does not make it fail.

The command records every plugin key it sees for the first time with the Composer package of its bundle, with or
without `--strict` (table `plugin_key`, [Plugin key](../02-architecture/plugin-api.md#plugin-key)). The record stays
when the plugin is removed, so another package can never take over the key and with it the permissions of the old
plugin. A wrong record can only be corrected in the database. The plugin operations of ADR 057 run it with `--strict`
after the migrations (#2758).

## Read-only mode

Plugin operations start in the read-only maintenance mode: administrators can read the backend, but no change goes
through the web interface (`app:maintenance read-only`, Deployer `maintenance:read-only`). After the technical steps
passed, they switch to the normal maintenance mode (`app:maintenance on`), so administrators can finish their work.
Details: [deployment.md](deployment.md#maintenance-mode).
