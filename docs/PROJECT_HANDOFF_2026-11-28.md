# Shade ERP — Complete Project Brief, Progress & Agent Handoff

**Prepared:** 28 November 2026, Asia/Dhaka  
**Project:** `C:\laragon\www\glad-erp`  
**Purpose:** অন্য developer/AI agent-কে বর্তমান project বুঝিয়ে কাজ চালিয়ে যাওয়ার জন্য owner-requested handoff। নতুন project শুরু করার নির্দেশ নয়।

> **PHASE 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.**
> Source implementation, synthetic tests, live connectivity এবং working ERP আলাদা বিষয়। এই file কোনো নতুন execution, provisioning, deployment বা permission grant অনুমোদন করে না।

## 1. মালিক আসলে কী চান

মালিক একটি বাস্তবে ব্যবহারযোগ্য, online, single-company ERP চান—শুধু dashboard mockup বা inventory demo নয়। বিভিন্ন location থেকে একাধিক user login করে নিজ নিজ অনুমোদিত warehouse ও কাজ পরিচালনা করবেন। Master Data, Accounting, Inventory, Purchase, Sales, Reports, permissions এবং operational reliability একসঙ্গে প্রয়োজন।

অগ্রাধিকার:

1. Existing project reuse করে প্রয়োজনীয় কাজ দ্রুত শেষ করা।
2. আগে মূল কার্যকর workflows; অপ্রয়োজনীয় abstraction, repeated planning ও speculative security redesign নয়।
3. বাস্তবে দেখে ব্যবহার করা যায় এমন UI এবং পরে safely verified database-backed functionality।
4. কোথাও dependency আটকে গেলে অন্য independent approved source কাজ চালানো।
5. Production data, credentials এবং বিদ্যমান PostgreSQL instance নিরাপদ রাখা।
6. যা কাজ করেনি তা working বলা যাবে না; preview-কে live ERP বা tests-কে full acceptance বলা যাবে না।

প্রথম release-এর exact scope, accounting examples এবং final acceptance owner-এর সঙ্গে নির্ধারণ করতে হবে। Commission, arbitrary integrations, multi-company বা branches silently যোগ করা যাবে না।

## 2. এই handoff কীভাবে পড়তে হবে

### Evidence labels

| Label | অর্থ |
|---|---|
| CURRENT SOURCE | এই handoff তৈরির সময় নির্বাচিত source/configuration বা file inventory পড়া হয়েছে। পূর্ণ security audit নয়। |
| RECORDED RUNTIME | এই conversation-এ named command/test-এর result পাওয়া গেছে। নতুন source/version-এ fresh verification হিসেবে গণ্য নয়। |
| OWNER APPROVED | Conversation-এ নির্দিষ্ট business rule বা সীমিত execution scope অনুমোদিত। Scope-এর বাইরে extrapolate করা যাবে না। |
| HISTORICAL | পুরোনো report/decision; বর্তমান অবস্থার বিকল্প নয়। |
| NOT VERIFIED / PENDING | Evidence নেই, কাজ অসম্পূর্ণ, অথবা runtime/owner acceptance বাকি। |

এই handoff current source inventory + supplied conversation history + administrator-এর pasted inspection output মিলিয়ে তৈরি। সব PHP/JS/test file সম্পূর্ণ নতুন করে audit করা হয়নি। নতুন agent গুরুত্বপূর্ণ source সম্পূর্ণ পড়বে। এই file-এ কোনো password, token বা connection secret নেই।

### প্রথমে পড়ার documents

- `AGENTS.md`
- `docs/MASTER_IMPLEMENTATION_PLAN.md`
- `docs/MASTER_MODULE_STATUS.md`
- `docs/ERP_BUSINESS_RULES.md`
- `docs/ERP_OPEN_QUESTIONS.md`
- `docs/AUTH_ACCESS_CONTRACT.md`
- `docs/LOCAL_SETUP.md`, `docs/TEST_PLAN.md`, `docs/SECURITY.md`
- Historical: `docs/PHASE_1_REPORT.md`, `docs/PHASE_1_REVIEW.md`
- Supporting: `docs/PRD.md`, `docs/ARCHITECTURE.md`, `docs/DATABASE_DESIGN.md`, `docs/IMPLEMENTATION_ROADMAP.md`, `docs/REQUIREMENT_TRACEABILITY.md`, `docs/DEPLOYMENT.md`

**গুরুত্বপূর্ণ reconciliation:** চার master documents-এর baseline 2026-11-11। সেখানে কিছু module “Not started”, Laravel 13.37.0, Livewire 4.4.7 এবং test infrastructure অনুপস্থিত বলা আছে। পরে source/infrastructure কাজ হয়েছে। বর্তমান inventory-তে authentication, masters, openings ও orders-এর source আছে। Historical document-এর “not started” দেখে এগুলো আবার লিখবে না। আবার পরে source আছে বলে historical verification gate বন্ধও করবে না। চার master documents এই handoff-এ পরিবর্তন করা হয়নি।

## 3. Technology ও project conventions

| বিষয় | বর্তমান evidence |
|---|---|
| Backend | Laravel modular monolith; installed metadata **v13.40.0** |
| PHP | Approved test runtime **8.3.33**; project requires `^8.3` |
| Livewire | Installed metadata **v4.4.8**; existing UI patterns-এ Blade/JS-ও ব্যবহৃত |
| Authentication package | Laravel Fortify **v1.42.0** |
| Testing | PHPUnit **12.5.40** |
| Frontend | Blade, Tailwind; package.json declares Tailwind `^4`, Vite `^8`; এগুলো JS installed version claim নয় |
| Database | PostgreSQL 16 intended test infrastructure; production target আলাদাভাবে যাচাই প্রয়োজন |
| Regional | BDT; Asia/Dhaka; `d-m-Y`; fiscal year July–June |
| Development | Windows / Laragon; project path উপরে দেওয়া |
| Deployment | Online access required; hosting/domain/production runtime এখনো accepted নয় |

Installed version metadata পড়া হয়েছে; dependency installation/update এই handoff task-এ হয়নি। পুরোনো framework API ধরে code লিখবে না। `AGENTS.md`-এর conventions অনুসরণ করো। `.ai/rules` directory থাকলে applicable rules আগে পড়তে হবে; সাম্প্রতিক checks-এ directory পাওয়া যায়নি। `testing-best-practices` skill আগে পাওয়া যায়নি; owner existing conventions দিয়ে source কাজ চালানোর সীমিত exception দিয়েছিলেন। ভবিষ্যতে skill পাওয়া গেলে পড়ো।

## 4. Full intended module scope — নয়টি phase

| Phase | প্রয়োজনীয় scope | প্রকৃত completion gate |
|---|---|---|
| 1 — Foundation & Security | Authentication, account lifecycle, MFA, users/roles, action/warehouse authorization, company settings, audit foundation, safe tests | Actual login/logout/recovery/disable flows, permission checks ও isolated persistence verification; owner acceptance |
| 2 — Master Data | Categories, Brands, Products, Units, Warehouses, Customers, Suppliers, Chart of Accounts master, opening-data preparation | Validated CRUD/deactivate, uniqueness, references, scoped list/search; DB-backed verification |
| 3 — Accounting | COA, cash/bank, Debit/Credit/Journal/Contra vouchers, transfers, AIT +/- adjustments, expenses/discounts, software-through-DV requirement, posting/reversal, ledger/trial balance | Approved accounting examples; balanced immutable journals, periods, idempotency, reconciliation |
| 4 — Inventory | Opening stock, ledger, adjustments, dispatch/in-transit/receipt transfers, partial receipts, no negative stock, valuation, low-stock alerts | Real concurrency/constraints; quantity conservation; approved costing and GL reconciliation |
| 5 — Purchase | Order, Goods Receipt, Supplier Bill, Payment, charges/vehicle rent, discounts, returns, supplier dues/reports | Receipt/AP/GL linkage, partial receipt, calculations, returns and settlement verified |
| 6 — Sales | Order, Delivery, Invoice, Customer Receipt, previous/current due, discounts, payment adjustments, delivery eligibility, returns | Approved pricing/eligibility formulas; stock/AR/GL linkage and settlement verified |
| 7 — Reports | P&L, Balance Sheet, Cash Flow, Day Book, General Ledger, customer/supplier/stock/warehouse/due reports, dashboard | Ledger-reconciled totals, dates/cutoffs, scope and report definitions |
| 8 — Advanced | Richer approvals, user-wise permissions, audit viewing/history, notifications, Excel/PDF, backup/restore operations | Approved entitlement/workflow/retention rules and tested exports/recovery |
| 9 — QA & Deployment | Regression/security/performance, staging, production, HTTPS, backups, restore drill, documentation/training | Real end-to-end acceptance, operational evidence and owner signoff |

Foundational authorization/audit must precede business mutations; Phase 8 is not permission to defer essential controls. Basic reconciliation reports should accompany transaction modules, even though Phase 7 adds broader reporting.

## 5. Owner-approved rules to preserve

### 5.1 Company, stock and security baseline

- One company, multiple warehouses; no initial branches/multi-company subsystem.
- Explicit server-side action permission AND warehouse scope. Frontend hiding is insufficient.
- Exact decimal arithmetic; no floating-point financial calculations.
- Posted stock/financial history must not be silently edited/deleted; traceable authorized corrections/reversals required.
- No negative stock. Real concurrency/backdating behavior remains to be verified/designed where incomplete.
- Transfer direction: dispatch decreases source on-hand/increases in-transit; receipt decreases in-transit/increases destination on-hand. Partial receipt leaves balance in-transit; no automatic shortage writeoff.
- Approval is distinct from posting; no self-approval.
- Basic assigned-only views do not grant cost, valuation, audit, report or export access.
- Historical narrow transfer-destination selection exception exposes only name/identifier to an otherwise authorized initiator; it does not grant destination operations or balances.

### 5.2 Accounts and invitations

- Only an authorized administrator creates accounts; public registration is closed.
- Account starts Pending. Approved invitation lets the user choose their own password.
- Invitation validity: 24 hours, single-use; resend invalidates prior invitation.
- Successful valid activation: Pending → Active, followed by a fresh login. No automatic role/warehouse grant.
- Disabled account cannot log in or continue protected requests. Password reset does not reactivate it. Authorized administrator controls reactivation.
- Invitation delivery stays disabled until mail infrastructure is approved and verified. No token/manual activation link in UI, logs or chat.
- First administrator: one-time private server-administrator provisioning workflow; no public setup page, default password or automatic seeder.
- Administrator real access requires MFA. User delegated recommendations here; other-user MFA policy is not fully settled.
- Password policy direction delegated to recommendation: 15–128 characters, matching confirmation, spaces/Unicode allowed, no mandatory uppercase/symbol composition rule. Verify actual handler and validation before claiming full enforcement.
- Session/MFA/recovery/rate-limit source exists, but source defaults are not proof all business/security decisions are finalized or runtime-safe.

### 5.3 Warehouse assignment

- Authorized administrator changes assignments.
- A user may have multiple warehouses.
- Removing an assignment must deny that warehouse from the next protected request.
- Assignment does not grant stock posting, approvals or company-wide access.

### 5.4 Master data and quantity

- Product/Warehouse/Customer/Supplier code supplied at creation; immutable, never reused.
- Name required; phone/address optional where applicable.
- Deactivate instead of deleting used records. Customer and Supplier remain separate records.
- Product has one stockkeeping unit initially; conversion is future scope.
- Quantity: maximum 6 decimal places; reject excess decimals instead of silent rounding.
- Stock quantity storage approved as `decimal(24,6)` (up to 18 digits before decimal).
- Category initially single-level. Category/Brand require immutable/non-reusable code and name; deactivate instead of delete.
- Product Category and Brand optional, at most one each; no automatic assignment to existing products.

### 5.5 Explicit administrator permission set

Current `app/AdministratorPermissions.php` source lists **32 abilities**:

- 6 modules × view/create/edit/deactivate = 24: Products, Warehouses, Customers, Suppliers, Categories, Brands.
- Warehouse-assignment view/manage = 2.
- Opening Stock view/create/edit/submit/approve/return = 6.

No wildcard administrator bypass. No automatic Accounting, Purchase/Sales approval, stock posting, costing, audit viewing/export or permission-administration grant. Full role matrix (Manager, Accountant, Warehouse/Inventory Operator, Sales Operator, Purchase Operator, Read-only, etc.) remains a proposal except individually approved rules. No persisted grants have been established by this handoff.

### 5.6 Opening Stock and ledger foundation

- Draft contains warehouse, effective date, evidence reference and product/quantity lines.
- Submit locks direct editing. Creator, latest editor or submitter cannot approve the same document.
- Return to Draft permits correction and requires approval again.
- Approval does not post stock. Costing, cutover and posting authority remain separate gates.
- Ledger movements must come from approved source documents; retries must not change stock twice.
- These foundations do not authorize real stock posting or finance entries.

### 5.7 Purchase/Sales orders

- Draft → Submitted → Approved. Submit locks edit; creator/latest editor/submitter cannot self-approve.
- Approved workflow allows return-to-draft/reapproval direction, but the current trade HTTP route bundle exposes create/load/list/edit/submit/approve only. Do not assume a return/reopen endpoint exists.
- Each order belongs to one warehouse; viewing/changing requires that assignment. Receipt/Delivery follows the same warehouse; separate orders for multiple warehouses.
- Purchase: Order → Goods Receipt → Supplier Bill → Payment as distinct documents.
- Sales: Order → Delivery → Invoice → Customer Receipt as distinct documents.
- Partial receipt/delivery allowed; exceeding ordered quantities prohibited.
- Order approval itself changes neither stock nor payable/receivable.
- Receipt/delivery/bill/invoice posting, tax, costing, pricing and role permissions are not automatically approved by these workflow decisions.

## 6. Current source progress — কী তৈরি হয়েছে

| Area | Existing source evidence / examples | What is NOT established |
|---|---|---|
| Laravel foundation | `bootstrap/app.php`, `bootstrap/providers.php`, config, middleware aliases | Full environment/production acceptance |
| Preview UI | Shared `resources/views/layouts/preview.blade.php`; dashboard/products/warehouses/history/auth/master/opening/order views; CSS/JS components | Real authentication, persisted data or ledger reports |
| Authentication | AccountState, UserAccountWorkflow, UserInvitationWorkflow, SessionAuthenticationWorkflow, ActiveAccountCredentials, MFA enrollment/challenge/recovery/session classes, HTTP handlers | Active auth provider/routes, verified delivery/recovery, full real login lifecycle |
| Authorization | AdministratorAccess/Permissions/Provisioning, warehouse assignment logic, active/MFA middleware, Gate provider source | Approved full matrix, real persisted grants, all HTTP enforcement verified |
| Masters | Product model/rules/audit, MasterDataRules/Kind, ProductCatalogController, MasterDataController, warehouse assignment controller, catalogs/JS and migrations | Production-ready CRUD and DB constraints/concurrency verified |
| Stock | StockQuantity, StockTransferBalance, StockPostingRequest/Authorization/Service, movement kinds, ledger migration | Posting permission activation, costing, complete transfer/adjustment workflows, actual stock reconciliation |
| Opening Stock | Document/input/key/service/controller/state, draft/line/audit/create-request migrations, workspace/presentation | Real persisted workflow, real posting, opening valuation/GL cutover |
| Purchase/Sales orders | OrderApprovalWorkflow, TradeOrderDocument/Kind/Input/Service, TradeFulfilmentRequest, TradeOrderController, draft migrations, list/workspace/JS | Complete Purchase/Sales modules, prices/taxes/stock/finance posting |
| Database safety | `tests/TestCase.php`, isolation regressions, connectivity test, fixed Default launcher | PHP sandbox, production isolation from source alone |
| Migration harness | Plan/manifest/transaction/session/resolver/adapter/PDO-boundary classes and synthetic tests | Secure runnable connection launcher, integration database/roles live and approved, real migration/rollback |
| Provisioning draft | `tests/integration-provisioning.sql` | SQL not executed; proposed integration resources not established |

### Source activation reality — critical

- `bootstrap/providers.php` currently lists only `AppServiceProvider`.
- `AuthenticationServiceProvider` and `AuthorizationServiceProvider` exist but are deliberately unregistered.
- `routes/authentication.php`, `routes/catalog.php`, `routes/opening-stock.php`, `routes/trade-orders.php` exist but are not loaded by the inspected active bootstrap/providers.
- `AppServiceProvider` does contain Fortify callbacks/bindings/rate-limit setup; this is not equivalent to exposing the dormant auth routes.
- `composer.json` disables discovery for Fortify and Passkeys. Do not casually remove that boundary.
- Active `routes/web.php` remains presentation routes; auth preview now includes MFA states as well as original login/reset/access-denied scenarios (17 auth entries in the inspected mapping, not merely the original 11).
- `DisabledInvitationDelivery` and unwired invitation workflow are intentional limitations.
- Some older preview copy still says fields/Category/Brand rules are pending although later owner decisions/source exist. Reconcile copy deliberately; do not infer new business rules from stale preview text.

## 7. Local preview versus live ERP

- `public/shade-preview.html` is a static preview. Its notice explicitly says PHP, database, login and email are not active.
- Draft input uses browser-memory presentation; it is not a saved ERP record.
- Conversation previously displayed `http://127.0.0.1:8765/#dashboard` and `#warehouses`. That is historical local-preview evidence, not a currently verified server or public deployment URL.
- `vite.preview.config.js` provides separate preview assets, disables normal environment loading and uses a separate preview output/cache. This file is not a server launcher.
- Do not promise the site is live online or that preview buttons perform real transactions.
- No browser/server/build verification was performed while writing this handoff.

## 8. Runtime verification record

These are recorded results, not instructions to rerun. Version at recorded recent executions: PHP 8.3.33 / PHPUnit 12.5.40.

| Named scope | Recorded result | Limit |
|---|---|---|
| IntegrationRunPlanTest + IntegrationMigrationManifestTest | 12 tests, 135 assertions, exit 0 | Offline inputs/manifests only |
| `tests/run-integration-preflight.php` | 19 migration hashes match, exit 0 | Reads bytes; does not execute migrations |
| Transaction + Target + Adapter unit files | Earlier 15 tests, 399 assertions, exit 0 | Synthetic/mocked rejection/orchestration |
| Same files + IntegrationMigrationPdoBoundaryTest | Latest group: **22 tests, 445 assertions, exit 0**, 1.291s | No native PDO driver or real database; earlier 15 are included, do not add them as independent coverage |
| `tests/IntegrationMigrationAdapterFlowTest.php` | **6 tests, 89 assertions, exit 0**, 3.727s | Reviewed migration PHP `up()` methods with memory-only PDO fixture; DDL is recorded/countable, not executed or validated by PostgreSQL |
| Restricted connectivity Package C3 | Historical conversation result: 1 test, 4 assertions, exit 0 | Exact connectivity test, not schema/auth/business integration; not rerun now |
| Opening/Stock Posting subset | AUTH_ACCESS_CONTRACT records 24 tests, 281 assertions, exit 0 | Historical pure/mocked subset; not current whole-suite proof |
| Other earlier pure/rendering work | Various scoped approvals/source/tests exist in conversation/docs | Do not invent totals or mark all file inventory passed; inspect individual original results before relying on them |

Latest 22-test group and separate 6-flow-test group are different scopes. Both passed in their named runs; no whole Default-suite or complete ERP pass follows.

### Execution pattern and boundaries

- Recent approved commands used `--no-configuration`, explicit `vendor/autoload.php`, `--no-extensions`, `--no-coverage`, `--do-not-cache-result`, fail-on-skipped/empty flags, PAO disabled and Xdebug off.
- PHP auto-prepend/append disabled and exception arguments hidden. No silent runtime-version switch.
- Initial restricted-runner execution failed before tests: `Cannot open bootstrap script "vendor/autoload.php"`.
- Exact metadata diagnostic: same PHP/path exists; restricted runner `is_readable=false`, supported outside runner `true`. Subsequent exact tests were separately approved outside the runner and passed.
- Tests may create temporary subprocess/runtime artifacts; database-free does not mean filesystem zero-write.
- Flow test is at the tests root, deliberately outside Default Unit/Feature directory discovery. `phpunit.xml` was not modified to include it.
- No automatic test approval extends to new files, changed execution boundaries, real DB/SQL or migrations. Scope approval is not a permanent blanket privilege.

## 9. PostgreSQL infrastructure — historical progress versus current condition

### 9.1 Existing non-test instance

- Existing service historically: `postgresql-x64-16`, PostgreSQL 16.
- Existing data directory historically: `C:\Program Files\PostgreSQL\16\data`.
- Port **5432 is prohibited as a test target**. Existing service/account/PID/listener must not be changed or reused for tests.
- Do not connect to that instance even to prove the test cluster is separate.

### 9.2 Dedicated test instance previously provisioned

Owner authorized scoped Packages A/B/C through secure administrator prompts. Historical evidence:

| Item | Recorded design/provisioning |
|---|---|
| Root | `C:\ShadeERP-Test\pg16` |
| Data | `C:\ShadeERP-Test\pg16\data` |
| Logs / WAL | Logs under test root; WAL in test data; no approved external tablespaces |
| Service | `ShadeERP-PostgreSQL-Test`, Manual |
| Service account | `.\shade_erp_pgtest`, dedicated non-admin design |
| Endpoint | `127.0.0.1:55432` approved for named historical packages only, not a universal future approval |
| Binary reuse | Existing PostgreSQL 16 binaries may serve the separate cluster; binaries alone do not establish storage isolation |
| Historical cluster identifier | `7712020310798925116`; must be freshly checked before future authorized execution |
| Restricted connectivity database/login | `shade_erp_test` |
| Connectivity DB owner | `shade_erp_test_owner`, NOLOGIN |
| Test bootstrap admin | `shade_erp_test_admin`; credentials never included here |

Package B initially failed on unexpected write/large-object privilege. Diagnostic v1 itself failed on sequence checks (`pg_statistic is not a sequence`); v2 completed. A targeted repair revoked PUBLIC UPDATE on test DB `pg_settings`. Later audit/finalization completed. These scripts must NOT be rerun blindly: roles/database already existed after partial commits.

Historical Package C1 verified restricted login, database/session/current role, endpoint, read-only setting, readiness and timezone. Package C2 created a protected `.env.testing` through secure prompts. **Do not read that credential file into chat or reuse it for migrations.** Historical C3 ran only the restricted connectivity test. Existing connectivity role must not receive DDL/migration privileges.

### 9.3 Latest administrator evidence — overrides old “Running” reports

Current conversation inspection (27–28 November) reports:

- Test service **Stopped**, Manual, PID **0**.
- Service command: PostgreSQL 16 `pg_ctl.exe runservice`, service name above, `-D C:\ShadeERP-Test\pg16\data`.
- Test root and data directory exist. Displayed attributes: Directory; no displayed LinkType/Target. This does not independently audit all ancestors/files/reparse/hardlink cases.
- Root owner: Administrators. Data owner: local `shade_erp_pgtest` account.
- Both displayed ACLs have inheritance protection enabled; SYSTEM/Administrators FullControl, service account Modify/Synchronize; no displayed broad Users/Everyone grant. Descendant ACLs were not exhaustively checked.
- 55432 listener count **0** in that inspection.
- IPv4 and IPv6 TCP excluded-range lists empty.
- Windows PortProxy output empty.
- `Get-NetNatStaticMapping` returned `Invalid class` / `0x80041010`: **NAT status UNKNOWN**, not “no NAT”.
- Firewall Domain/Private/Public profiles Enabled; default inbound Block, outbound Allow.
- In supplied enabled inbound allow filters: no explicit 55432 numeric rule/range observed, but many LocalPort=Any entries exist.
- Program-specific rules include Apache/MySQL/Node/PHP/AnyDesk and others; no postgres.exe entry was seen in that supplied subset.
- Several Microsoft-named rules show Program/Service/address Any and blank Package. Representative WebViewHost rule: all profiles, Allow, Owner SYSTEM SID, Program Any, blank AppPath/Package, Authentication/Encryption NotRequired, LocalUser/RemoteUser/RemoteMachine Any, OverrideBlockRules False.
- **Do not assume those rules are app-limited from their display names. Also do not claim this alone proves PostgreSQL externally reachable.** Effective firewall applicability and other forwarding remain unresolved.
- Service stopped reason **UNKNOWN**. Current full effective PostgreSQL config/includes/overrides, loopback binding and network isolation have not been freshly established.

### 9.4 Access limitations and operator workflow

- Current ordinary/supported outside runner lacks Administrator token. Test-root metadata access was denied there.
- An attempted UAC window launch returned an operation-cancelled error; user did not see a prompt. Do not treat that as completed inspection or assume intentional refusal.
- User manually opened Administrator PowerShell and supplied read-only outputs.
- User previously pasted a multiline block in reverse order; use one clearly explained command at a time when manual execution is needed. UAC is a Windows prompt, not a terminal command.
- No firewall rule, ACL, service or config was changed in this latest investigation. Service has not been restarted by these inspection steps.

### 9.5 New integration resources are still proposals/source

- Database: `shade_erp_integration_test`.
- Owner: `shade_erp_integration_owner` (NOLOGIN).
- Migrator: `shade_erp_integration_migrator`.
- Application-test role: `shade_erp_integration_app`.
- `tests/integration-provisioning.sql` is **unexecuted source**. It proposes all roles initially NOLOGIN and database `ALLOW_CONNECTIONS false`, exact target checks, no existing-resource overwrite, controlled migrator owner membership and audit.
- PostgreSQL 16 `ADMIN`, `INHERIT`, `SET` membership flags must be separately reviewed. Application role gets no owner membership.
- This initial script does not enable app access, passwords, HBA, schema hardening, table DML, migration runs or real test sessions.
- CREATE DATABASE is outside the role transaction; partial resources may remain on failure. Stop and inventory; no blind retry/drop.
- Fresh infrastructure evidence, approved administrative wrapper, new-DB schema/default/catalog privilege review, cross-database exclusion and separate execution authorization remain necessary.
- The controlled connection launcher is **not implemented/completed**. Existing adapter accepts a caller-supplied connection; it cannot prove the caller safely connected or has infrastructure approval.

## 10. Database safety code and its limits

- Default tests use controlled database-free environment handling; preserve no development `.env` fallback and cached-config rejection.
- Connectivity tests require explicit opt-in and exact host/port/database/user; reject 5432 and unexpected URL/config.
- Connectivity wrapper caller SQL is limited to `SELECT 1 AS ready` and `SHOW TIME ZONE`; bindings/options/path restrictions apply.
- Fixed PostgreSQL connector timezone/search-path initialization is separate SQL, not covered by the two caller-probe claim.
- Preserve manager/factory/resolver/reconnect/dynamic connector, schema state/external process and Macroable restrictions.
- Historical six Macroable API/56-case regression work is source/static history, not current full-suite execution evidence.
- Raw retained PDO/PDOStatement handles, Reflection, arbitrary PHP and independent clients/processes are outside the Laravel wrapper sandbox claim. There is no complete PHP sandbox.
- Integration adapter pins/checks PDO identity and transaction state, performs session checks, fixed manifest checks, same-connection history writes and cleanup. It cannot undo a raw PDO commit that already happened or guarantee OS/server isolation.
- Synthetic flow PDO models orchestration only. It does not validate SQL syntax, PostgreSQL privileges, actual rollback, constraints, row locks, concurrency, indexes or report correctness.

## 11. কী কী এখনো বাকি — actionable backlog

### A. Immediate verification/infrastructure

- Resolve current stopped service safely: inspect sanctioned non-secret effective config/overrides and service/network evidence. Do not simply start it.
- Complete administrator isolation review; NAT/firewall uncertainty explicitly recorded.
- Prepare reviewed administrative wrapper and secure credential handling without secrets in arguments/chat/logs.
- Separately authorize integration resource provisioning; preserve current connectivity DB/role.
- Harden new DB schema/default privileges/PUBLIC access and verify owner/migrator/app role separation and other-database exclusion.
- Implement controlled connection launcher: explicit approved config source, no development fallback, no inherited PG routing, fresh OS/cluster attestation before connection, exact session checks, no arbitrary forwarded args.
- Real migration/constraint/rollback/concurrency verification only after explicit approval; neither Default nor connectivity tests become a migration harness.

### B. First usable database-backed business slice

- Finish authentication/MFA/invitation/recovery integration and verified session/account-disable behavior.
- Review then activate providers/routes only within approved environment; private first-admin procedure.
- Complete real Products/Categories/Brands/Warehouses/Customers/Suppliers CRUD/list/search/deactivate and assignment UI.
- Verify scoped reads/writes, unauthorized direct requests, conflicts, uniqueness and audit records.
- Fix stale preview copy to match already-approved decisions; reuse layouts rather than rebuilding the UI.
- A user should log in safely and save/reload actual approved master data before claiming this slice complete.

### C. Accounting foundation — substantial work remains

- COA/account model hierarchy, cash/bank masters, precision/rounding, fiscal periods and numbering.
- Balanced posting/reversal engine with source links and idempotency.
- DV/CV/JV/Contra, account transfers, expenses, discounts and AIT examples.
- Opening balances, prior dues and cutover reconciliation.
- Ledger/trial balance and basic reconciliation before full financial statements.

### D. Inventory completion

- Real opening-stock draft/approval persistence verification.
- Decide costing and opening valuation/GL treatment before posting.
- Enforce negative-stock prevention under concurrent writes and approved backdating rules.
- Complete transfer documents, dispatch/in-transit/partial receipt, discrepancies and corrections.
- Adjustment workflow and roles; ledger reconciliation; low-stock policy.

### E. Purchase/Sales completion

- Review/approve trade-order permissions (not included in current 32 admin abilities).
- Complete any missing approved return-to-draft HTTP/service workflow.
- Goods Receipt/Delivery persistence, partial fulfilment and concurrent limits.
- Supplier Bill/Sales Invoice, prices, discount/tax/charges calculations.
- Payment/Customer Receipt, due allocation/advance/overpayment/refunds, returns.
- Approved stock/accounting posting integration; order approval alone stays non-posting.

### F. Reporting, operations and release

- Required financial/stock/party/due reports and dashboard from real posted ledgers.
- Scoped exports, audit viewer, notifications and advanced role/workflow management.
- Company settings management and operator/user documentation.
- Approved staging/production hosting/domain/TLS/mail/session/cache/queue/storage.
- Backup/restore objectives, encrypted/access-controlled backups and restore drill.
- End-to-end user acceptance, performance, deployment rollback and production monitoring.

No reliable completion percentage or delivery date is available. Source-file counts do not measure a working ERP. Large finance, valuation, settlement, reporting and deployment work remains despite meaningful foundation/master/order source progress.

## 12. Open business decisions — do not invent answers

Original question IDs remain in `docs/ERP_OPEN_QUESTIONS.md`. Some are partially answered above; do not mark entire questions closed.

| IDs | Remaining decision themes |
|---|---|
| Q01 | First production release scope and representative business documents |
| Q02/Q03/Q05 | Remaining account/session/recovery/MFA decisions, full permissions/mixed-role policy, exceptional warehouse/transfer access |
| Q07/Q08 | Money/price/rate precision, maximums and financial rounding; quantity precision already partially approved |
| Q09 | Numbering, period reset, gaps/voids and concurrent issuance |
| Q10/Q11/Q12/Q13 | COA/control accounts/dimensions; period close/backdating; financial lifecycle; recognition basis/COGS/report mappings |
| Q14/Q15/Q16 | Remaining trade samples, pricing/overrides, tax/discount basis/order/allocation |
| Q17/Q18 | Prior/current dues, opening cutoff, advances, payment allocations, overpayments/reversals |
| Q19/Q20/Q21/Q22/Q23 | Costing, variants/units beyond approved baseline, adjustments, returns, corrections and transfer discrepancy/valuation policy |
| Q24/Q25/Q26 | Delivery completion/proof, optional collection/cash handover, whether commission is required |
| Q27/Q28 | AIT signs/rates/accounts/evidence and expense/rent/bill-charge treatment |
| Q29/Q30 | Remaining approval thresholds/delegation and audit fields/retention/viewing/export |
| Q31/Q32/Q33 | Hosting/workload/SLO, backup RPO/RTO, report formats/rights and any imports/integrations |
| Q34 | Exact meaning/accounting of software entries through Debit Voucher |
| Q35 | Delivery eligibility receipt/payment/percentage formula and override/concurrency rules |
| Q36/Q37/Q38/Q39 | Alerts; business-date/cutoff; remaining master lifecycle; opening/cutover reconciliation |
| Q40/Q41 | Current isolated test execution gates and final language/accessibility/device requirements |

Ask only decisions needed for the next concrete slice, preferably bundled with recommendations and example outcomes. Do not repeatedly ask already-approved administrator-only account creation, assignment or master-data rules.

## 13. Recommended delivery sequence for the next agent

1. Read this file and actual referenced source. Confirm versions/current differences; no automatic install/test/bootstrap.
2. Preserve the safety gates; finish fresh infrastructure investigation with administrator. Do not repeat all earlier output collection without a concrete missing fact.
3. In parallel in the ordinary sense (not an authorization to spawn agents), continue independent approved source/UI/business work while infrastructure is blocked. No production DB/SQLite substitute.
4. Deliver one usable vertical slice: private admin + real auth/MFA + scoped master CRUD + audit, with appropriate isolated runtime evidence.
5. Resolve financial examples and implement COA/posting/openings, then inventory posting/valuation.
6. Complete Purchase/Sales operational and settlement chains using shared ledgers.
7. Add reconciled reports/exports, operations, staging and acceptance.

Batch related changes and meaningful tests; avoid endless one-method approval cycles when one concrete scope can be approved together. Still obtain separate approval for state-changing infrastructure/database work and execution outside existing authorization. User's desire for speed is not permission to use production data or remove guards.

## 14. Key source map

Paths are relative to the project root unless absolute.

| Purpose | Files/directories |
|---|---|
| Runtime activation | `bootstrap/app.php`, `bootstrap/providers.php`, `app/Providers/*`, `routes/*.php` |
| Account lifecycle | `app/Models/AccountState.php`, `app/UserAccountWorkflow.php`, `app/UserInvitationWorkflow.php`, `app/Models/UserInvitation.php`, `app/DisabledInvitationDelivery.php` |
| Auth/MFA | `app/ActiveAccountCredentials.php`, `app/SessionAuthenticationWorkflow.php`, `app/Mfa*.php`, `app/VerifiedMfaSession.php`, `app/ConsumeRecoveryCode.php`, `app/Http/*SignIn*`, `app/Http/*Mfa*`, `app/Http/*TwoFactor*` |
| Permissions | `app/Administrator*.php`, `app/WarehouseAssignmentChange.php`, `app/Http/WarehouseAssignmentController.php`, active/MFA middleware |
| Masters | `app/Models/Product.php`, `app/Product*.php`, `app/MasterData*.php`, catalog/master controllers and route bundle |
| Inventory/openings | `app/Stock*.php`, `app/OpeningStock*.php`, `app/Http/OpeningStockController.php` |
| Trade | `app/OrderApproval*.php`, `app/Trade*.php`, `app/Http/TradeOrderController.php` |
| UI | `resources/views/preview/*`, `resources/views/components/*`, `resources/views/layouts/preview.blade.php`, `resources/css/app.css`, `resources/js/*` |
| Static preview | `public/shade-preview.html`, `vite.preview.config.js` |
| Safety | `tests/TestCase.php`, `tests/Unit/TestEnvironmentIsolationTest.php`, `tests/Feature/DatabaseConnectivityTest.php`, `tests/run-default.php`, `phpunit.xml` |
| Integration source | `tests/Integration*.php`, `tests/integration-migrations.json`, `tests/run-integration-preflight.php`, `tests/integration-provisioning.sql` |
| Regression sources | `tests/Unit/*`, `tests/Feature/*`; inventory is not a passed-test list |

### Current 19 migration source files

These are source files, NOT evidence of applied schema:

```text
0001_01_01_000000_create_users_table.php
0001_01_01_000001_create_cache_table.php
0001_01_01_000002_create_jobs_table.php
2026_11_14_000000_add_account_state_and_user_invitations.php
2026_11_15_000000_add_two_factor_columns_to_users_table.php
2026_11_16_000000_create_products_table.php
2026_11_16_000100_add_version_to_products_table.php
2026_11_16_000200_create_product_audit_events_table.php
2026_11_16_000300_create_operational_masters.php
2026_11_17_000000_add_product_active_state.php
2026_11_17_000100_add_warehouse_assignment_version_and_audit.php
2026_11_17_000200_create_administrator_access.php
2026_11_17_000300_add_administrator_provisioning_audit.php
2026_11_17_000400_create_product_classification_masters.php
2026_11_17_000500_allow_product_classification_audit.php
2026_11_17_000600_create_stock_ledger_entries.php
2026_11_17_000700_create_opening_stock_drafts.php
2026_11_17_000800_create_opening_stock_create_requests.php
2026_11_19_000000_create_trade_order_drafts.php
```

The administrator provisioning migration inserts a singleton coordination row; do not describe the batch as DDL-only. Some down-migrations tighten historical action constraints; automatic rollback is not a universally safe cleanup strategy.

## 15. Non-negotiable handoff safety instructions

1. No real `.env`/`.env.testing`, password, token, credential or sensitive connection values in chat/logs/source. `.env.testing` exists from approved preparation; do not overwrite or repurpose it.
2. No port 5432 test use, production DB connection or production infrastructure mutation.
3. No silent service startup, migration, role/database creation, HBA/firewall/ACL change, deletion or restore. Obtain exact authorization and reviewable artifacts first.
4. Keep three lanes separate: database-free tests; restricted connectivity; disposable migration/integration work.
5. Do not broaden Default suite arguments or weaken existing SQL/environment/macro/schema protections.
6. Composer `test` remains the fixed launcher; no generic automatic `.env` creation/key generation/migrations/config clearing/forced publishing.
7. `dev` and package discovery/uninstall behavior are not blanket approved execution. Do not run Composer scripts as a workaround.
8. Do not add new dependencies, rewrite architecture or activate dormant routes just to make screenshots appear functional.
9. Read `AGENTS.md` and applicable rules. User execution restrictions override generic instructions to run Artisan/Pint/tests.
10. Where access fails, report exact failure. Supported approval is not a Windows Administrator token. No unauthorized fallback or ACL changes.
11. Do not assume prior approval covers new test files/process scope. Reuse valid scoped authorizations, ask only for genuinely new boundaries, explain why.
12. Do not call Phase 1 passed or accepted without actual required evidence and explicit acceptance.

## 16. Copyable instruction for the next agent

> Continue the existing Shade ERP project at C:\laragon\www\glad-erp. Read docs/PROJECT_HANDOFF_2026-11-28.md, AGENTS.md, the four master planning documents and AUTH_ACCESS_CONTRACT.md. Reconcile their historical baselines with current source and owner decisions; do not rebuild existing modules. Prioritize a usable, secure ERP vertical slice and complete required Accounting/Inventory/Purchase/Sales/Reports work in dependency order. Distinguish source, synthetic verification, real integration and acceptance. Preserve database safety guards and dormant route boundaries. Do not read/expose credentials, use PostgreSQL 5432, start services, execute migrations/SQL or change infrastructure without specific approval. The test service was last reported Stopped; NAT/firewall/effective configuration evidence is incomplete. Migration adapter synthetic tests passed, but no real integration migration has been established. Prepare a concrete next scope and proceed with authorized independent source work while resolving infrastructure safely. Phase 1 remains PENDING VERIFICATION — NOT PASSED OR ACCEPTED.

## 17. Handoff task audit

For this document: read-only project/document inventory and selected source inspection; one new Markdown file created. No existing application/master document/credential file changed. No PHP, Composer, Artisan, PHPUnit, Pint, Git, frontend build, PostgreSQL connection, SQL, migration, service or firewall operation executed for this handoff. Historical outcomes above are explicitly attributed rather than re-executed.
