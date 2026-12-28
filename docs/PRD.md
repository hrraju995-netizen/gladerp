# Product requirements document — confirmed scope through Phase 1

## Current scope precedence — 2026-11-11

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** The [master implementation plan](MASTER_IMPLEMENTATION_PLAN.md), [ERP business rules](ERP_BUSINESS_RULES.md) and [current question register](ERP_OPEN_QUESTIONS.md) supersede the earlier inventory-first sequencing and optional accounting/purchase/sales/reporting scope below. Those modules are now required; detailed rules and acceptance examples remain unresolved. One company, multiple warehouses, online access, the modular Laravel/Livewire/Blade/Tailwind/PostgreSQL architecture and Bangladesh regional settings are preserved.

The remaining sections are the historical Phase 0/1 requirements baseline. Their role proposals, candidate capabilities and foundation implementation wording are not permission grants or acceptance. Current source uses PHPUnit; the historical Pest preference is not an instruction to change dependencies. No business module is authorized by this editorial correction.

## Purpose and evidence

“Shade ERP” is the project name. The Phase 0 prompts and subsequent Phase 1 decisions are the current requirements. The company operates one online application, accessible from different locations, with multiple warehouses. Inventory and Warehouse Management is the first business module after the foundation. Detailed operational workflows and sample documents have not yet been supplied. Source identifiers appear in [REQUIREMENT_TRACEABILITY.md](REQUIREMENT_TRACEABILITY.md).

## Confirmed requirements

- Use a modular Laravel monolith with Livewire, Blade, Tailwind CSS, PostgreSQL, and Git. Select a current stable Laravel release only after checking compatibility with the deployment PHP runtime. Use Pest if compatible with the new repository; otherwise its established framework.
- Enforce server-side authorization, validation, relational integrity, and transaction boundaries. Protect company data, exports, and user input.
- Store money as PostgreSQL `NUMERIC`/`DECIMAL` with documented precision and scale; never calculate finances with floating point values.
- Preserve posted financial history through an approved correction or reversal flow. Trace inventory through a stock ledger and preserve quantity in transfers.
- Define business settings and rules only after confirmation. Test critical rules and workflows. Document phases and stop after the assigned phase.
- Use one company with warehouses belonging directly to it. There are no separate branches in the initial release.
- Use BDT, Asia/Dhaka, DD-MM-YYYY display dates, and a fiscal year from 1 July through 30 June. Use email-and-password authentication; initial proposed roles are Super Admin, Admin, Warehouse Manager, Storekeeper, and Read-only User. Exact permissions remain open.

## Candidate capabilities requiring confirmation

On 2026-10-21 the owner authorized documenting the [selected business-rule baseline](BUSINESS_RULES.md#owner-selected-documentation-baseline--2026-10-21): item identity, on-hand display, two-stage transfer effects, partial receipts, negative-stock prohibition, posted-history protection and limited access boundaries. The table below still identifies areas requiring complete specifications; selected directions are partial answers, not implementation authorization. Costing, precision, detailed permissions and exception handling remain UNDECIDED.

| Capability | Status | Dependency before implementation |
| --- | --- | --- |
| Single company, warehouses, users and roles | Company and warehouses confirmed; role permissions and warehouse access unknown | Q02–Q05 |
| Fiscal years, BDT, document numbering | Calendar and currency confirmed; precision, rounding and numbering unknown | Q07–Q09 |
| Accounting, opening balances, profit and loss | Investigation topic only | Q10–Q13 |
| Purchasing, pricing, supplier dues and payments | Investigation topic only | Q14–Q18 |
| Sales, pricing, customer dues and receipts | Investigation topic only | Q14–Q18 |
| Inventory and Warehouse Management | Confirmed as first business module after foundation; costing, stock and transfer rules remain open | Q19–Q23 |
| Delivery, collection, commission, AIT/deductions, rent/expenses | Investigation topics only | Q24–Q28 |
| Approvals, audit, reports, exports and operational recovery | Design requested; detail unknown | Q29–Q33 |

Phase 1 is restricted to repository and application foundation. Inventory implementation requires a separate review after its rules are confirmed.

## Users and outcomes

User personas, workflows, success measures, reports, acceptance examples, and migration needs have not been supplied. Obtain representative documents, sample calculations, and role-by-role actions before writing module acceptance tests.

## Scope and acceptance

Phase 0 delivered the audit and provisional design. Phase 1 foundation is implemented; review results and local setup limitations are recorded in PHASE_1_REVIEW.md. Inventory implementation requires approval and resolution of the relevant questions in [OPEN_QUESTIONS.md](OPEN_QUESTIONS.md).
