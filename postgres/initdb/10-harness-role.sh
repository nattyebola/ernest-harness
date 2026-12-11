#!/bin/sh
# The application's role: "harness", neither superuser nor able to create roles, owner
# of the "app" database and of everything in its "public" schema. CREATEDB for the test databases (tests/Isolation/
# TestDatabase.php: "app_test<token>", dropped and created again by the role itself). "app" (POSTGRES_USER) stays the
# superuser, for psql, pg_dump and the healthcheck only, through the container's socket.
#
# Run by the image on a new volume (/docker-entrypoint-initdb.d), and by hand on an existing one (docs/operations.md):
#   docker compose exec -T postgres /docker-entrypoint-initdb.d/10-harness-role.sh
# Safe to run again: the role is created once, its password set again from its file, only what "harness" does not own
# yet changes owner. Nothing is deleted.
set -eu

# A Compose secret (secrets/harness_database_password, created by bin/secrets).
password_file=/run/secrets/harness_database_password
[ -s "$password_file" ] || { echo "$password_file is missing: run bin/secrets, then docker compose up -d postgres" >&2; exit 1; }
# Through the environment, read by \getenv: an argument (-v password=…) would show in every process list.
HARNESS_DATABASE_PASSWORD=$(cat "$password_file")
export HARNESS_DATABASE_PASSWORD

psql -v ON_ERROR_STOP=1 --no-psqlrc --quiet --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<'SQL'
\getenv password HARNESS_DATABASE_PASSWORD
SELECT 'CREATE ROLE harness' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'harness') \gexec
ALTER ROLE harness LOGIN NOSUPERUSER NOCREATEROLE CREATEDB NOREPLICATION NOBYPASSRLS PASSWORD :'password';

-- The database and its test copies (dbname_suffix of config/packages/doctrine.yaml): their owner may drop them.
SELECT format('ALTER DATABASE %I OWNER TO harness', datname)
FROM pg_database
WHERE (datname = current_database() OR starts_with(datname, current_database() || '_test'))
  AND datdba <> 'harness'::regrole
\gexec

-- Every object of the schema. Skipped: what follows its owner by itself (a sequence of a serial or identity column
-- follows its table, an index or a trigger too), and the members of an extension (unaccent), which stay its owner's.
-- The schema "public" belongs to pg_database_owner, so to "harness" now.
WITH outside_extensions AS (
    SELECT objid FROM pg_depend WHERE deptype = 'e'
)
SELECT format('ALTER %s %s OWNER TO harness',
        CASE c.relkind WHEN 'v' THEN 'VIEW' WHEN 'm' THEN 'MATERIALIZED VIEW' WHEN 'S' THEN 'SEQUENCE' ELSE 'TABLE' END,
        c.oid::regclass)
FROM pg_class c
WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'v', 'm', 'S')
  AND c.relowner <> 'harness'::regrole
  AND c.oid NOT IN (SELECT objid FROM outside_extensions)
  AND NOT EXISTS (SELECT FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype IN ('a', 'i'))
UNION ALL
SELECT format('ALTER ROUTINE %s OWNER TO harness', p.oid::regprocedure)
FROM pg_proc p
WHERE p.pronamespace = 'public'::regnamespace AND p.proowner <> 'harness'::regrole
  AND p.oid NOT IN (SELECT objid FROM outside_extensions)
UNION ALL
SELECT format('ALTER TEXT SEARCH CONFIGURATION %s OWNER TO harness', t.oid::regconfig)
FROM pg_ts_config t
WHERE t.cfgnamespace = 'public'::regnamespace AND t.cfgowner <> 'harness'::regrole
  AND t.oid NOT IN (SELECT objid FROM outside_extensions)
UNION ALL
SELECT format('ALTER TEXT SEARCH DICTIONARY %s OWNER TO harness', t.oid::regdictionary)
FROM pg_ts_dict t
WHERE t.dictnamespace = 'public'::regnamespace AND t.dictowner <> 'harness'::regrole
  AND t.oid NOT IN (SELECT objid FROM outside_extensions)
UNION ALL
SELECT format('ALTER %s %s OWNER TO harness', CASE t.typtype WHEN 'd' THEN 'DOMAIN' ELSE 'TYPE' END, t.oid::regtype)
FROM pg_type t
WHERE t.typnamespace = 'public'::regnamespace AND t.typtype IN ('d', 'e', 'r')
  AND t.typowner <> 'harness'::regrole
  AND t.oid NOT IN (SELECT objid FROM outside_extensions)
\gexec
SQL
