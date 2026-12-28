# Phase 1 foundation review

## Current source reconciliation — 2026-11-11

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** This Step 1 changes documentation and `.env.testing.example` only. No application/test source, Composer/PHPUnit configuration, real environment file or infrastructure is changed; no runtime verification is performed.

Current source in `tests/TestCase.php`, `tests/run-default.php`, `phpunit.xml` and `composer.json` supersedes the missing-safeguard statements in the dated snapshots below:

- Default excludes connectivity, uses a fixed no-argument launcher without Artisan/cache clearing, and supplies explicit PHPUnit server/environment sentinels.
- Ordinary base-class tests use a read-only in-memory Laravel environment repository and skip environment-file loading. Missing/invalid sentinels, repository replacement and cached configuration are rejected. Native process variables and independent clients are not globally contained.
- Connectivity preserves opt-in, exact target validation, empty URL and port-5432 rejection. Caller SQL is restricted to exact readiness/timezone probes; schema/state, write/transaction, macro and callback/event restrictions exist. Fixed connector timezone/search-path initialization is distinct from caller probes.
- Composer has no `setup`, `post-root-package-install`, `post-create-project-cmd` or `post-update-cmd` entry. Discovery/autoload, uninstall and `dev` remain and can have side effects.

These are source findings, not syntax/test/HTTP/build success. Owner-supplied Step 3C/3D independent static-review history is not recertified by this editorial task. The current connectivity test checks configured driver/name, readiness and timezone, not actual server/login identity or privileges.

**Still blocked or unverified:** dedicated instance/storage/listener isolation, approved port, effective role privileges and production exclusion; current runtime/regression evidence; a separate disposable migration harness. The connectivity class still uses Laravel's normal environment loader and may fall back to `.env` if `.env.testing` is absent. Approve no-development-fallback preparation/containment before any live run. Retained raw PDO/PDOStatement handles, arbitrary PHP/Reflection, independent clients/processes and pre-guard effects remain outside the wrapper. Neither 5432 nor 55432 is an approved test target.

The testing example retains blank key/port/password and empty URL, documents process assertions without enabling them, and uses supported non-database service defaults. It is not a ready environment. See [LOCAL_SETUP.md](LOCAL_SETUP.md), [SECURITY.md](SECURITY.md) and [TEST_PLAN.md](TEST_PLAN.md) for current gates. The [master plan](MASTER_IMPLEMENTATION_PLAN.md) governs current scope; no business decisions or implementation are approved by this reconciliation.

## Historical remediation snapshot — 2026-11-09: PENDING VERIFICATION

The following dated snapshot is preserved verbatim as historical evidence. Its then-current missing-SQL-guard and Composer-risk statements are superseded by the source reconciliation above; it is not a current runbook.

**NOT PASSED OR ACCEPTED.** The sections below retain historical execution evidence, not current acceptance or an approved runbook. Their environment, Git, driver, test-count and service observations must not be assumed current.

Source inspection found later safeguards: forced PHPUnit server and environment overrides, empty database URL, cached-configuration rejection, ordinary-test managed database denial, separate default/PostgreSQL suites, explicit integration opt-in, exact target validation, port-5432 rejection, and managed connection lifecycle/event restrictions. These address earlier source-level gaps but have not been validated by a current authorized runtime run.

Remediation Step 1 changes documentation and `.env.testing.example` only. The example now leaves the test port unset and explicitly clears `DB_URL`. No PHP, PHPUnit configuration, Composer scripts, migrations or infrastructure are changed by this step; no runtime verification is performed.

Remaining blockers:

- Dedicated test instance, listener mapping, database ownership, restricted role privileges and production exclusion remain unverified. Neither `shade_erp_test` nor a non-default port proves isolation.
- The current connection guard does not restrict SQL to read-only probes. Returned PDO handles are not revoked by clearing opt-in; independent connectors and pre-guard execution remain outside its boundary.
- Composer setup still generates keys and forces migrations; its test script clears configuration. Their remediation is deferred, not completed by these documentation changes.
- Runtime compatibility, current regression results, build/HTTP behavior and controlled migration verification remain pending.

Use [LOCAL_SETUP.md](LOCAL_SETUP.md), [TEST_PLAN.md](TEST_PLAN.md) and [SECURITY.md](SECURITY.md) for current execution gates. Preserve existing guards; any further code changes, infrastructure work or runtime verification require separate approval.

## Historical status — 2026-10-20: BLOCKED — test isolation failed and local setup remained incomplete

### Resumed verification — 2026-10-20

This section supersedes the earlier approval-token blocker and the earlier claim that forced PHPUnit environment entries fix isolation. Approval-backed commands now execute. The sandbox runner itself still reports `setup refresh had errors`. No business code, dependency, database, key, Git trust setting, or runtime configuration was changed during resumed verification. Only this review report was edited; the frontend build refreshed ignored assets.

`PHP83` and `COMPOSER` below retain the absolute paths defined in the original command table. All commands ran from the project directory. Credentials were checked only for presence; no values were printed.

| Check | Status | Actual command and result |
| --- | --- | --- |
| Default CLI | FAIL | `php -v`: PHP 8.2.29; the project requires PHP 8.3+. |
| PHP 8.3 configuration | PASS | `& PHP83 --ini`: loads `C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.ini`; Composer reports PHP 8.3.33. |
| PostgreSQL CLI drivers | FAIL | `& PHP83 -m`: neither `pdo_pgsql` nor `pgsql` is loaded. No temporary extension override was used in this resumed verification. |
| Laragon web configuration | PASS | `Get-Content C:\laragon\etc\apache2\mod_php.conf`: Apache is configured to load PHP 8.3.33 and its matching INI directory. This is configuration evidence only. |
| Live Laragon runtime/extensions | NOT RUN | `Get-CimInstance Win32_Process` filtered for httpd.exe/nginx.exe/php-cgi.exe found no matching running process. Start the Laragon web server and verify the actual request runtime as described below. |
| Credential readiness | FAIL | PHP83 stdin probe used `Dotenv\Dotenv::parse(file_get_contents(...))` and printed presence booleans only: `.env` exists with empty DB_PASSWORD/DB_URL; `.env.testing` absent; process DB_PASSWORD/DB_URL absent. |
| PostgreSQL service | PASS | `Get-Service` filtered for PostgreSQL: `postgresql-x64-16` is Running. Service status does not establish database connectivity. |
| Configured development/test connectivity | NOT RUN | Required PHP 8.3 drivers are disabled and test configuration is absent. No substitute database or guessed credentials were used. |
| Git identity/path validation | PASS | `whoami`, `Get-Acl .git`, forced `Get-Item` for repository and .git, and recursive reparse-point inspection: actual user is `DESKTOP-NNLAHS3\Raju Bhai`, metadata owner is CodexSandboxOffline; inspected paths are ordinary directories with no reparse points found. |
| Git ownership repair | FAIL | `icacls 'C:\laragon\www\glad-erp\.git' /setowner 'DESKTOP-NNLAHS3\Raju Bhai' /T /C`: access denied for all 27 entries; 0 files processed successfully. Despite exit code 0, the operation failed. No Git security exception was added. |
| Git usability | FAIL | `git status --short`: dubious ownership. Administrator ownership correction remains required. |
| Composer platform | PASS | `& PHP83 COMPOSER check-platform-reqs`: exit 0, installed dependency requirements satisfied. It does not require/check the application's PostgreSQL extensions. Git ownership warning remains. |
| Composer lock installation plan | PASS | `& PHP83 COMPOSER install --dry-run --no-scripts --no-interaction`: exit 0, nothing to install/update/remove. This checks the existing installation/lock plan, not a fresh download or script execution. |
| npm lock installation plan | PASS | `npm.cmd ci --dry-run --ignore-scripts --offline`: exit 0, printed a simulated addition plan. No actual clean install was performed. |
| Frontend build | PASS | `npm.cmd run build`: exit 0; Vite 8.3.4 compiled assets. Optional fontaine optimization notice remains non-fatal. |
| Tests without database access | PASS | Via PHP83 stdin, `PHPUnit\TextUI\Application::run` with `--configuration phpunit.xml --filter 'test_confirmed_regional_defaults_are_available\|test_home_page_renders_the_application_foundation\|test_that_true_is_true\|test_the_application_returns_a_successful_response'`: 4 tests, 9 assertions passed. The PHP runner's overall exit was 1 because the subsequent isolation assertion failed. |
| Inherited DB_URL isolation | FAIL | Used the real PHPUnit XML Loader and PhpHandler, then bootstrapped Laravel, with synthetic inherited APP_ENV/DB_URL/DB_CONNECTION/DB_DATABASE. `getenv()` was overridden, but `$_SERVER` retained inherited values and Laravel used them. Details below. No database connection was attempted. |
| Actual PostgreSQL test database identity | NOT RUN | Configured identity fails under inherited values; no live connection to `shade_erp_test` was established. |
| Test migrations and full suite | NOT RUN | Must wait for isolation repair, enabled drivers, test credentials and verified live test database identity. No migrations, resets, drops or seeding executed. |
| HTTP smoke check | NOT RUN | Laragon web server is not running and the configured database/session prerequisites are unmet. No file-session workaround was used to claim an end-to-end pass. |

#### Reproduced isolation defect

For the verification process only, PowerShell set `APP_ENV=production`, `DB_URL=sqlite:///shade-review-sentinel-not-a-real-database`, `DB_CONNECTION=sqlite`, and `DB_DATABASE=shade_review_wrong_database`. These are synthetic sentinels, not connection credentials. PHP83 executed this through stdin (no verification file was added):

```php
require 'vendor/autoload.php';
$configuration = (new PHPUnit\TextUI\XmlConfiguration\Loader)->load('phpunit.xml');
(new PHPUnit\TextUI\Configuration\PhpHandler)->handle($configuration->php());
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
```

The following assertions were evaluated: getenv APP_ENV is testing (**PASS**); getenv DB_URL is empty (**PASS**); SERVER DB_URL is empty (**FAIL**); Laravel environment is testing (**FAIL**); Laravel default connection is pgsql (**FAIL**); PostgreSQL configuration database is shade_erp_test (**FAIL**); PostgreSQL configuration URL is empty (**FAIL**). The initial post-suite probe also failed; the fresh Loader/PhpHandler probe confirmed the issue independently of test teardown.

**High-priority blocker:** the existing XML `env force="true"` entries do not override inherited `$_SERVER` values used by Laravel. A separately approved foundation fix must cover both environment sources and add a regression check before connecting or migrating. No fix was made during this verification-only request. Passing homepage/regional tests is insufficient evidence of database isolation.

#### Historical proposed actions — superseded by the current review gate

1. Select PHP 8.3 in Laragon and the terminal PATH. Enable `extension=pdo_pgsql` and `extension=pgsql` in its INI, restart the terminal/web runtime, then run `php -v`, `php --ini`, and `php -m`.
2. Start Laragon's web server. Verify PHP_VERSION, PHP_SAPI, php_ini_loaded_file(), and extension_loaded('pdo_pgsql') / extension_loaded('pgsql') through a localhost-only diagnostic request. Do not publish phpinfo() or environment dumps. The CLI and Apache configuration file alone do not prove the live web runtime. No diagnostic endpoint was added by this review.
3. Configure dedicated development/test credentials in ignored `.env` / `.env.testing`, with the intended PostgreSQL test database `shade_erp_test`. Do not paste passwords into chat. No existing application key needs regeneration.
4. In an Administrator terminal, correct ownership of this exact verified `.git` directory for `DESKTOP-NNLAHS3\Raju Bhai` using the icacls command above, then verify owner and `git status`. Do not add `safe.directory` exceptions or broaden ACL permissions.
5. Approve the narrow test-isolation fix, then repeat the sentinel regression and verify live PostgreSQL database identity before test migrations, full tests, and HTTP checks.

Phase 1 is **not fully verified**. No inventory implementation was started.

## Earlier review record (historical)

The inspected foundation is consistent with the approved technology and contains no business modules. Dependency validation and frontend compilation succeeded. This review could not independently repeat PostgreSQL migrations, the test suite, or the HTTP smoke check because automatic approval review stopped authorizing shell commands after its refresh token was revoked. Earlier Phase 1 test results remain historical evidence, not results of this review.

## Checks actually performed

Commands ran from `C:\laragon\www\glad-erp`. In the table, `PHP83` means `C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe`; `COMPOSER` means `C:\ProgramData\ComposerSetup\bin\composer.phar`. PowerShell invocation was `& "<PHP83>" "<COMPOSER>" <arguments>` for Composer checks.

| Actual command/check | Observed result |
| --- | --- |
| `Get-Content` on AGENTS.md and the six requested review documents | Read; several outdated statements found and corrected below. |
| `Get-Content` on composer.json, package.json, phpunit.xml, environment examples, .gitignore, vite.config.js | Read actual configuration. Both lockfiles are present. Example secret values are blank. |
| `Get-Content` on routes/web.php, bootstrap/app.php, AppServiceProvider, User, foundation view, tests and all three migrations | Public foundation route only; default framework infrastructure migrations; no business operations. |
| `php -v` | Default CLI is PHP 8.2.29, incompatible with the installed PHP requirement. |
| `& PHP83 -m` | Required general PHP modules present; `pdo_pgsql` and `pgsql` absent from the normal PHP 8.3 configuration. |
| `& PHP83 COMPOSER validate --strict --no-check-publish` | Exit 0: composer.json and lock consistency accepted. Git ownership warnings emitted. |
| `& PHP83 COMPOSER check-platform-reqs` | Exit 0: installed dependency requirements pass on PHP 8.3.33. This does not check the app's PostgreSQL driver because it is not declared as a direct Composer platform requirement. |
| `& PHP83 COMPOSER show --direct` | Installed Laravel 13.37.0, Livewire 4.4.7, PHPUnit 12.5.40 and other direct packages reported. Git ownership warning emitted. |
| `node --version` | v22.21.1. |
| `npm.cmd ls --depth=0` | Exit 0: Tailwind 4.3.3, Vite 8.3.4, laravel-vite-plugin 3.2.0; optional multiplex package absent. |
| `npm.cmd run build` | Exit 0: assets built; non-fatal optional fontaine optimization notice. No dependency upgrade. |
| `& PHP83 artisan route:list --json` | Exit 0: homepage, health, Livewire, signed storage and local Boost routes. No login, registration, password-reset UI, role or business routes. |
| Read vendor ServeFile / ReceiveFile | Private storage routes check signatures; absence of route middleware alone does not make these routes public file access. |
| Read BoostServiceProvider | Registration and boot use shouldRun guards. Local browser-log route exists; production behavior was not runtime-tested in this review. |
| `git status --short` | Failed with dubious ownership. No safe.directory exception added. |
| `Get-Acl .git`, `Test-Path .git/index`, `Get-Content .git/HEAD`, enumeration of `.git/refs` | Owner is CodexSandboxOffline; desktop user is Raju Bhai. No index, HEAD points to master, zero branch/tag refs. No tracked baseline was observed; ordinary Git status remains unavailable. |
| `& PHP83 COMPOSER install --dry-run --no-scripts --no-interaction`; `npm.cmd ci --dry-run --ignore-scripts --offline` | Not executed: approval service token failure. Full installation reproducibility is not certified by this review. |
| PostgreSQL migrations, `artisan test --compact`, HTTP smoke check | Not rerun during this review due to the approval-service failure. The earlier 5-test/12-assertion result is not a new review result. |

No existing database was migrated, reset, seeded, or deleted during this review. No production data was accessed. No Git trust configuration was changed.

## Findings by severity

1. **High, fixed in configuration; regression execution pending:** phpunit.xml forced the driver/database but did not force-clear an inherited `DB_URL`. Laravel accepts a URL override, so a parent environment could redirect tests. Added `force="true"` to DB_URL and APP_ENV. Host and credentials still require an isolated test environment; this change is not a complete database safety boundary.
2. **Medium, unresolved local setup:** default PHP is 8.2 and the available PHP 8.3 configuration lacks PostgreSQL extensions. The dependency platform check passes without proving PostgreSQL connectivity. Select PHP 8.3 and enable its drivers before normal local use.
3. **Medium, unresolved Git ownership:** Git refuses the desktop account. Correct ownership for this specific repository through the machine administrator; do not disable the safety check. The repository has no observed tracked baseline or branch refs.
4. **Medium, fixed ignore rule; Git verification pending:** only named environment files were ignored. Added `.env.*` with explicit exceptions for the two safe examples so `.env.staging` and similar files are covered. No full tracked-secret scan can be certified while Git access is blocked. Reviewed examples contain no credentials.
5. **Medium, setup hazards documented:** the generated `composer run setup` regenerates APP_KEY and runs a forced migration. The default seeder creates a sample user. Avoid these on existing/shared installations; neither was executed during this review. Changing these scripts or provisioning behavior is deferred for a reviewed change.
6. **Low, documentation corrected:** database design falsely said no migrations exist; PRD retained the old Phase 1 decision gate; Q07 repeated the already-confirmed currency question; setup copied environment files without protecting an existing file. These statements/instructions were corrected without changing business decisions.
7. **Decision pending:** the original requirements prefer Pest if compatible, while Phase 1 adopted the generated PHPUnit suite without documenting a compatibility evaluation. Retained PHPUnit during this review because changing the test dependency would exceed a low-risk configuration fix. Confirm this exception or request a separate migration assessment.

## Authentication and security status

The User model has a hashed password cast and hides password/remember-token fields. That is infrastructure, not completed authentication. Login, password recovery flows, account administration, MFA, role permissions, policies, and warehouse access rules are unimplemented. They must exist and be tested before protected business actions are exposed.

The homepage uses escaped Blade output and exposes no business records. Laravel web middleware is retained. APP_DEBUG defaults false in config, but the local environment example sets true; it must remain local. Production needs debug off, HTTPS, secure cookies, PostgreSQL TLS appropriate to the host, private credentials, and no development dependencies. Production runtime/error behavior was not dynamically certified here.

## Files changed in this review

- `phpunit.xml`: force testing environment and clear inherited database URL.
- `.gitignore`: ignore environment variants while retaining safe examples.
- `docs/LOCAL_SETUP.md`: preserve existing environment files, caution against key regeneration/forced setup and sample seeding, document Git ownership repair and test isolation.
- `docs/DATABASE_DESIGN.md`: distinguish existing infrastructure migrations from absent business schema; remove the obsolete fiscal-calendar question reference.
- `docs/PRD.md`: replace the obsolete Phase 1 gate with current review status.
- `docs/OPEN_QUESTIONS.md`: remove the already-answered currency choice from Q07.
- `docs/PHASE_1_REVIEW.md`: this evidence and issue report.

No dependencies, schema, application PHP, or business workflows were changed. XML/ignore fixes have been applied but require verification after shell execution is restored.

## Historical manual steps and technical gates — not a current runbook

1. Sign out and sign in again to restore automatic approval review; its error reported a revoked refresh token. Resume the missing verification after reconnection.
2. Select PHP 8.3 for Laragon CLI and web server; enable pdo_pgsql/pgsql and verify both runtimes.
3. Supply dedicated local development and test PostgreSQL roles/databases through ignored environment files. Use the documented test database name and never production credentials.
4. Have the administrator correct ownership of this repository for the developer account, then verify Git status/ignore rules and establish a reviewed initial commit.
5. Repeat isolated PostgreSQL migration, tests (including an inherited DB_URL override check), installation dry runs, and HTTP checks. Do not mark this review passed based only on prior results.

## Inventory decisions awaiting approval

- Account administration/MFA; exact role abilities and warehouse assignments (Q02, Q03, Q05).
- Item identification/types, units/conversions, quantity and monetary precision, rounding, and opening stock (Q07, Q08, Q19).
- Costing/valuation; negative stock, adjustments, backdating and historical balances (Q19, Q20).
- Transfer posting stages, in-transit stock, partial receipts, loss/discrepancies, cancellation and reversal (Q21–Q23).
- Document numbering, approvals, audit evidence/retention, and example balance/history reports (Q09, Q29, Q30, Q33).
- Consistent business timestamp storage/conversion before designing movement tables; current framework timestamps/session timezone do not constitute a complete business timestamp policy.

Inventory implementation remains unstarted and requires the user's review and approval.
