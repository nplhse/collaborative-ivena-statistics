# Setup

## Requirements

- PHP `>=8.5.14` with these extensions, which `composer install` checks:
  `ctype`, `dom`, `filter`, `iconv`, `intl`, `libxml`, `mbstring`, `pdo_pgsql`.
  `mbstring` may also come from `symfony/polyfill-mbstring`, which is installed. `intl` has no complete polyfill:
  dates and numbers are formatted for the German locale, which the Symfony polyfill does not support.
- Optional PHP extensions, needed only by single features (listed under `suggest` in `composer.json`; the application
  installs and runs without them):
  - `sodium`: two-factor authentication (TOTP); without it the feature is not offered, Application Health reports
    `missing_sodium` when `APP_TWO_FACTOR_KEY` is set, and accounts that already use it can sign in only with a backup
    code
  - `zlib`: verifying and restoring backups (`app:backup:*`) fails with a message that names the extension; data
    extract packages are then plain `.tar` files instead of `.tar.gz`
  - `phar`: packaging data extracts; without it the application writes the archive itself
  Check an installation with `composer check-platform-reqs`.
- PostgreSQL `>=18`
- Composer
- Node.js `>=22.13` and npm (only for the JavaScript tests and checks)
- Symfony CLI (recommended for development)
- Optional Docker/Compose

## Install

`APP_ENV` in `.env.local` decides what the installation becomes. The steps are the same for all three.

| | Production | Development | Demo |
|---|---|---|---|
| 1. Get the code | `APP_ENV=prod composer create-project --no-dev --stability=beta nplhse/collaborative-ivena-statistics` | `composer create-project --stability=beta nplhse/collaborative-ivena-statistics` | as for development |
| 2. `APP_ENV` in `.env.local` | `prod` | `dev` | `demo` |
| 3. Set up | `composer setup-instance` | `composer setup-dev` | `composer setup-demo` |
| 4. First user | `php bin/console app:user:create` | users of the sample data | users of the sample data |

### 1. Get the code

- **Production:** `APP_ENV=prod` in front of the command is required. Without it Composer runs the application in `dev`
  after the installation, and `dev` needs packages that `--no-dev` leaves out (`Class "…DebugBundle" not found`).
- **Contributing:** clone the repository and run `composer install` in it. A project created with Composer has no Git
  history and does not contain the tests of the ED visit plugin, so the test suites do not start there.

### 2. Configure

```bash
cp .env.example .env.local
php -r "echo bin2hex(random_bytes(16)), PHP_EOL;"   # a value for APP_SECRET
```

Set at least `APP_ENV`, `APP_SECRET` and `DATABASE_URL` in `.env.local`. Two environments do not take the database from
`.env.local`:

| Environment | Default database | Set another one in |
|---|---|---|
| `demo` | `app_demo` from `.env.demo` | `.env.demo.local`; the name must end in `_demo` |
| `test` | the server and user of `DATABASE_URL` in `.env`, name with `_test` added | `.env.test.local` |

So with another database user or password than the one in `.env`, a development environment also needs
`.env.test.local` with the same `DATABASE_URL`.

All variables: [../06-reference/configuration.md](../06-reference/configuration.md)

With Docker, `make start` starts PostgreSQL and Mailpit.

### 3. Set up

| Command | Runs with | Effect |
|---|---|---|
| `composer setup-instance` | every environment | Clears the cache, creates the database if it is missing, runs the migrations and compiles the assets. Never drops data |
| `composer setup-dev` | `dev` | Creates and migrates the database, loads the sample data, compiles the assets, then recreates the test database |
| `composer setup-demo` | `demo` | Creates and migrates the database, loads the sample data and compiles the assets |

`setup-dev` and `setup-demo` replace everything in the database, including the users. They ask first if the database
already holds an installation, and stop without a change when nobody can answer. In `dev` they refuse a database with real
imports, for example a copy of production ([protection](../03-development/fixtures.md#protection-of-existing-data)). The word "demo" stands for the
[demo environment](../05-operations/demo-environment.md) with its banner and its own database, not for the sample data.

If only the last step of `setup-dev` fails, the application is usable and the test database is missing: set
`.env.test.local` and run `composer setup-test-env`.

### 4. First user

An empty instance has no user. Create the first administrator with `php bin/console app:user:create`. Check the
configuration of a production instance with `php bin/console app:check:environment`. The web server, HTTPS and the worker
are described in [../05-operations/deployment.md](../05-operations/deployment.md).

The sample data brings its own users: [../03-development/fixtures.md](../03-development/fixtures.md).

### Only for contributors

`make node_modules` installs the npm packages for the JavaScript tests and checks.

### Make targets

| Target | Use when |
|--------|----------|
| `upgrade-dev` | Pull/update: keep existing dev DB, recreate test DB (incl. test cache clear), migrate, refresh assets (importmap, bundle assets in `public/bundles/`, asset map), `make node_modules` |
| `upgrade-prod` | Same as upgrade-dev with prod env and `--no-dev`; ends with `app:plugin:status --strict` |
| `purge` | Asks first and refuses real imports; then remove assets, uploads, `var/imports`, logs, cache; drop and recreate the DB; no fixtures |
| `reset` | Like `purge`, then load fixtures; asks once |
| `warmup` | Recompile assets and warm cache only (no DB changes) |
| `node_modules` | Install npm dev dependencies from `package-lock.json` (ESLint, Prettier) |
| `lint-js` | Check JavaScript formatting (Prettier) and ESLint rules |
| `fix-js` | Auto-fix JavaScript formatting and fixable ESLint issues |

## Start the application

With Symfony CLI:

```bash
symfony serve -d
```

## Prepare the database manually (optional)

```bash
make purge                  # drops the database and creates it again, empty; also deletes uploads and imports; asks first
composer load-fixtures      # replaces the content of the database with the sample data; asks first
composer setup-test-env     # clears the test cache and recreates the test database
```

## Quick smoke test

```bash
make test
make check
```

`make check` runs every check without tests and changes no code. `make fix` applies the automatic fixes (PHP, Twig, JavaScript); review its diff before committing.

If both pass, the local development environment is ready.

Fixture details: [../03-development/fixtures.md](../03-development/fixtures.md)
