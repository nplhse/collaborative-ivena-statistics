# ADR 049: Column privileges for the export role

**Status:** accepted

## Context

Data extract requests run administrator-written SQL on a second connection with the hosting's read-only user
([ADR 045](045-data-extract-requests.md)). Until v0.4 only software limited what a query could read: the `EXPLAIN`
check against `ExportAllowlist`. It is a plausibility check, and two gaps in it were already found (#1690, #1692).
ADR 045 accepted the residual risk that the read-only user might read the whole database.

A read-only check on Uberspace 8 (#1636) showed:

- the `_ro` user reads nothing in `public` today: no table privileges, no default privileges. Exports could not run;
- the application user has no superuser, `CREATEROLE` or `CREATEDB` rights, but owns the database, the schema
  `public` and every table except PostGIS' `spatial_ref_sys`. As owner it may grant privileges on them.

## Decision

1. The database limits the export role with **column privileges** on the existing tables:
   `GRANT USAGE ON SCHEMA public` and `GRANT SELECT (<columns>) ON <table>` for the allowlisted tables, without the
   blocked columns. Everything else stays closed; a query touching it fails with "permission denied", even in a filter.
2. `ExportAllowlist` stays the single source. `app:research:grant-export-access` derives the statements from it and from
   the actual columns, revokes every privilege of the role on the tables the application user owns and grants again.
   It is idempotent. Deployer runs it after the migrations; the role is the user of `RESEARCH_DATABASE_URL`, so no new
   variable or role is needed.
3. A connection that can read more than the allowlist counts as `unrestricted`. Checks, dry runs and exports refuse it,
   like a writable one, and Application Health reports it.
4. The `EXPLAIN` check stays as the second line of defence and remains the only one for rules privileges cannot
   express: hospital IDs only for joins and counts, the reserved column `_hospital_ids`, denied functions.

## Alternatives considered

- **Export views in a schema `export`** with only the allowed columns, the role granted on the views only. Same
  protection, no duplicated data, but every query has to name `export.*`, and about 16 views need maintaining in
  migrations with each schema change. Column privileges give the same limit on the tables themselves.
- **A separate extract database filled before each run:** duplicates data and needs a second database user, which the
  hosting does not offer without support.
- **Queries as files in the repository, executed after deployment:** safe, but every extract would need a release.

## Consequences

- Exports in production work only after the command ran; the deploy does it. A restore drops privileges
  (`pg_restore --no-acl`), so the command runs again after a restore.
- New columns from migrations stay closed until the allowlist names their table; new allowlist entries apply with the
  next deploy.
- `SELECT *` no longer works for export queries; it was never intended for them.
- Locally `app_ro` no longer reads every table; `make db-readonly-role` runs the command.
