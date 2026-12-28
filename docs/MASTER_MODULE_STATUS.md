# Shade ERP — Master Module Status

Baseline: 2026-11-11, current filesystem source inspection plus explicitly attributed owner-supplied history. **Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** No tests, builds, application commands or database operations ran for this inventory.

## Classification rules

| Status | Meaning |
| --- | --- |
| Not started | No functional implementation found in inspected paths; requirements/design can exist. |
| Partially implemented | Some source functionality exists, but essential workflow pieces are missing. |
| Implemented but unverified | Source exists for the named narrow component; current execution/acceptance is not established. |
| Independently reviewed | Named scope received independent review, with static/runtime scope explicitly stated. This is not acceptance. |
| Verified and accepted | Current authorized verification evidence and explicit acceptance exist for the named scope. No module receives this status here. |

Statuses below apply to the named capability, not to a whole phase inferred from one component. Source-only planning does not upgrade implementation status. Required scope and rule certainty are separate dimensions.

## Foundation and existing artifacts

| Capability | Status | Evidence and remaining work |
| --- | --- | --- |
| Laravel foundation/bootstrap | Implemented but unverified | `bootstrap/app.php`, providers, base Controller and configs; health path configured. Current runtime/HTTP/build/platform evidence pending. |
| Regional defaults | Implemented but unverified | `config/app.php`, `config/business.php`, PostgreSQL timezone config and smoke assertions: Asia/Dhaka, BDT, d-m-Y, July. No settings management workflow. |
| Authentication | Partially implemented | User model hashed password cast; auth config and user/reset/session migration. No application login/logout/recovery/account-disable flows. |
| Users and roles | Partially implemented | User persistence scaffold only; no user administration, role schema or role assignment workflow. |
| Permissions/warehouse scope | Not started | No application policies, Gates, warehouse authorization middleware or business action implementation found. Proposed role names confer no rights. |
| Company settings management | Partially implemented | Regional config exists; no company/settings entity, management screen, validation or audit workflow. |
| Audit logging/history | Not started | No application audit persistence or authorized history UI. Preview Stock History is not audit implementation. |
| Default launcher/Composer remediation | Implemented but unverified | `tests/run-default.php` fixes configuration/suite and rejects arguments. `composer.json` retains test/dev/discovery/uninstall only; no setup/key/migration/publication hook remains in inspected script map. |
| Environment/managed connection safety | Implemented but unverified | Full `tests/TestCase.php` and isolation tests read; controlled Default environment, cache refusal, target/connection/query/schema/event restrictions exist. Runtime and independent-client containment not proven. |
| Macro restrictions and Step 3D regressions | Independently reviewed | Owner supplies Step 3C/3D static PASS history; current code has six API overrides and 56-case provider with registry/counter assertions. This review did not run or independently recertify them. |
| Restricted PostgreSQL connectivity test | Implemented but unverified | Exact readiness/timezone probes in `DatabaseConnectivityTest.php`; configured name/driver checks. No actual server/login identity or privilege proof. Execution BLOCKED. |
| Dedicated test infrastructure | Not started | Owner reports no established separate cluster. Administrator approval, port and isolation evidence incomplete; no fresh OS/DB inspection here. |
| Disposable migration/integration harness | Not started | No separate approved harness in inspected tests. Connectivity guard cannot be repurposed for write tests. |
| Preview shell/navigation | Implemented but unverified | Four public GET/HEAD views, shared layout/components and responsive CSS/JS. No new browser verification; no business data or working forms. |
| Foundation/safety test source | Implemented but unverified | PHPUnit Default excludes connectivity; smoke/regression source exists, with synthetic subprocess/PDO fixtures. Current results absent. |

## Business module register

| Phase | Module/capability | Status | Source boundary or next prerequisite |
| --- | --- | --- | --- |
| 2 | Product categories | Not started | No model/migration/workflow; approve taxonomy. |
| 2 | Brands | Not started | Brand column/filter preview only; no master behavior. |
| 2 | Products | Partially implemented | Static Products list layout only; no records, CRUD, validation or code uniqueness enforcement. |
| 2 | Units and conversions | Not started | Unit column only; conversion ratios and precision unapproved. |
| 2 | Warehouses | Partially implemented | Static directory layout only; no warehouse entity, assignment or scoped CRUD. |
| 2 | Customers | Not started | Party identity/contact/privacy decisions required. |
| 2 | Suppliers | Not started | Party model and validation decisions required. |
| 2/3 | COA master and account behavior | Not started | Approve chart hierarchy, types, dimensions and posting constraints. |
| 2/3 | Financial opening balances | Not started | Capture/cutover/reconciliation policy and ledger required. |
| 3 | Cash and bank accounts | Not started | Account mapping and reconciliation policy required. |
| 3 | Debit Voucher, including software product entries | Not started | DV meaning and software transaction accounting treatment unresolved. |
| 3 | Credit Voucher | Not started | Voucher lifecycle and posting examples needed. |
| 3 | Journal Voucher | Not started | Allowed postings/approvals/corrections needed. |
| 3 | Contra Voucher | Not started | Contra vs transfer semantics and duplicate prevention needed. |
| 3 | Account-to-account transfers | Not started | Source/destination accounts, fees/timing and authorization needed. |
| 3 | AIT adjustments (+/-) | Not started | Sign meaning, basis, rates, evidence and accounts unresolved. |
| 3 | Expenses and discount accounting | Not started | Classification, calculation order and posting treatment unresolved. |
| 3 | Account ledger, trial balance | Not started | Balanced posted journals and openings required. |
| 3 | Financial posting/reversal/period controls | Not started | Immutable-history requirement confirmed; no engine/schema. |
| 4 | Opening stock | Not started | Warehouse/item cutover, quantities, cost and independent approval needed. |
| 4 | Stock ledger/history | Partially implemented | Static Stock History layout only; no movement ledger or balance computation. |
| 4 | Stock adjustments | Not started | Reasons, actors, dates, approvals and valuation needed. |
| 4 | Warehouse transfers | Not started | Two-stage rule confirmed; stage permissions/discrepancies unresolved. |
| 4 | Stock valuation | Not started | Costing method not selected. |
| 4 | Negative-stock enforcement | Not started | Prohibition confirmed; concurrency and historical checks not implemented. |
| 4 | Low-stock alerts | Not started | Threshold/scope/recipients unresolved. |
| 4/7 | Warehouse and stock reports | Not started | Preview tables do not aggregate ledger data or authorize reports. |
| 5 | Purchase entry and supplier invoices | Not started | Invoice/receipt lifecycle and stock/AP/GL integration needed. |
| 5 | Vehicle rent and other bill charges | Not started | Allocation and accounting treatment unresolved. |
| 5 | Purchase discounts | Not started | Basis/order/rounding needed. |
| 5 | Purchase returns | Not started | Original links, valuation and due reversal rules needed. |
| 5 | Supplier due and payments | Not started | Opening and payment allocation rules needed. |
| 5 | Purchase reports | Not started | Purchase/settlement posted sources required. |
| 6 | Sales entry | Not started | Pricing, lifecycle and ledger dependencies required. |
| 6 | Customer previous/current due | Not started | Cutover and allocation semantics unresolved. |
| 6 | Sales discounts | Not started | Pricing/discount/tax order unresolved. |
| 6 | Customer receipts and payment adjustments | Not started | Settlement, reversals and allocation rules unresolved. |
| 6 | Delivery permission/approval | Not started | Receipt/payment/percentage formula not supplied. |
| 6 | Sales returns | Not started | Stock/cost/receivable/revenue reversal policy needed. |
| 6 | Sales reports | Not started | Posted sales/settlement and scoped report definitions needed. |
| 7 | P&L, Balance Sheet, Cash Flow | Not started | Basis, period/close and ledger mappings required. |
| 7 | Day Book and General Ledger | Not started | Posted journal source and report definitions needed. |
| 7 | Customer/Supplier Ledgers and Due Reports | Not started | Traceable openings and allocations required. |
| 7 | Management dashboard | Partially implemented | Static navigation/empty-state dashboard only; no metrics. |
| 8 | Advanced approvals and user-wise permissions | Not started | Foundational controls must precede transactions; richer delegation/overrides later. |
| 8 | Notifications | Not started | Events/channels/recipients/retries unresolved. |
| 8 | Excel/PDF exports | Not started | Formats, fields and scoped export authorization unresolved. |
| 8/9 | Backup/restore operation | Not started | Documentation intent only; no approved targets or restore evidence. |
| 9 | Full ERP QA/security/performance acceptance | Not started | Foundation tests are not full ERP coverage. |
| 9 | Production deployment and online access verification | Not started | No deployment established by current evidence; host/runtime/operations unresolved. |
| 9 | User/operator documentation and training | Partially implemented | Developer/setup/design docs exist; no implemented-workflow user manual or training acceptance. |

## Inventory provenance and inspection limits

Enumerated `app/`, `routes/`, `database/`, `resources/views/`, `tests/` and `docs/`. Read application models/controller/provider; bootstrap; routes; auth/business/app/database config; all three migrations; factory/seeder; Composer/package/PHPUnit metadata and launcher; all test classes; relevant preview layout/screens/components; all existing planning/security/setup/review documents and README. CSS/JS were inspected for preview structure/behavior, not audited as a complete frontend security review. `vendor/composer/installed.php` was read as metadata, not executed. No package API implementation is introduced by these documents.

No real environment file, database file or credential store was read. `database/database.sqlite` was encountered by filename only and was not opened or used. No live schema, services, listeners, framework route registration, browser behavior, Git state or deployed environment was queried. Absence findings are limited to the inspected repository paths, not external installations. This is a planning inventory, not a renewed exhaustive vendor/security audit.

## Reconciliation and architectural risks

| Finding | Current disposition |
| --- | --- |
| PRD/older roadmap/traceability still say inventory first and accounting/trade optional | Latest supplied nine-phase scope governs this master plan. Preserve old docs; later authorized editorial update can link to the new baseline. |
| LOCAL_SETUP/SECURITY/TEST_PLAN/PHASE_1_REVIEW contain stale claims about missing environment containment, SQL restrictions or risky Composer setup | Current source has Default isolation, exact probe policy and removed setup hooks. Historical statements are not current instructions; raw-handle/infrastructure limitations remain. Do not rewrite historical reports in this task. |
| Generic welcome/example artifacts overlap foundation work | Preserve now. Reuse actual preview components; propose targeted cleanup only with approval and replacement coverage. |
| `config/database.php` normal PostgreSQL fallback uses 5432 | Application config is not a test-target approval. Default test profile uses blank connection details and denial; integration explicitly rejects 5432. No standalone migration safety guarantee follows from test guards. |
| Preview routes have no auth gate | Appropriate only for current non-data preview. Never attach sensitive data or mutations before authentication and server authorization. |
| Factory/seeder are scaffold fixtures | Never use sample provisioning as production user setup. |
| Test guard complexity and private/internal test runner dependencies | Re-review affected interfaces on dependency changes. No dependency upgrade authorized; additional guard work needs a concrete defect, not speculative redesign. |
| No current runtime evidence; infrastructure missing | Keep status pending, segregate Track A source progress from Track B acceptance. |

Update this register only against named evidence: file/source review, independently scoped review decision, authorized runtime results and owner acceptance. Never infer an accepted business module from a passing foundation test.
