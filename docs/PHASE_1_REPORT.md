# Phase 1 foundation completion report — historical

## Current source reconciliation — 2026-11-11

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** Current source has the fixed Default launcher, ordinary-test environment-file isolation, exact caller-probe/schema/macro restrictions and removed Composer provisioning/publication hooks. This Step 1 records those existing changes; it does not implement or runtime-verify them. See [PHASE_1_REVIEW.md](PHASE_1_REVIEW.md#current-source-reconciliation--2026-11-11).

The separate connectivity path still uses normal Laravel environment loading, so a missing `.env.testing` can cause `.env` fallback. Approved configuration provenance/containment, isolated infrastructure, effective role privileges, production exclusion and current authorized runtime evidence remain outstanding. Historical successful migrations/tests below do not satisfy those gates. The master plan supersedes older inventory-first scope; historical role proposals and unresolved questions are not new approvals.

## Historical status note — 2026-11-09

**PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** This report preserves the 2026-10-20 implementation and execution record. Its successful runs do not verify the current test suite or establish a currently available isolated PostgreSQL instance. Dedicated test infrastructure, role privileges, and production exclusion remain unverified.

The current default PHPUnit suite excludes PostgreSQL connectivity. The separate PostgreSQL suite requires explicit process opt-in and exact target assertions; see [LOCAL_SETUP.md](LOCAL_SETUP.md) and [TEST_PLAN.md](TEST_PLAN.md). Step 1 corrects documentation and the testing example only; it does not implement further guards or verify runtime behavior. Historical commands below are evidence, not instructions to rerun them or bypass current safeguards.

## Historical record — 2026-10-20 (Asia/Dhaka)

The original implementation scope ended at the foundation. Inventory and Warehouse Management requires separate approval and resolved rules.

## Implemented

- Initialized Git and scaffolded Laravel 13 using PHP 8.3. Installed Livewire 4 and the scaffold's Tailwind/Vite dependencies. Installed Laravel Boost because the generated `AGENTS.md` required it before application edits.
- Set PostgreSQL as the application and test connection, added safe environment examples, configured BDT/date/fiscal defaults and Asia/Dhaka application and database session timezones.
- Added a small Blade foundation page with Vite and Livewire assets, and PostgreSQL-backed smoke tests. Kept the framework's default auth/cache/jobs migrations; added no business tables.
- Documented local setup, supported deployment options, approved decisions, unresolved inventory rules, and the revised roadmap.

## Files and migrations

Key files: `composer.json`, `composer.lock`, `package.json`, `package-lock.json`, `.env.example`, `.env.testing.example`, `.gitignore`, `config/app.php`, `config/business.php`, `config/database.php`, `phpunit.xml`, `routes/web.php`, `resources/views/foundation.blade.php`, `tests/Feature/FoundationSmokeTest.php`, `README.md`, and `docs/`. The generated Laravel migrations `0001_01_01_000000_create_users_table`, `0001_01_01_000001_create_cache_table`, and `0001_01_01_000002_create_jobs_table` were tested on PostgreSQL. No inventory, transfer, warehouse, or accounting migration was created.

## Decisions and limits

Confirmed: one company, multiple warehouses, no initial branches, online access, BDT, Asia/Dhaka, DD-MM-YYYY display, July–June fiscal year, email/password authentication, and the five proposed role names. Phase 1 implements no login flow or role permissions; those are prerequisites for the first business module. Money precision, rounding, quantity/unit rules, transfer lifecycle, negative stock, opening stock, and warehouse permissions remain unanswered. The foundation page is a smoke target, not a completed ERP feature.

## Commands and verification

Executed: `git init`; PHP/Composer/Node/PostgreSQL runtime checks; Composer `create-project`, `require laravel/boost --dev`, `require livewire/livewire`; `artisan boost:install --guidelines`; `npm.cmd install --ignore-scripts`; `npm.cmd run build`; isolated PostgreSQL `initdb`, `pg_ctl`, `createdb`; `artisan migrate --force --no-interaction`; and `artisan test --compact`.

Results: Vite build passed. The bundled migrations passed on an isolated PostgreSQL 16 instance. The final test run passed **5 tests, 12 assertions**, including regional settings. The first test run had **1 error** because Artisan's child test process did not inherit the temporary PHP extension flags; rerunning with a temporary PHP configuration containing `pdo_pgsql`/`pgsql` passed. Laragon's selected PHP 8.3 installation must enable those extensions for normal use. The isolated database and credential were removed after verification. The always-running local PostgreSQL service was not modified because administrator credentials were not supplied.

Additional checks: Pint passed for the edited PHP files. A temporary PHP HTTP server returned 200 and rendered the foundation page; that check used file sessions/cache, while database connectivity was verified separately in the PostgreSQL tests. The server was stopped afterward. `git check-ignore` confirmed `.env`, `.env.testing`, and the scaffold's SQLite file are ignored. No commit was created. Vite emitted a non-fatal optional-font-optimization notice.

Execution limitation: the sandbox runner failed during setup after Git initialization. Subsequent shell commands used approved unrestricted execution. Git was initialized by the sandbox account, so Git checks under the desktop account required a per-command `-c safe.directory=C:/laragon/www/glad-erp` setting. Pint's initial Git detection failed for the same reason and passed with the corresponding per-process Git configuration. Normal local use still requires selecting PHP 8.3, enabling PostgreSQL extensions, and supplying development/test PostgreSQL credentials as described in LOCAL_SETUP.md.

## Security and integrity

`.env` and `.env.testing` are ignored; examples contain no credentials. The generated local key stayed in ignored `.env`. Test credentials were random and temporary. The homepage exposes no business data. No financial or stock posting exists in this phase. PostgreSQL test connection and timezone are asserted automatically.

## Current review gate

Follow the separated prerequisites in [LOCAL_SETUP.md](LOCAL_SETUP.md), not a combined setup/migration/test sequence. Execution requires separate approval. Do not use the existing port-5432 instance or infer isolation from a database name. See [PHASE_1_REVIEW.md](PHASE_1_REVIEW.md) for current limitations and [OPEN_QUESTIONS.md](OPEN_QUESTIONS.md) before any business-module approval.
