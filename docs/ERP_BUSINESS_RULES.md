# Shade ERP — ERP Business Rules

Baseline: 2026-11-11. **Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** Confirmed requirements below are requirements, not claims of implementation. No financial formula, rate, privilege or infrastructure approval is inferred from a module name.

## Evidence and precedence

- **S1 — Latest owner request:** Complete Project Roadmap & Implementation Planning supplied in this conversation. Confirms full module scope and controlled nine-phase development with independent source/infrastructure tracks.
- **S2 — Existing confirmed baseline:** [BUSINESS_RULES.md](BUSINESS_RULES.md), especially the owner-selected 2026-10-21 baseline, and [OPEN_QUESTIONS.md](OPEN_QUESTIONS.md). Preserve partial answers and all remaining questions.
- **S3 — Earlier project decisions:** [PRD.md](PRD.md), [REQUIREMENT_TRACEABILITY.md](REQUIREMENT_TRACEABILITY.md) and [ARCHITECTURE.md](ARCHITECTURE.md), read with their historical scope limitations.
- **S4 — Current source:** `config/app.php`, `config/business.php`, `config/database.php`, routes, views and tests. Configuration or preview columns do not independently create business requirements.

S1 supersedes earlier optional accounting/trade scope and inventory-first scheduling. S2's confirmed inventory/access rules remain in force. Proposed role names, screen columns and database candidates are not approved permissions or schema decisions. Where details conflict or are absent, use UNDECIDED and the linked question rather than guessing.

## Confirmed company and platform requirements

| Rule ID | Requirement | Evidence / remaining boundary |
| --- | --- | --- |
| BR-01 | One company, multiple warehouses directly under it; no initial branches or multi-company scope. | S1/S3. Warehouse metadata and assignments Q05/Q38. |
| BR-02 | Online access from different locations. | S1/S3. Hosting, availability, users and workload Q31. |
| BR-03 | Laravel 13, PHP 8.3 baseline, Livewire 4, Blade, Tailwind, PostgreSQL; modular monolith. | S1. Installed package metadata is recorded in the master plan; no new framework/dependency authorized. |
| BR-04 | BDT, Asia/Dhaka, display `d-m-Y`, fiscal year 1 July–30 June. | S1/S3; source defaults S4. Timestamp/cutoff and close rules Q11/Q37. |
| BR-05 | Email/password authentication required. | S3. Registration/provisioning, recovery, disable, MFA and session policies Q02. |
| BR-06 | Server-side authorization and validation; explicit action and warehouse scope; protect mutations, reads and exports. | S1/S2/S3. Detailed matrix Q03/Q05. |
| BR-07 | Money must use exact decimal storage/arithmetic; no floating-point financial calculation. | S1/S2. Price/money/quantity scales and rounding Q07/Q08. |
| BR-08 | Posted financial history is immutable through ordinary editing/deletion; corrections must be authorized and traceable. | S1/S2. Posting/correction/period mechanics Q11/Q12/Q22/Q30. |
| BR-09 | Stock must be traceable through a ledger; transfers conserve quantity. | S1/S2. Costing and detailed lifecycle remain undecided. |

## Confirmed inventory and access baseline

| Rule ID | Requirement | Unresolved limits |
| --- | --- | --- |
| BR-10 | Every item requires code, name and stockkeeping unit. Codes are company-wide, case-insensitive unique; a deactivated code cannot identify a different item. Duplicate names are allowed. | Code generation, normalization, reactivation, types and variants Q19/Q33/Q38. |
| BR-11 | Item-list quantity means current on-hand for that item in the selected warehouse. Transaction quantities mean that transaction/stage's movement. | Eligible events, labels, cutoff and historical meaning Q19/Q20/Q37; no consolidated visibility granted. |
| BR-12 | Initially one stockkeeping unit per item. Alternate units require demonstrated need and confirmed conversion ratios. | Exact units/ratios, fractional handling and historical conversion changes Q07/Q19. No assumed carton/pack size. |
| BR-13 | Do not silently round quantities that exceed approved precision. | Actual scale, limits and conversion rules Q07/Q08/Q19. |
| BR-14 | Transfers have dispatch and receipt stages: dispatch reduces source on-hand and increases in-transit; receipt reduces in-transit and increases destination on-hand. | Stage actors, posting dates, valuation/ownership, overreceipt and cancellation Q23. |
| BR-15 | Partial receipt leaves the remainder in-transit. Do not automatically write off shortage or loss. | Discrepancy investigation, resolution/approval and valuation Q20/Q23. |
| BR-16 | Negative stock is prohibited. | Concurrent, historical/backdated and reversal checks Q20; no implied exception. |
| BR-17 | Approval and posting are distinct. Self-approval is prohibited, with no selected exception. | Actor/participant definitions, thresholds, delegation and stage permissions Q03/Q29. |
| BR-18 | Posted stock movements cannot be silently changed or deleted; authorized linked correction/reversal is required. | Reasons, stock/cost/date consequences and approvals Q20–Q23/Q30. |
| BR-19 | Opening stock is supported by warehouse/item evidence and effective date, with a separate approver. | Cutover standard, quantity/cost, approver and corrections Q19/Q39. |
| BR-20 | Warehouse Manager, Storekeeper and Read-only User have assigned-only basic viewing, not implied company-wide access. | Multiple assignments, assignment administration and mixed roles Q03/Q05. |
| BR-21 | Basic view is warehouse name/identifier, item identity/unit, on-hand or movement quantities/dates and plain document references. | Exact item/date fields Q19/Q33/Q37. Plain reference does not grant source-document access. Cost, valuation, audit and reports require separate decisions. |
| BR-22 | An otherwise authorized transfer initiator may see an unassigned destination's name/identifier only during destination selection. | No destination stock, cost, audit or operational permission; later shared transfer view Q03/Q05/Q23. |
| BR-23 | Read-only User cannot perform business mutations or approvals, manage products/warehouses or export/download business data. | Personal-security and mixed-role behavior Q02/Q03. Role labels never imply additional privileges. |
| BR-24 | Warehouse assignment, transfer participation or role membership alone does not authorize an action. | Storekeeper mutation rights, Warehouse Manager operations, reporting/valuation/export rights all require explicit approval Q03/Q05/Q33. |

Costing method is **UNDECIDED**. Multiple warehouse assignments are a review preference pending detailed policy, not an implemented or unrestricted entitlement. Audit recording is required for traceability but does not confer audit viewing.

## Confirmed module requirements with unresolved mechanics

| Rule ID | Required capability | Do not infer |
| --- | --- | --- |
| BR-25 | Categories, brands, products, warehouses, customers, suppliers and COA masters; units/conversions as applicable. | Mandatory brand/model, category depth, party sharing or additional units without Q14/Q19/Q38 answers. |
| BR-26 | Opening balances and opening stock. | Opening dues counted again as new invoices; opening financial/stock balancing accounts or cutover rules Q10/Q17/Q19/Q39. |
| BR-27 | Cash/bank accounts; Debit, Credit, Journal and Contra Vouchers; account-to-account transfers. | Account mappings, fees, timing, journal lines, permitted debit/credit combinations or equivalence of contra and transfers Q10/Q12/Q28. |
| BR-28 | AIT adjustments with plus/minus handling. | Meaning of signs, tax base, rate, legal treatment, recoverability, accounts or remittance rules Q27. Accounting/tax owner must provide applicable evidence. |
| BR-29 | Expenses, discounts and vehicle rent/additional charges on bills. | Calculation order, tax treatment, allocations to inventory/expense, supplier/customer liability or whether every bill has a charge Q16/Q28. |
| BR-30 | Software product entries recorded through Debit Voucher. | Whether this is purchased software, a license, inventory, service, expense or asset; stock movement or debit/credit treatment Q34. |
| BR-31 | Purchase entry, supplier invoice, return, due, payment and purchase reports. | Receipt vs invoice posting timing, approval, partial payment, return cost or default allocation Q14–Q18/Q21/Q22. |
| BR-32 | Sales entry, previous/current due, discounts, customer receipts, payment adjustments, returns and sales reports. | Due formula, brought-forward date, receivable allocation, credit note/refund or cancellation behavior Q14–Q18/Q21/Q22/Q39. |
| BR-33 | Delivery permissions/approvals involving receipts, payments or percentage adjustments. | Any percentage, denominator, eligible payment definition, overpayment/credit treatment, override or release timing Q24/Q25/Q29/Q35. |
| BR-34 | Account ledger, trial balance; P&L, Balance Sheet, Cash Flow, Day Book, GL, customer/supplier/stock/warehouse/due reports and dashboard. | Cash/accrual basis, report layout, mappings, date/cutoff, KPI or viewer rights Q10/Q11/Q13/Q33/Q37. |
| BR-35 | Low-stock alerts, approval workflows, user-wise permissions, audit history, notifications, Excel/PDF exports and backup/restore. | Alert thresholds/channels, delegation, export entitlements, retention or recovery objectives Q03/Q29–Q33/Q36. |
| BR-36 | Controlled phases, security/regression/performance review, production deployment, online access checks and user documentation. | Automatic execution approval or completed acceptance from static review. |

Commission/collection beyond the specified receipts/payments remains a conditional historical investigation topic (Q25/Q26), not an extra silently approved module. External integrations/imports and migration tooling need explicit scope (Q33).

## Engineering proposals — not approved business defaults

The following proposals support confirmed constraints and require phase-specific review before implementation:

- Application services own posting transactions; preserve source links and idempotency keys/uniqueness. Purchase/Sales call shared stock/accounting services rather than maintaining independent balance logic.
- Ledger-derived balances, with optional rebuildable summaries only after justified measurement. Financial and stock reports reconcile to posted sources.
- Draft/review/post/reverse state machines, period locks, correction chains and account dimensions depend on approved lifecycle rules. The state names are candidates, not a selected workflow.
- PostgreSQL foreign keys, uniqueness/check constraints and concurrency protection complement application rules. Exact columns, keys and decimal scales await design gates.
- Reuse the preview shell; add real access checks before real data. Disabled filters/columns and visual layouts do not select business formulas or visibility.
- Proposed initial role names remain Super Admin, Admin, Warehouse Manager, Storekeeper and Read-only User. Do not seed rights, use a blanket administrative bypass or combine role grants until Q03 is approved.

## Execution constraints and unresolved decisions

Preserve the three distinct verification lanes: database-free Default; explicitly authorized restricted PostgreSQL connectivity; future disposable migration/integration harness. A different port/name is not infrastructure isolation. Port 5432 is prohibited for testing; 55432 is not approved. No production credentials/data/fallback. No live database, role privilege or server identity has been proven in this planning task.

The wrapper's two caller-issued probes are `SELECT 1 AS ready` and `SHOW TIME ZONE`. Source comments and strict config distinguish fixed connector timezone/search-path initialization from those probes. Raw PDO/PDOStatement handles, independent clients, arbitrary PHP and external processes are not sandboxed by the guard. Do not derive infrastructure safety from these restrictions.

All unanswered details remain in [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md). Record each future answer with decision owner/date, accepted examples, affected rule/schema/test references and superseded text. Do not close a whole question when only a direction is confirmed.
