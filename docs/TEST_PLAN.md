# Test plan — Phase 1 pending verification

**PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** The execution results in [PHASE_1_REPORT.md](PHASE_1_REPORT.md) are historical; they do not validate the current suite. Step 1 corrected documentation/examples; Step 2B changed the default test entry point; Step 2C removes automatic Composer provisioning/publication workflows. No tests or database operations were performed in these remediation steps.

## Current verification paths

| Path | Scope | Required gate |
| --- | --- | --- |
| Database-free `Default` suite | Unit/isolation and foundation/preview tests; explicitly excludes `tests/Feature/DatabaseConnectivityTest.php` | Authorized execution, reviewed environment handling, no real database credentials and approved artifact locations |
| Controlled `PostgreSQL` suite | Existing connectivity test checks connection name/driver, readiness and timezone; it does not prove instance identity or privileges | Dedicated instance evidence, restricted connectivity role, exact target assertions and explicit process opt-in |
| Future migration/integration harness | Controlled schema changes and disposable fixtures; not part of default or connectivity testing | Separate implementation/execution approval, disposable-target validation and separate migration/application-test credentials |

Connectivity requires `SHADE_ERP_RUN_DB_TESTS=1`, `SHADE_ERP_TEST_HOST=127.0.0.1`, an administrator-approved `SHADE_ERP_TEST_PORT` matching the configured non-5432 port, and `SHADE_ERP_TEST_USER=shade_erp_test`. Database/role names remain exactly `shade_erp_test`; `DB_URL` must be empty. See [LOCAL_SETUP.md](LOCAL_SETUP.md) for the full target requirements. Neither suite selection nor a database name proves isolation. A skip is not connectivity verification.

Dedicated infrastructure, listener mapping, ownership, effective role privileges and production exclusion remain unverified. The example port is intentionally unset; 55432 is a synthetic fixture value, not a selected real target. Never use the existing port-5432 instance for testing.

## Evidence and remaining work

### Configuration provenance increment — eight synthetic cases, not executed

- Four cases cover Default/connectivity classification and `alwaysUse()` registration before guard installation or immediately before configuration loading. Assertions require the expected rejection, zero configuration-callback invocations, no application boot callback, and preservation of the original shared callback reference. Each runs in a separate synthetic subprocess if execution is later authorized.
- Two cases mark configuration as cached in an earlier post-loading callback and require rejection at the project's subsequent validation boundary before application boot.
- Two positive controls permit ordinary source configuration for Default and synthetic source configuration for connectivity without obtaining a database connection. These controls do not establish file provenance or actual PostgreSQL readiness.

The fixtures bootstrap configuration only: they do not invoke the environment-file loader or register/connect a database service. Connectivity fixtures now inject a synthetic source snapshot instead of depending on inherited DB values. No fixture reads real environment files, supplies real credentials or runs an external database client. Synthetic port 55432 remains a fixture value, never an approved live endpoint. These tests have not run; PHP syntax and formatter validation also remain pending.

### Native PostgreSQL environment increment — source only, not executed

- Startup cases cover nine names (including lowercase and an unknown PG-prefixed name), native process and both superglobal sources. They require rejection before the synthetic reader, an unchanged repository and preserved injected values. Empty values are tested in superglobals; native empty-variable behavior needs platform-specific verification because Windows may remove empty variables.
- A synthetic reader that introduces `PGHOSTADDR` must be rejected after one read and before repository replacement.
- Nine managed cases introduce native `PGHOSTADDR`, `PGSERVICE` or `PGOPTIONS` after lazy connection/connector construction, then attempt a query, retained connector invocation or reconnect. Assertions require the exact rejection, preserved injected variable, and zero connector/callback/prepare/execute counts. The connector and PDO are synthetic doubles installed before their real implementations could be loaded.
- Positive connectivity fixtures now contain no PG-prefixed ambient variables; development DB_* contamination is still tested. Ordinary-test PGPASSWORD isolation coverage is retained. These cases do not run the real libpq library or prove filesystem/server isolation, and none have been executed.

### Connectivity environment increment — source only, not executed

- Synthetic-reader cases reject absent, empty, unreadable, oversized, malformed, duplicate, unknown, interpolated and invalid sources; every required key has a missing-key case. Assertions require one reader invocation, a sanitized unchained rejection and the unchanged previous repository. No real environment file is used.
- Four source-channel cases exercise inherited server/environment/native-process variables and all three together. They require the synthetic target, no environment-file selection, a synthetic application key, null logging, a reader-only repository and restoration. These prove neither filesystem ACLs nor absence of arbitrary native environment access.
- Four cache-override cases require rejection before the synthetic source reader is called. Snapshot/repository lifecycle coverage requires password-change rejection, repository-replacement rejection, idempotent restoration and rejection after restoration.
- Missing source-snapshot installation is rejected, and three synthetic reserved-word passwords must retain their literal string values through Laravel's environment conversion. These cases do not supply or inspect real credentials.
- Managed-connection cases additionally require zero connector, prepare, execute and callback counts after source-password mutation or repository replacement, including a retained lazy connection. The connector is replaced with a synthetic double before class loading; these cases cannot establish PostgreSQL behavior.
- Future separately authorized validation must include real-reader path/size/permission failure behavior in a disposable fixture workspace, plus full syntax and regression execution. No such validation is claimed here. Never use real development credentials or an unapproved database to exercise a negative case.

Step 2B replaces the cache-clearing Artisan test entry point with `tests/run-default.php`. It rejects all supplied script arguments before autoloading, selects the repository's absolute `phpunit.xml` and only the `Default` suite, and synchronizes PHP argument globals to that fixed selection. It does not modify the environment, enable connectivity, inject credentials or clear caches. PHPUnit may subsequently bootstrap Laravel for feature tests. Ordinary `Tests\TestCase` boot now uses an in-memory read-only Laravel environment repository, skips environment files and rejects missing/invalid PHPUnit sentinels and cached configuration. Native environment access and arbitrary subprocesses are not sandboxed.

Source inspection only was authorized for Step 2B. No launcher execution, PHP syntax check, formatter or tests have run. Future authorized validation must cover: zero-argument selection, rejection of every extra argument before autoloading (including suite/configuration/bootstrap overrides and positional paths), Windows paths containing spaces, exit-code propagation, and unchanged cache refusal. Do not exercise rejected options against a real database. A direct PHPUnit invocation outside this launcher is a separate workflow, not an alternate ordinary-test entry point.

- Existing regression source covers environment overrides, cache refusal, managed connection restrictions, events and lifecycle behavior; passing current runtime results are still required.
- Preserve all existing guard restrictions. Current source includes exact caller-probe allowlisting, schema/state restrictions, six macro API overrides and Default environment isolation. They were implemented before this documentation-only reconciliation, not by it. Step 3C/3D independent static PASS history is owner-supplied, not renewed runtime certification. Synthetic regression source cannot prove real role privileges or database isolation.
- The separate connectivity class now reads a required fixed test-only source and skips Laravel's normal environment-file loader. Missing/invalid source configuration must fail closed. Independent review, execution evidence, approved source permissions/preparation and infrastructure isolation remain prerequisites for live verification. Target assertions alone do not prove administrator approval. Exported PDO/PDOStatement handles, independent clients, arbitrary PHP and pre-guard effects remain outside the wrapper.
- Only `SELECT 1 AS ready` and `SHOW TIME ZONE` are approved caller probes. Fixed connector timezone/search-path initialization is separate. Actual server, login/effective role, ownership and privilege evidence is not supplied by the current connectivity assertions; do not add ad hoc identity SQL to bypass the allowlist.
- Review filesystem effects: compiled views, logs, runner artifacts and subprocess temporary files. Database-free tests are not guaranteed to leave files unchanged.
- The ordinary Composer test entry point no longer clears configuration. Step 2C removes `setup`, `post-root-package-install`, `post-create-project-cmd` and `post-update-cmd` without replacement. The fixed Step 2B `test` script, `dev`, `post-autoload-dump`, `pre-package-uninstall`, dependencies and autoload configuration remain unchanged.
- Step 2C verification is source inspection only: confirm the removed entries contain no replacement automatic provisioning/publication path and the retained script values are unchanged. Runtime validation remains separately authorized; do not execute setup, dependency updates, uninstall hooks or migrations merely to check these deletions.
- Preserved discovery/autoload hooks still clear compiled caches and rebuild manifests; uninstall hooks and development processes may bootstrap services or process jobs. Do not use these workflows to bypass test cache refusal or as automatic test preparation. See [explicit administrator operations](LOCAL_SETUP.md#explicit-administrator-operations--separate-approval-required).
- Approve execution stages separately: runtime prerequisites, database-free safety/foundation tests, proven-target connectivity, then controlled migration/integration verification. Stop dependent stages on failure or insufficient evidence.
- Acceptance requires current recorded results, not only source review. Historical migration results do not remove the need for separately authorized controlled migration verification.

## Future business test levels — not implemented

- **Unit:** exact decimal calculations, rounding, pricing/discount/tax order, stock quantity conservation, and period rules after those rules are approved.
- **Feature:** authenticated workflows, validation, authorization, scoping, approvals, posting, corrections, returns, exports, and failed operations.
- **Database/integration:** PostgreSQL constraints, transactions, concurrency, unique numbering, idempotent retries, balanced journals, and stock ledger consistency. Run these against PostgreSQL rather than assuming SQLite behavior.
- **Manual:** representative source documents, reports, screen flows, restore drill, and role-specific checks with sanitized data.

## Critical scenarios to derive from approved rules

1. A user cannot access or mutate a warehouse outside their approved scope, or export its data.
2. Posted financial records cannot be silently edited or deleted; approved correction links to the original.
3. A transfer's outgoing, in-transit, and incoming quantities reconcile under the approved workflow.
4. Simultaneous postings neither duplicate a document number nor create duplicate ledger effects.
5. A failed posting leaves no partial inventory, finance, or settlement effects.
6. Financial reports reconcile to approved posted source data and opening balances.

Test fixtures, expected values, rounding examples, permissions, and report totals require business decisions and representative documents. Do not create tests that simply mirror a guessed implementation.
