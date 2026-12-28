-- REVIEW SOURCE ONLY. Not registered in Composer, PHPUnit or application startup.
-- Requires separate administrator execution approval and fresh OS service/PID,
-- listener, data-directory, firewall and forwarding checks before connecting.
-- Invoke only through a reviewed psql -X wrapper with secure admin authentication.
-- This script creates CLOSED resources: all roles NOLOGIN, database connections off.
-- No passwords, HBA edits, existing-role changes, migrations, seeders or app grants.
-- CREATE DATABASE is not transactional. On ANY failure stop, retain evidence,
-- and inventory partial resources; never rerun, drop or repair automatically.
-- Matching the constants below does not itself establish execution authorization.

\set ON_ERROR_STOP on
\set ECHO none
\pset pager off

BEGIN;

DO $preflight$
BEGIN
    IF current_database() <> 'postgres'
       OR session_user <> 'shade_erp_test_admin'
       OR current_user <> 'shade_erp_test_admin'
       OR inet_server_addr() IS DISTINCT FROM '127.0.0.1'::inet
       OR inet_server_port() IS DISTINCT FROM 55432
       OR current_setting('server_version_num')::integer NOT BETWEEN 160000 AND 169999
       OR lower(replace(current_setting('data_directory'), chr(92), '/')) <> 'c:/shadeerp-test/pg16/data'
       OR (SELECT system_identifier::text FROM pg_catalog.pg_control_system()) <> '7712020310798925116'
    THEN
        RAISE EXCEPTION 'Integration provisioning target rejected';
    END IF;

    IF EXISTS (
        SELECT 1 FROM pg_catalog.pg_roles
        WHERE rolname IN ('shade_erp_integration_owner', 'shade_erp_integration_migrator', 'shade_erp_integration_app')
    ) OR EXISTS (
        SELECT 1 FROM pg_catalog.pg_database WHERE datname = 'shade_erp_integration_test'
    ) THEN
        RAISE EXCEPTION 'Integration resources already exist; inventory required, do not rerun';
    END IF;
END;
$preflight$;

CREATE ROLE shade_erp_integration_owner
    NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT;
CREATE ROLE shade_erp_integration_migrator
    NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT 1;
CREATE ROLE shade_erp_integration_app
    NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT 2;

-- PostgreSQL 16 membership flags are distinct; only the migrator may SET ROLE.
GRANT shade_erp_integration_owner TO shade_erp_integration_migrator WITH ADMIN FALSE;
GRANT shade_erp_integration_owner TO shade_erp_integration_migrator WITH INHERIT FALSE;
GRANT shade_erp_integration_owner TO shade_erp_integration_migrator WITH SET TRUE;

COMMIT;

CREATE DATABASE shade_erp_integration_test
    WITH OWNER shade_erp_integration_owner
         TEMPLATE template0
         ENCODING 'UTF8'
         LOCALE_PROVIDER libc
         LC_COLLATE 'C'
         LC_CTYPE 'C'
         TABLESPACE pg_default
         ALLOW_CONNECTIONS false
         IS_TEMPLATE false;

BEGIN;

REVOKE ALL ON DATABASE shade_erp_integration_test FROM PUBLIC;
REVOKE ALL ON DATABASE shade_erp_integration_test
    FROM shade_erp_integration_migrator, shade_erp_integration_app;

-- These defaults are not privilege boundaries. No login or connection is enabled.
ALTER ROLE shade_erp_integration_migrator IN DATABASE shade_erp_integration_test SET search_path TO public;
ALTER ROLE shade_erp_integration_migrator IN DATABASE shade_erp_integration_test SET timezone TO 'Asia/Dhaka';
ALTER ROLE shade_erp_integration_migrator IN DATABASE shade_erp_integration_test SET statement_timeout TO '60s';
ALTER ROLE shade_erp_integration_migrator IN DATABASE shade_erp_integration_test SET lock_timeout TO '5s';
ALTER ROLE shade_erp_integration_migrator IN DATABASE shade_erp_integration_test SET idle_in_transaction_session_timeout TO '60s';
ALTER ROLE shade_erp_integration_app IN DATABASE shade_erp_integration_test SET default_transaction_read_only TO on;
ALTER ROLE shade_erp_integration_app IN DATABASE shade_erp_integration_test SET search_path TO public;
ALTER ROLE shade_erp_integration_app IN DATABASE shade_erp_integration_test SET timezone TO 'Asia/Dhaka';

DO $audit$
DECLARE
    owner_id oid;
    migrator_id oid;
    app_id oid;
BEGIN
    SELECT oid INTO STRICT owner_id FROM pg_catalog.pg_roles WHERE rolname = 'shade_erp_integration_owner';
    SELECT oid INTO STRICT migrator_id FROM pg_catalog.pg_roles WHERE rolname = 'shade_erp_integration_migrator';
    SELECT oid INTO STRICT app_id FROM pg_catalog.pg_roles WHERE rolname = 'shade_erp_integration_app';

    IF EXISTS (
        SELECT 1 FROM pg_catalog.pg_roles WHERE oid IN (owner_id, migrator_id, app_id)
        AND (rolcanlogin OR rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls OR rolinherit)
    ) THEN
        RAISE EXCEPTION 'Integration role attributes rejected';
    END IF;

    IF (SELECT count(*) FROM pg_catalog.pg_auth_members
        WHERE member IN (owner_id, migrator_id, app_id) OR roleid IN (owner_id, migrator_id, app_id)) <> 1
       OR NOT EXISTS (
           SELECT 1 FROM pg_catalog.pg_auth_members
           WHERE roleid = owner_id AND member = migrator_id
             AND NOT admin_option AND NOT inherit_option AND set_option
       ) THEN
        RAISE EXCEPTION 'Integration role memberships rejected';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_catalog.pg_database d
        JOIN pg_catalog.pg_tablespace t ON t.oid = d.dattablespace
        WHERE d.datname = 'shade_erp_integration_test' AND d.datdba = owner_id
          AND NOT d.datallowconn AND NOT d.datistemplate
          AND pg_encoding_to_char(d.encoding) = 'UTF8'
          AND d.datcollate = 'C' AND d.datctype = 'C' AND t.spcname = 'pg_default'
    ) THEN
        RAISE EXCEPTION 'Integration database attributes rejected';
    END IF;

    IF EXISTS (
        SELECT 1 FROM pg_catalog.pg_database d, LATERAL aclexplode(d.datacl) a
        WHERE d.datname = 'shade_erp_integration_test' AND a.grantee = 0
    ) OR has_database_privilege(app_id, 'shade_erp_integration_test', 'CONNECT')
       OR has_database_privilege(app_id, 'shade_erp_integration_test', 'CREATE')
       OR has_database_privilege(app_id, 'shade_erp_integration_test', 'TEMP')
       OR has_database_privilege(migrator_id, 'shade_erp_integration_test', 'CONNECT')
       OR has_database_privilege(migrator_id, 'shade_erp_integration_test', 'CREATE')
       OR has_database_privilege(migrator_id, 'shade_erp_integration_test', 'TEMP')
    THEN
        RAISE EXCEPTION 'Unexpected integration database privileges';
    END IF;
END;
$audit$;

COMMIT;

\echo 'Closed integration resources prepared. No login, application connection or migration enabled.'
-- NEXT SEPARATE STAGE: inspect cross-database privileges; review exact admin HBA;
-- enable only approved administrative access; harden new database schema/catalog
-- privileges and owner default privileges; audit role memberships/SET ROLE paths.
-- Only then separately authorize credentials, migrator CONNECT/LOGIN and launcher.
-- App DML/sequence privileges remain table-specific and require their own review.
