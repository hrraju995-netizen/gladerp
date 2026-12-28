# Implementation roadmap — Phase 1 pending verification

## Current planning authority — 2026-11-11

Use [MASTER_IMPLEMENTATION_PLAN.md](MASTER_IMPLEMENTATION_PLAN.md) for the current nine-phase order: Foundation/Security → Master Data → Accounting → Inventory → Purchase → Sales → Reports/Dashboard → Advanced Features → Final QA/Deployment. Accounting, purchase, sales and reporting are required scope; their mechanics remain subject to owner decisions in [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md).

The table and sequencing statements below are preserved as the **historical inventory-first baseline**, including its former phase numbers and optional scope. They do not override the master plan. Authentication/access work now belongs to expanded Phase 1; independent source work requires separate slice approval while database execution remains blocked by infrastructure evidence. Source completion, static review, runtime verification and owner acceptance are distinct. The dated [module-status register](MASTER_MODULE_STATUS.md) is evidence, not an authorization to start work.

## Historical roadmap — superseded sequencing, preserved evidence

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** Foundation source exists, but historical test results are not current acceptance. Remediation Step 1 corrects documentation and the testing example only. Dedicated PostgreSQL test infrastructure, role privileges and production exclusion remain unverified.

Each phase ends with documentation, relevant automated tests, manual checks, and a review report. Later phases require separate approval. The order below reflects the decision that Inventory and Warehouse Management is the first business module.

| Phase | Scope and dependencies | Testable acceptance gate |
| --- | --- | --- |
| 0. Audit and design | Original prompts and repository audit | Requirements inventory, provisional architecture, open decisions, and traceability reviewed. |
| 1. Repository foundation | Approved Laravel/PostgreSQL/Livewire/Blade/Tailwind stack and regional settings; remediation and verification pending | Review repository/dependency evidence, corrected instructions and examples; complete separately authorized build/HTTP and database-free safety checks, controlled connectivity against a proven isolated target, and controlled migration verification. Current status: [PHASE_1_REVIEW.md](PHASE_1_REVIEW.md); older results: [PHASE_1_REPORT.md](PHASE_1_REPORT.md). |
| 2. Inventory and Warehouse Management | Resolve Q03, Q05, Q07–Q09, Q19–Q23, Q29–Q30 and obtain examples; include the minimum email/password identity and warehouse authorization needed for this business module | Authorized users manage approved warehouses and items; stock movements are traceable; balances reconcile by item and warehouse; transfers conserve quantity across their approved lifecycle; concurrency, failure, correction and access tests pass. Exact workflows and schema await decisions. |
| 3. Accounting foundation, if required | Chart, opening balance, posting, correction and close policy | Balanced immutable journals, authorized corrections, period controls and reconciliation tests. |
| 4. Purchasing and settlement, if required | Parties, pricing, discount/tax, due, return rules; accounting/inventory foundations as applicable | End-to-end purchase, due, payment, return and reconciliation examples pass. |
| 5. Sales, delivery and collection, if required | Pricing, due, delivery and return rules; accounting/inventory foundations as applicable | End-to-end sale, delivery, receipt, return and reconciliation examples pass. |
| 6. Other approved operations and reporting | Confirmed commission/deduction/expense/report requirements | Each approved workflow has calculations, permissions, reversals and reports tested; exports enforce scope. |
| 7. Operational readiness | Confirmed hosting, backup and recovery requirements | Deployment and rollback runbooks, monitoring, and backup/restore drill verified. |

Remediation completion, readiness for controlled verification, and Phase 1 acceptance are distinct gates. The default suite does not verify PostgreSQL connectivity; migration/integration testing needs a separate approved harness and credentials. See [TEST_PLAN.md](TEST_PLAN.md).

Identity is a prerequisite within Phase 2, not a separate business module. Do not begin Phase 2 until Phase 1 is accepted and the inventory rules, permissions and implementation scope are approved.
