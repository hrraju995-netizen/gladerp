# Shade ERP — Master Implementation Plan

Planning baseline: 2026-11-11 (Asia/Dhaka). Project: `C:\laragon\www\glad-erp`.

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** This document authorizes no code execution, provisioning, migration, deployment or business implementation. The present task creates only four planning documents. Each subsequent implementation increment needs its own scope approval; runtime verification needs separate authorization.

## 1. Evidence and authority

This plan reconciles the owner's latest Complete Project Roadmap request with current source inspection and the existing `docs/` requirements. [MASTER_MODULE_STATUS.md](MASTER_MODULE_STATUS.md) records implementation evidence, [ERP_BUSINESS_RULES.md](ERP_BUSINESS_RULES.md) separates confirmed requirements from proposals, and [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md) records unresolved gates and decision owners.

The latest request establishes the nine-phase order below and confirms accounting, purchasing, sales and reporting as required scope. Earlier inventory-first sequencing and “if required” scope in PRD/ARCHITECTURE/IMPLEMENTATION_ROADMAP/REQUIREMENT_TRACEABILITY are historical planning positions. They do not override this roadmap. This change permits separately approved database-independent development while infrastructure is blocked; it does not accept Phase 1 or authorize database-backed use of later modules.

The original Phase 1 repository-foundation milestone is narrower than the expanded Phase 1 foundation/security scope here. Preserve its unresolved verification gate; complete authentication and authorization as additional Phase 1 work. Do not equate earlier scaffold implementation with completion of this expanded phase.

Step 3C and Step 3D independent static-review PASS decisions are supplied by the owner. Current source contains their macro restrictions and regression fixtures. This planning review is not a repeated independent security certification or runtime test. Historical reports remain unchanged and must not be used as an executable runbook.

## 2. Current starting point and reuse

- Installed Composer metadata identifies Laravel 13.37.0, Livewire 4.4.7 and PHPUnit 12.5.40. The project requires PHP `^8.3`; current CLI/web runtime and extensions were not executed or verified. Tailwind/Vite are declared in package metadata. No dependency change is proposed.
- Reuse the Laravel application bootstrap, regional configuration, User model, three infrastructure migrations, fixed Default test launcher and existing safety tests. User/session/reset infrastructure is not a login workflow.
- Reuse the Blade preview layout, navigation, empty-state components and responsive assets. Dashboard, Products, Warehouses and Stock History are public GET/HEAD preview screens with disabled controls, not authenticated workflows or reports.
- No business models, application Livewire components, business controllers, policies or business migrations were found in the enumerated application paths. Only User, the base Controller and AppServiceProvider are present under `app/`.
- Existing smoke tests cover preview responses and regional settings in source. Generic root-response testing overlaps that coverage; the unit `true` example provides no business assurance. Keep these until an approved cleanup replaces redundant coverage with meaningful cases.
- The default sample seeder creates a fixture user. It is not an administrator-provisioning workflow and must not be executed for production setup. The unused welcome view is a scaffold candidate for later cleanup, not a reason to rebuild the preview shell.

## 3. Two independent work tracks

| Track | Work that can advance | Gate and evidence |
| --- | --- | --- |
| A — ERP development | Approved schema design and migration source, models/relationships, policies, pure services, Livewire/Blade source, synthetic UI states, database-independent test source and documentation | Confirm the applicable business decisions; approve a small file scope; review source. Execution of tests/builds remains a separate decision. Label database-dependent behavior unverified. |
| B — PostgreSQL infrastructure | Administrator design review and sanitized evidence gathering; later explicitly authorized provisioning and verification | Currently BLOCKED: no established approved separate cluster, approved port or complete isolation evidence. No existing-service changes or database connections are authorized. |

Track A does not use SQLite or the existing PostgreSQL instance as a substitute for PostgreSQL verification. Do not bypass guards, add live credentials to Default tests, or grant the connectivity role migration privileges. Pure calculation tests may eventually run without Track B after separate approval and artifact review. Persistence, locks, transactions, constraints and real login/session storage require the approved integration environment.

## 4. Technical architecture and ownership boundaries

Use the existing modular monolith: one Laravel deployment, one company, multiple warehouses and no initial branch or multi-company subsystem. Keep logical boundaries for Identity, Master Data, Accounting, Inventory, Purchase, Sales, Reporting and Operations. Follow existing Laravel directories; introduce physical module folders or dependencies only through an approved implementation proposal.

Proposed request flow: authenticated route/Livewire action → explicit authorization and warehouse scope → validated input → application service → transaction-bound persistence → scoped response. Client-side hiding is never authorization. Pure value/calculation functions should accept explicit inputs and return exact results without querying databases or reading environment variables.

Proposed ledger ownership: Accounting owns balanced financial postings; Inventory owns stock movements; Purchase/Sales reference those services rather than maintaining competing balances. Use stable source links, database constraints and idempotency protection. A retry must not double-post, and a failed multi-ledger operation must not leave partial results. Exact states and timing await the business questions; this is an engineering design direction, not an approved posting formula.

Use exact decimal representations throughout PHP calculations, serialized inputs and PostgreSQL storage. Select money/price/quantity scales and rounding rules before monetary/quantity schemas; do not adopt the old conceptual `NUMERIC(20,4)` candidate automatically. Decide timestamp storage, business date, fiscal cutoff and backdating separately.

Authoritative balances should reconcile to posted ledgers. Any cached summary is a derived optimization with rebuild/reconciliation controls, not a second financial truth. Define report visibility and audit visibility separately from operational access.

## 5. Phase roadmap and measurable acceptance

All phase gates below require approved examples, source review, applicable authorized tests, recorded failures/skips and owner acceptance. A source-only increment can finish while its phase remains pending. No phase is “Verified and accepted” from screenshots, file presence or synthetic doubles alone.

| Phase | Scope and implementation order | Dependencies and decisions | Acceptance criteria |
| --- | --- | --- | --- |
| 1 — Foundation and Security | Authentication; users/roles; action and warehouse permissions; company settings; audit recording; preserve test isolation. First design account lifecycle and access matrix, then implement approved slices. | Q02/Q03/Q05/Q29/Q30; preserve regional baseline; Track B for persistence/runtime acceptance. | Approved account lifecycle works including logout/recovery/disable paths; unauthorized routes and Livewire actions deny access; warehouse scope is tested; settings validation and audit behavior match policy; current Default results and separately approved infrastructure/connectivity/migration evidence recorded. No old test result substitutes for current evidence. |
| 2 — Master Data | Categories, brands, products, units/conversions, warehouses, customers, suppliers, COA master and opening-balance preparation. Build identities before references and transactions. | Phase 1 permission contracts; Q07–Q10/Q14/Q19/Q33/Q34/Q37/Q38/Q39. | Approved create/update/deactivate and scoped list/search flows; item code uniqueness and no reuse; explicit unit rules; referential/validation errors tested. Opening datasets reconcile and receive separate approval before posting in Phases 3/4. No silent conversion or invented balance. |
| 3 — Accounting | COA behavior; cash/bank; posting/reversal engine; DV, CV, JV, contra; account transfers; AIT; expenses/discounts; account ledger and trial balance. | Phase 2 account/party masters; Q07–Q13/Q16–Q18/Q22/Q27–Q30/Q34/Q39. | Approved voucher examples balance exactly; account transfers do not duplicate value; period controls, retries, concurrent numbering and reversals work; ledger/trial balance reconcile to posted sources and signed-off openings. AIT, DV software entries and discounts have approved account treatment before use. |
| 4 — Inventory | Opening stock; immutable movement ledger; adjustments; dispatch/in-transit/receipt transfers; valuation; enforce no negative stock; low-stock alerts; warehouse reports. | Phase 2 items/units/warehouses; Phase 3 for valued opening/stock journals; Q07/Q08/Q19–Q23/Q29/Q30/Q33/Q36/Q37/Q39. | Quantity conservation across source/in-transit/destination including partial receipts; no negative stock under simultaneous posting; authorized discrepancy/correction paths; approved costing examples and GL reconciliation; no unassigned data leakage; alert threshold behavior agreed. |
| 5 — Purchase | Purchase entry and supplier invoices; vehicle rent/additional charges; discount; purchase return; supplier due/payment; purchase reports. | Accepted accounting/inventory contracts; Q14–Q18/Q21/Q22/Q27/Q28/Q38. | Approved bill totals and allocation examples reconcile to stock, AP and GL; receipt/invoice timing, returns, charges and payments are linked; partial/repeated/reversed operations do not duplicate stock or due. |
| 6 — Sales | Sales entry; previous/current customer due; discount; receipt; payment adjustment; delivery permission/approval; return; sales reports. | Phases 3/4 and master data; Q14–Q18/Q21/Q22/Q24/Q25/Q29/Q35/Q38/Q39. | Approved scenarios reconcile revenue/COGS/stock/receivables; prior/current due and allocations remain traceable; delivery eligibility is evaluated server-side using approved formula and current state; concurrent receipts/deliveries and returns cannot over-release or double-allocate. |
| 7 — Reports and Dashboard | P&L, Balance Sheet, Cash Flow, Day Book, GL, customer/supplier ledgers, stock/warehouse/due reports, management dashboard. | Posted sources from Phases 3–6; Q11/Q13/Q30/Q33/Q37. Basic reconciliation reports accompany their source phases. | Each report has an approved definition, cutoff, filters and permission scope; representative totals reconcile to ledgers/openings; reversals, periods and empty states are correct; dashboard totals agree with source reports. |
| 8 — Advanced Features | Extend approval workflows, user-wise permissions and audit history; notifications; Excel/PDF export; backup/restore operation tooling. | Foundational controls already active; Q02/Q03/Q26/Q29–Q33/Q36. Commission remains conditional, not silently added. | Approved approval/delegation rules preserve separation of duties; exports enforce scope and protect sensitive fields; notifications are authorized and reliable; backup access and a separately authorized restore drill meet approved recovery objectives. |
| 9 — Final QA and Deployment | Full regression/security review; performance; staging then production; backup strategy; online access; user/operator documentation and training. | Accepted module gates, approved hosting and operations; Q31–Q33/Q40. | Critical end-to-end examples and access/concurrency tests pass; performance meets agreed workload; HTTPS/secret handling/error behavior verified; backup restore and release rollback rehearsed; owner signs off user acceptance and operations evidence. |

Dependency exceptions are deliberate: deny-by-default permissions, approval enforcement and audit recording start in Phase 1 and precede every posting feature; Phase 8 adds richer workflow/UI, not the first security controls. Backup/recovery design starts before persistent data exists, although tooling and drills finish later. Phase 2 opening balances are capture/validation design, not independent financial or stock postings. Financial openings post through Phase 3; stock openings through Phase 4 with accounting reconciliation. Inventory quantity-only design can advance before accounting execution, but valued stock acceptance cannot.

## 6. Database design milestones

1. **D1 — Access/settings:** approve account lifecycle, permission/warehouse assignment model, single-company settings and audit event contract. Retain infrastructure migrations; review session/reset behavior rather than creating duplicate user tables.
2. **D2 — Masters:** approve entity identities, uniqueness/normalization/deactivation, party relationships, units and confirmed conversions. Draft ERD and constraints, then migration/model source after scope approval. No stock balance column becomes authoritative by convenience.
3. **D3 — Accounting:** approve COA, voucher/line/source/reversal relationships, opening cutoff, decimal scales, numbering and periods. Design concurrency/atomicity and exact examples before implementation.
4. **D4 — Inventory:** approve movement/source/warehouse model, transfer stages, in-transit representation, costing and adjustments. Specify locking/order and historical negative-stock handling before transactional code.
5. **D5 — Trade and settlement:** approve invoice/line/receipt/payment/return/delivery links, charge allocation, AIT, due allocation and cross-ledger transactions. Avoid duplicating opening dues as sales/purchases.
6. **D6 — Reporting/operations:** indexes based on approved queries and volumes, retention, scoped exports and backup/restore design. Optimize only with measured workloads.

At each milestone capture the approved rule IDs, constraints, lifecycle, failing examples and expected reconciliation. Migration source review is not evidence a schema exists or migrates successfully. No timestamp/decimal/role assumption should be hidden in a migration default.

## 7. UI milestones and immediate deliverable

Reuse the existing navigation/empty states. Preserve preview labels until data and permissions are implemented. Proposed UI sequence: foundation account screens → scoped master lists/forms → voucher entry/review → warehouse stock/transfer stages → purchase/sales workflows → reconciled reports → administration/export/operations tools. Include validation errors, denied/empty/loading states, keyboard behavior, responsive layouts and accessible labels in each slice. The present bilingual preview is not approval of the final language policy (Q41).

**Recommended next increment: Phase 1A — authentication screen source and access contract.** Separately approve a narrow, database-independent deliverable: login/logout/recovery/disabled-account screen designs and reusable Blade fields/errors using the existing shell; a documented account/action/warehouse matrix with UNDECIDED cells; and synthetic test cases for confirmed presentation and denial rules. Do not invent credentials, public registration, MFA policy, permission grants or a working login claim. Ask Q02/Q03/Q05 only as their decisions become necessary. This increment must produce reviewable screen/source artifacts, not another open-ended guard-hardening cycle.

Its source acceptance: existing preview components reused; no DB call, persistence, live email, credential dependency or new framework introduced; ambiguous actions visibly pending/disabled; scenarios map to requirements; no real data exposed. Browser/build/test execution requires separate approval. After Q02/Q03/Q05 are approved, Phase 1B can implement actual authentication and policy source with runtime acceptance deferred to the isolated harness. Source work on independent Phase 2 identities may be separately approved without pretending Phase 1 has passed.

## 8. Security and testing strategy

Preserve exact-target/port-5432 rejection, explicit integration opt-in, cached-config refusal, Default environment isolation, macro/SQL/schema/callback/event/connection restrictions and the fixed no-argument launcher. Ordinary tests must not silently connect or migrate. Current guard SQL policy applies to caller probes only, not exported PDO or all initialization SQL. Reflection, arbitrary PHP, independent clients/processes and retained handles are outside the wrapper's security boundary.

| Verification lane | Intended evidence | Limits/gate |
| --- | --- | --- |
| Static review | Trace requirements to code and tests; review schemas, policies, decimal/state contracts and dependency versions | No syntax/runtime/database success claim. Current task used this lane only. |
| Default, database-free | Approved pure calculations, isolated permission logic, preview/foundation tests and synthetic safety regressions | Separate execution approval; review compiled views/logs/cache/temp/subprocess effects. Database-free is not filesystem-write-free or a PHP sandbox. |
| Restricted connectivity | Existing exact `SELECT 1 AS ready` and `SHOW TIME ZONE` caller probes | Track B approval and restricted role first; test checks configured driver/name, readiness/timezone, not actual cluster identity/ownership/privileges. No migrations or transactional tests. |
| Disposable PostgreSQL integration | Constraints, foreign keys, transactions, locks, numbering/idempotency, authentication persistence, concurrent posting, rollback, report reconciliation | Separate harness and approval; separate provisioning/migration/application-test roles; never relax the connectivity guard to reuse it. |
| User acceptance/operations | Sanitized real-world examples, role-by-role browser flows, reports, exports, performance, restore and deployment | Approved fixtures/expected results and staging infrastructure; owner/administrator signoff. |

Business tests must exercise failures and reversals as well as success: forged warehouse IDs, direct action calls, mass assignment, out-of-scope exports, repeated submits, simultaneous stock withdrawals, failed multi-ledger posts, closed periods and incorrect precision. Do not write expected values from guessed formulas. Synthetic PDO/macro tests cannot establish real role privileges or server isolation.

## 9. Track B and deployment gates

Require administrator evidence for separate cluster/data/WAL/tablespaces, service identity/ACLs, service-to-process-to-listener mapping, an approved available non-5432 port, loopback binding, configuration/includes/overrides and authentication rules, firewall/NAT/proxy exclusion and no production credentials/data/fallback. **55432 remains unapproved.** Older service/PID/listener observations supplied in conversation are not a fresh infrastructure inspection.

Separate a non-login owner, controlled provisioning/migration authority, restricted non-owning connectivity login `shade_erp_test`, and future application-test role as needed. Verify effective privileges, PUBLIC grants, role membership/SET ROLE routes and production exclusion independently. Do not use production connections to prove isolation. Full infrastructure approval precedes separately authorized provisioning; connection execution is a later gate.

Deployment remains proposed: Windows/Laragon development and an owner-selected Linux VPS/cloud production target. Verify actual runtime compatibility at release time; do not reuse old version recommendations as current support certification. Serve only `public/`, use HTTPS, private secrets, debug off, least-privilege service/DB accounts and scoped storage. Separate dependencies/builds, environment initialization, key initialization, migrations, asset publication and application startup. Never regenerate an existing key or run sample seeding as routine setup.

Before production: approve workload/SLO, RPO/RTO, backup encryption/access/retention, restore destination and runbooks; rehearse staging migration and recovery, then approve a release window and responsible operator. Restore tests must use a separately approved destination. Rollback planning must distinguish code rollback, forward database repair and full restore; destructive down-migrations are not a universal recovery plan. Track B's disposable-cluster cleanup must verify exact service/path identity and require separate deletion authorization.

## 10. Delivery discipline and risk control

For each increment: select module and question gates → obtain only necessary business answers → approve exact scope → implement source → independent static review → separately authorized appropriate verification → record evidence and owner decision. Report changed files, limits and next dependency. Keep work small enough to review; avoid speculative tables, generic workflow engines and new dependencies before a concrete need.

Critical risks: absent authentication/authorization; unresolved financial/valuation formulas; duplicate opening/settlement effects; concurrent overselling/double-posting; permission leakage through reports/exports; use of previews or historical tests as acceptance; unverified infrastructure; source guards mistaken for a sandbox; stale instructions causing unwanted setup/cache/key/database operations. Address these at their phase gates, without blocking unrelated UI and pure-source work.

Progress measures are accepted decisions, reviewed source slices, scenarios with expected outcomes, recorded authorized test results and accepted workflows—not file counts or percentage-complete guesses. No schedule or staffing commitment is invented. Maintain module status and question references as each separately approved stage finishes.
