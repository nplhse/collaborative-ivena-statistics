-- Read-only role for the export connection of data extract requests (ADR 045), like the hosting's `_ro` user. Runs as
-- the database owner, on a fresh volume through docker-entrypoint-initdb.d and on an existing one with
-- `make db-readonly-role`; running it twice changes nothing. It only creates the role and lets it connect: which columns
-- it may read sets `bin/console app:research:grant-export-access` from the allowlist (#1636, ADR 049), which
-- `make db-readonly-role` runs afterwards. It also removes the blanket read access that earlier versions of this script
-- granted.
-- Local development only: the password is the same placeholder as the one of the application user.
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'app_ro') THEN
        CREATE ROLE app_ro LOGIN PASSWORD 'password';
    END IF;
    EXECUTE format('GRANT CONNECT ON DATABASE %I TO app_ro', current_database());
END
$$;
