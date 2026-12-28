# Local development setup — Windows with Laragon

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** The application foundation exists; Inventory and Warehouse Management requires later approval. Step 1 corrected documentation and the testing example; Step 2B changed only the ordinary test entry point; Step 2C removes automatic Composer provisioning/publication workflows. These source changes do not verify or authorize execution of application setup, tests, database connections, migrations or infrastructure changes.

## Current administrator handoff — 2026-11-19

**Update, 2026-11-25:** The owner separately approved a four-path PHP readability comparison and the two TradeOrderPresentationTest tests outside the restricted runner through supported execution approval. Autoload readability was false inside and true outside that runner. The two tests completed successfully: PHP 8.3.33 / PHPUnit 12.5.40, 2 tests, 61 assertions, exit 0. Existing environment/database guards remained enabled. This is narrowly scoped Order-preview rendering evidence, not a repair of the restricted runner or approval to run other tests outside it. OpeningStockPresentationTest has not been re-run under that separate execution scope. No ACL/vendor changes or database operations occurred. The PostgreSQL infrastructure gates below remain open.

This section is an evidence request and proposed execution order, not provisioning approval. Keep the existing port-5432 installation untouched. No test port, new service identity or storage path is currently approved. The previously reported 55432 listener absence is historical and does not reserve or approve that port.

### 1. Restore the approved rendering-test execution path

The approved file is tests/Feature/OpeningStockPresentationTest.php (four rendering/route-declaration tests). On 2026-11-19 the managed runner again exited 1 before tests because PHPUnit's is_readable check rejected vendor/autoload.php. The file exists and ordinary reads work. Read-only ACL and PHP configuration inspection did not establish the root cause. Do not remove the PHPUnit check, modify vendor code, weaken test guards, delete configuration caches, change ACLs broadly or change runtime versions to conceal the problem.

An authorized administrator should compare execution in the intended native Windows user context against the managed runner, recording the exact PHP binary/version, working directory, process identity, bootstrap readability result and any access-denied evidence. Do not include environment-variable dumps, phpinfo output, credentials or environment-file contents. If the same approved test works in the native context, preserve that result as native-context evidence only; it does not prove the managed runner is repaired. Any access-control or application-setting change needs a specific reviewed remedy before execution.

The already approved narrow command, from the project directory, is:

```powershell
$env:PAO_DISABLE='1'
$env:SHADE_ERP_RUN_DB_TESTS='0'
& 'C:/laragon/bin/php/php-8.3.33-Win32-vs16-x64/php.exe' -d 'auto_prepend_file=' -d 'auto_append_file=' 'vendor/phpunit/phpunit/phpunit' --configuration phpunit.xml --no-extensions --no-coverage --do-not-cache-result --colors=never tests/Feature/OpeningStockPresentationTest.php
```

This command permits the controlled Laravel test bootstrap and Blade/cache/temp artifacts, not database access or a web server. Preserve configuration-cache refusal. Return the exit code, test/assertion counts and sanitized failures/skips. All four tests must actually execute for complete rendering evidence; an asset-test skip is not verification. Browser JavaScript behavior and protected HTTP authorization remain separate checks.

### 2. Supply an administrator-approved instance design

| Decision/evidence | Required administrator response | Current status |
| --- | --- | --- |
| Storage | Proposed absolute test data directory; confirmation of separate WAL/tablespace storage; resolved links/junctions; filesystem ACL design and confirmation no production storage is reused | UNKNOWN / not approved |
| Service | Proposed unique Windows service name, installed PostgreSQL binary/version and dedicated service identity; reviewed minimal filesystem/service permissions | UNKNOWN / not approved |
| Endpoint | Proposed loopback address and non-5432 port; fresh listener PID mapping, excluded/reserved port ranges and conflict checks | UNKNOWN / not approved; 55432 is only a candidate |
| Network | Firewall, PortProxy/NAT and other forwarding review; evidence the proposed endpoint does not forward to the existing server | UNKNOWN |
| Configuration | Reviewed future listen_addresses/port/data_directory settings, configuration includes/overrides and first-match authentication rules, without secrets | UNKNOWN |
| Ownership | Named administrator accountable for provisioning, credential storage, privilege verification and cleanup | Not supplied |
| Recovery | Exact disposable resources eligible for cleanup; safeguards excluding the existing cluster; recovery procedure for any unexpected failure | Not approved |

The managed service/listener inspection failed with CIM access denied on 2026-11-19. This is not evidence that a service or listener is absent. A different port alone never proves a separate cluster. Binaries may be shared only under a reviewed design that keeps cluster storage and server/service identity separate; duplication of binaries is not the isolation criterion.

### 3. Approve provisioning separately, then verify the resulting instance

After the design table is completed and reviewed, request a separate execution authorization identifying the exact directories, service name/account, port, authentication/ACL/firewall changes and cleanup scope. Only then may an administrator initialize a new cluster and provision the test database. Installation, service creation/start, database connections, SQL and role changes are not authorized by this handoff.

Before the first approved connectivity run, map the actual service executable and data directory to its server process and listener. Review effective configuration and overrides. Recheck that no production data, credentials, storage or forwarding is present. Proposed values must not be reported as actual evidence. Evidence that requires a server connection or SQL must wait for its own explicitly authorized administrator verification stage.

Keep the restricted connectivity login shade_erp_test separate from the non-login owner and controlled provisioning/migration identity. Supply sanitized evidence of non-ownership, no write/DDL/schema-creation rights, no superuser/CREATEDB/CREATEROLE/REPLICATION/BYPASSRLS rights, no privileged inherited memberships or SET ROLE path, and reviewed PUBLIC privileges/database access. Report unresolved privileges as UNKNOWN. No role name or database name establishes these facts. Connectivity probes and fixed connector initialization remain separate from future migration/integration operations; do not broaden the existing SQL guard.

### 4. Completion gates

1. Rendering test evidence is recorded with execution context and artifact effects.
2. Administrator design and separate provisioning authorization are recorded.
3. Actual storage/process/listener/network isolation and effective role restrictions are verified under the appropriate authorization.
4. Restricted connectivity verification receives explicit approval and exact target configuration; no production fallback.
5. A separate disposable migration/integration harness and reviewed migrations receive approval before persistence tests.
6. Authentication/MFA, master-data persistence and inventory concurrency tests precede live business use. Costing/cutover and Accounting/Purchase/Sales decisions remain business-owner gates, not infrastructure defaults.

Until these gates are met, Phase 1 remains PENDING VERIFICATION — NOT PASSED OR ACCEPTED. The frontend preview build and synthetic unit results do not replace them.

## General prerequisites

- PHP **8.3 or a verified compatible version** for CLI and web runtime; required extensions include `pdo_pgsql`/`pgsql` for approved PostgreSQL verification. Historical PHP 8.3.33 observations do not establish current runtime readiness.
- Compatible Composer, Node/npm and installed dependencies. Earlier installation/build results are historical; see [DEPLOYMENT.md](DEPLOYMENT.md).
- Separate authorization for dependency installation, environment preparation, key creation, builds, application startup and migrations. These actions can change files or application/database state.
- Administrator evidence of dedicated test infrastructure before any connectivity verification: separate cluster/data directory and process, direct listener mapping, disposable data, database ownership, effective role privileges and production exclusion. This evidence is currently **unverified**.

## Application setup is separate from verification

Preserve existing environment files and application keys. Create an environment file only when explicitly authorized and absent; generate a key only for a confirmed new environment with an empty key. Keep secrets out of source control, command history and chat. The testing example is not a replacement for the application's development configuration.

Do not use a combined setup/migration/test sequence on this existing installation. Serve only `public/` when application startup is separately approved. Preview routes contain no business workflows, but normal session/cache configuration may still require services; database-free feature-test overrides do not prove the live web application is database-free.

## Three separate test responsibilities

| Workflow | Current source behavior | Execution gate |
| --- | --- | --- |
| Database-free unit and foundation tests | PHPUnit's `Default` suite includes unit/feature tests and excludes `DatabaseConnectivityTest.php`. Ordinary tests using the project base class deny managed database access. | Separate execution approval, reviewed environment/bootstrap and permitted artifact destinations; do not supply real database credentials. |
| Controlled PostgreSQL connectivity verification | The separate `PostgreSQL` suite contains `DatabaseConnectivityTest.php`. It currently checks driver/name, readiness and session timezone. | Administrator-approved isolated instance and restricted role, explicit process opt-in, matching target assertions, and separate live-execution approval. |
| Future migrations and database integration tests | Not provided by the connectivity workflow; the current guard forbids transactions. | Separately approved disposable-target harness and provisioning/migration credentials, with controlled cleanup. Do not relax the connectivity guard to reuse it. |

Database-free does not mean filesystem-write-free: tests can create compiled views, logs, runner artifacts and subprocess temporary files. Ordinary tests using `Tests\TestCase` now install `DefaultTestEnvironment` before application creation and replace Laravel's environment loader. They do not load `.env` or `.env.testing`; missing testing files do not cause development-file fallback on this path. This is source-confirmed behavior, not an executed result or a global PHP/process sandbox.

The Default profile requires PHPUnit's explicit testing environment, PostgreSQL driver/test database and empty URL sentinels; missing/invalid sentinels, a replacement environment repository or cached configuration fail closed. The read-only in-memory Laravel environment repository supplies blank database host/port/user/password and synthetic application settings. Parent process variables are not globally erased: arbitrary PHP using native environment APIs, independent clients and subprocesses remains outside this boundary. `.env.testing.example` is for future controlled connectivity preparation, not a prerequisite for ordinary tests.

## Ordinary Composer test entry point — Step 2B

The ordinary `composer test` entry point now invokes `tests/run-default.php` through Composer's `@php` handling. The launcher accepts no script arguments: any extra argument, including filters, suite/configuration/bootstrap overrides, positional test paths, parallel options or migration options, exits with status 2 before Composer autoloading or PHPUnit execution. Composer's own options are handled by Composer; the launcher rejects all arguments delivered to it. Arguments are not silently discarded.

The launcher selects the project directory and calls the installed PHPUnit `TextUI\Application::run` with a fixed absolute `phpunit.xml` path and `--testsuite Default`. PHP argument globals are set to the same fixed list so framework argument readers cannot see user-supplied options. It does not invoke Artisan, clear any cache, prepare dependencies, migrate, or set environment variables, credentials or integration opt-in. Existing suite definitions and database guards are unchanged. The PHPUnit entry API is internal and must be rechecked on dependency upgrades.

Windows uses Composer's PHP executable handling; the launcher uses PHP paths and an argument array rather than a shell-built PHPUnit command. Current runtime and syntax results remain unverified. It removes the outer Artisan bootstrap, not the Laravel bootstrap performed by feature tests. Default environment isolation is implemented separately in `Tests\TestCase`; integration environment provenance, native inherited settings, Composer plugins, raw PDO limitations and test artifact writes are not solved by the launcher. Cached configuration must still be rejected by the existing test guard, not deleted to make tests run. Separate execution approval is still required.

## Connectivity target and explicit opt-in

`.env.testing.example` deliberately leaves `DB_PORT` empty. Do not replace it with 5432 or assume that 55432 is available: 5432 is forbidden, and 55432 is a synthetic value used by database-free regression tests. An administrator must approve an available non-5432 port and prove its effective mapping to a dedicated test instance before actual configuration is prepared.

The existing guard requires these exact values; do not weaken it to accommodate an unsuitable server:

| Configuration | Required value |
| --- | --- |
| `APP_ENV` | `testing` |
| `DB_CONNECTION` | `pgsql` |
| `DB_URL` | Empty |
| `DB_HOST` | `127.0.0.1` |
| `DB_PORT` | Approved port, 1–65535, excluding 5432; no leading zeroes or whitespace |
| `DB_DATABASE` | `shade_erp_test` |
| `DB_USERNAME` | `shade_erp_test` |
| `DB_PASSWORD` | Nonempty test-only credential in the separately prepared, protected project `.env.testing`; never use an inherited development credential |
| `DB_TIMEZONE` / `DB_SSLMODE` | `Asia/Dhaka` / `prefer`, matching the current strict guard |

Additionally, the approved process must explicitly receive:

| Process variable | Required value |
| --- | --- |
| `SHADE_ERP_RUN_DB_TESTS` | Exactly `1`, only for that approved connectivity run |
| `SHADE_ERP_TEST_HOST` | Exactly `127.0.0.1` |
| `SHADE_ERP_TEST_PORT` | Approved decimal port string matching `DB_PORT` |
| `SHADE_ERP_TEST_USER` | Exactly `shade_erp_test`, matching `DB_USERNAME` |

These are process assertions, not proof of infrastructure safety. Do not enable opt-in globally or assume copying an environment file enables it. Selecting the PostgreSQL suite is separate from opting in; a skipped connectivity test is not a passed connectivity verification. The default suite does not run it even when opt-in is inherited.

PHPUnit forces server/environment values for the testing environment, database name/driver and empty URL. Cached Laravel configuration is rejected; do not clear it automatically to get past the guard. Resolve an unexpected cache through a separately reviewed preparation step.

**Connectivity environment boundary — source implemented, runtime pending:** `DatabaseConnectivityTest::createApplication()` now requires explicit opt-in and matching process target assertions before constructing `ConnectivityTestEnvironment`. Its production entry reads only the fixed project `.env.testing`, rejects missing/unreadable files, symlinks or a different resolved path, and limits source content to 64 KiB. It parses literal values without loading dotenv adapters or expanding variables. `APP_ENV` and all database keys shown in the example are mandatory, including an explicitly empty `DB_URL`; duplicate/unknown keys, interpolation, control characters, missing credentials, blank ports and target mismatches fail closed. Optional application/service keys must match the example exactly. `APP_KEY` remains blank in the file; the harness supplies a synthetic in-memory key.

The harness replaces Laravel's normal environment-file bootstrapper in both lanes, so the managed connectivity boot does not select development `.env` when the testing file is absent. A reader-only Laravel environment repository contains the validated source values and fixed synthetic service settings; ambient database variables are not fallback inputs. Loaded connection configuration, including the password, must match the snapshot on guarded access. Repository replacement, alternate configuration callbacks and cached configuration remain rejected. Cleanup restores the previous repository. Native `getenv()`, superglobals, independent clients and arbitrary PHP are not sandboxed or globally erased.

This is source implementation only. No real environment file has been inspected or created, and no PHP/test/database execution validates it. File ownership/ACLs, hard links, replacement races, source approval and infrastructure identity remain external approval gates; a matching file and process assertion do not prove administrator approval. Before preparation or execution, independently approve those controls and the isolated target. Do not populate `.env.testing` or run connectivity merely because this reader exists.

The template uses only supported settings, leaves `APP_KEY`, `DB_PORT` and `DB_PASSWORD` blank, and adds array session/cache/mail, synchronous queue and null logging defaults. These reduce implicit service requirements but do not prevent arbitrary jobs or code from causing side effects. A quoted `"null"` selects the configured null log channel. No real environment file is created, and copying the example is not execution approval.

### Native PostgreSQL environment boundary — source implemented, not executed

The connectivity environment rejects any variable name beginning with `PG`, case-insensitively, in the native process environment, `$_SERVER` or `$_ENV`. Presence is rejected even for an empty value; unrelated PG-prefixed names are deliberately rejected too. This includes `PGHOSTADDR`, `PGSERVICE`, `PGSERVICEFILE`, `PGOPTIONS`, password, TLS and other libpq settings. Laravel's reader-only environment repository alone cannot contain native libpq settings. Checks run before source reading, after source validation and at each environment/connection authorization check, including the guarded connector immediately before Laravel's connector is invoked.

The guard does not clear or rewrite variables, print their names/values, approve a target, or alter ordinary application behavior. Prepare an independently reviewed clean connectivity process rather than bypassing a rejection. Native variables changing between a check and native execution, arbitrary PHP/FFI, independent clients, OS authentication/profile files and retained handles remain outside a complete sandbox guarantee. Review client-library version/default files, authentication and process containment separately. No live variables or credential files were inspected for this implementation; no runtime verification occurred.

## Role and instance evidence still required

The connectivity role must not own the database/schema or inherit provisioning authority. Its effective privileges, including memberships and public grants, must be reviewed. Future migration/provisioning uses a separate role and credentials. A test-like database name, password, loopback address or non-default port does not establish isolation. Require administrator evidence that the target contains no valuable data and test credentials cannot access production. Do not probe the port-5432 instance to establish this.

The guarded connection permits only the exact caller-issued probes `SELECT 1 AS ready` and `SHOW TIME ZONE`, with empty bindings and the allowed read/fetch path. It rejects write APIs, transactions, schema builder/state access and macro dispatch/registration, and restricts callbacks/events and managed reconnection. This is not general read-only SQL permission. The unchanged PostgreSQL connector separately issues fixed initialization statements `set time zone 'Asia/Dhaka'` and `set search_path to "public"`; strict configuration validation fixes these values and rejects unsupported initialization keys. The two-probe policy does not cover the entire connection lifecycle.

Retained raw PDO/PDOStatement handles cannot be revoked by clearing opt-in or disconnecting the wrapper; direct SQL/session/transaction operations through them remain outside wrapper checks. Reflection, arbitrary PHP, independently constructed clients and external processes are not sandboxed. Infrastructure isolation and effective role restrictions remain necessary. See [SECURITY.md](SECURITY.md).

## Composer lifecycle boundaries — Step 2C

This is an existing project, not an installation template. The `setup`, `post-root-package-install`, `post-create-project-cmd` and `post-update-cmd` entries have been removed without replacement. There is no longer a project-defined `composer run setup` workflow. Automatic environment-file creation, key generation, migrations, SQLite-file creation and forced Laravel asset publication have been removed from these entries. Dependency installation and frontend builds are no longer bundled into setup.

The Step 2B `test` script remains exactly `@php tests/run-default.php`. The `dev`, `post-autoload-dump` and `pre-package-uninstall` entries are unchanged, as are dependencies and autoload configuration. This is source-level remediation only; no Composer workflow has been executed or verified.

## Explicit administrator operations — separate approval required

The following are separate maintenance decisions, not an automatic sequence or authorization to execute them. Before each operation, confirm the intended project/environment, exact scope, expected side effects and recovery plan. Do not print secrets or use production credentials for tests.

| Operation | Administrator procedure and approval boundary |
| --- | --- |
| Initial environment setup | Confirm the intended environment file is absent before explicitly creating it from the appropriate example. If it exists, preserve it; review any requested changes privately. Protect permissions and keep secrets outside Git/chat/history. The testing example's empty port must stay unresolved until a dedicated instance and port are independently approved. |
| Application key initialization | Confirm the environment is genuinely new and its key is empty before separately approving initial key generation. Preserve every existing key. Key rotation is a different operation requiring assessment of encrypted data, sessions and recovery; ordinary setup/testing must never imply it. |
| Database provisioning | Obtain infrastructure approval and evidence of the exact cluster/data directory/listener, disposable test data, ownership, role privileges and production exclusion. Provision through a separately reviewed administrator procedure. Keep restricted connectivity credentials separate from migration/provisioning credentials; never test against port 5432. |
| Migrations | Review the specific migrations, effective target and migration role, backup/recovery needs and rollback limitations before approving execution. Test migrations require a separately approved disposable-target harness. No Composer install/update/create-project or ordinary test workflow grants migration approval. Do not treat a graceful exit as evidence of success. |
| Laravel asset publication | After an approved dependency change, inspect the assets registered under `laravel-assets`, destination paths and existing customizations. Approve publication separately, with recoverable copies where needed. Do not force overwrites by default; approve each required overwrite explicitly and inspect the resulting changes. Publication is separate from frontend compilation. |
| Dependency maintenance and frontend builds | Approve installation/update/build operations separately, including lifecycle-hook and file-write effects. They are not prerequisites that ordinary testing may silently perform. |

No environment, key, database, migration or asset-publication operation in this table has been performed or verified by Step 2C.

## Preserved workflow risks and limitations

- `post-autoload-dump` still invokes Laravel's compiled-cache cleanup and `package:discover`. It can delete cached configuration/service/package manifests, rebuild the package manifest and bootstrap Laravel. Package discovery is deliberately preserved; dependency maintenance is not read-only or guaranteed database-free.
- `pre-package-uninstall` still loads environment/configuration and can dispatch package cleanup events in a child process. Listener/bootstrap effects remain dependent on installed code and the effective environment.
- `dev` is unchanged and can launch the server, queue listener and frontend development process. Queue processing can affect existing jobs and databases; development startup is not an ordinary-test prerequisite.
- `test` remains fixed to `Default`; its controlled Laravel environment is source-implemented, while runtime validation, native-process containment, artifacts and raw-handle limitations remain unresolved. The separate connectivity source reader also requires independent review and approved file/infrastructure preparation before execution. Do not use dependency hooks to clear caches as a workaround for test cache refusal.
- Direct administrator commands and Composer plugins can still have side effects; removing these project script entries is not a global execution sandbox. Seeding is not part of connectivity verification.

Historical Git ownership errors require fresh evidence before any repair; never disable ownership checks or add trust exceptions to bypass a failure. Earlier audit documents describe the workflows at their audit dates; this section records the Step 2C source changes without claiming runtime acceptance.

## Configuration decisions

The application and PostgreSQL connection session use Asia/Dhaka; display dates use `d-m-Y`; the fiscal year begins in July. The application must store future absolute business timestamps consistently and render them in Asia/Dhaka; the exact timestamp column and conversion policy will be fixed before business tables are designed. Monetary columns do not exist yet. Future monetary values must use a confirmed exact `NUMERIC(p,s)` policy, never floats.
