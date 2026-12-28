# Open questions after Phase 1

## Current interpretation — 2026-11-11

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** In the historical summary below, “approved and implemented” refers to authorized foundation source work, not current verification or acceptance. Preserve the original question wording and partial 2026-10-21 answers; no question is closed by this correction.

Use [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md) for the current decision register (including infrastructure Q40), [ERP_BUSINESS_RULES.md](ERP_BUSINESS_RULES.md) for confirmed rules, and [MASTER_IMPLEMENTATION_PLAN.md](MASTER_IMPLEMENTATION_PLAN.md) for current order. Earlier inventory-first priorities and questions about whether accounting/trade are required are historical: required module scope is now established, while implementation details remain UNDECIDED. Role names grant no permissions; assigned-only viewing and the limited destination-selection exception retain their stated boundaries.

## Documentation update — 2026-10-21

The owner authorized documenting the selected professional baseline in [BUSINESS_RULES.md](BUSINESS_RULES.md#owner-selected-documentation-baseline--2026-10-21). This is documentation authorization only; implementation and database work are not authorized.

The question table below preserves the original wording and priorities for traceability. Read it together with the partial answers below; none of these questions is fully resolved.

| Questions | Selected direction | Still UNDECIDED |
| --- | --- | --- |
| Q03, Q05 | Assigned-only basic viewing for Warehouse Manager, Storekeeper and Read-only User; limited destination-name selection exception; Read-only business restrictions; explicit action and warehouse authorization required | Detailed action matrix, report/valuation/audit access, mixed roles, assignment policy, removal and stage permissions. Multiple assignments remain a review preference. |
| Q07, Q08, Q19 | Required code/name/stockkeeping unit; company-wide case-insensitive codes with no reuse for another item; duplicate names allowed; on-hand item-list quantity; no silent rounding | Types/variants, code format, units/conversions, precision/rounding, costing and valuation date |
| Q19 | Evidence-backed opening stock with effective date and separate approver | Evidence standard, cutover, approver, opening cost and correction procedure |
| Q20, Q22 | No negative stock; no silent posted edits/deletes; authorized correction/reversal | Backdating, historical checks, adjustments, cancellation and reversal mechanics |
| Q23 | Dispatch decreases source/increases in-transit; receipt decreases in-transit/increases destination; partial receipts leave outstanding stock; no automatic loss write-off | Stage permissions, dates, over-receipts, discrepancies/loss, valuation and cancellation/reversal |
| Q29, Q30 | Separate approval from posting; no self-approval or implied exception; preserve posted history | Participant definition, approvers/thresholds, audit events, evidence, retention and viewing rights |

Q02, Q21, Q33 and every other unselected question retain their unresolved scope. Existing role names do not grant permissions. The following original Phase 1 summary is historical context; the baseline above supplies the later partial selections.

Phase 1 foundation is approved and implemented. Confirmed: one online application for one company, multiple warehouses directly under that company, no initial branches, Inventory and Warehouse Management as the first business module, BDT, Asia/Dhaka, DD-MM-YYYY display dates, a 1 July–30 June fiscal year, and email/password authentication. Proposed roles are Super Admin, Admin, Warehouse Manager, Storekeeper, and Read-only User; their permissions are not yet approved. Priority **B** blocks the next Inventory phase; **M** blocks the affected later module. Supply representative transactions and reports where available.

| ID | Priority | Question for the business | Impact if unanswered |
| --- | --- | --- | --- |
| Q01 | M | Beyond inventory, which business processes belong to the first release, and where are their source requirements and samples? | Later module acceptance remains undefined. |
| Q02 | B | Is MFA required for any role? Who may create accounts, reset passwords, and disable access? | Identity acceptance and recovery controls cannot be finalized. |
| Q03 | B | For each proposed role, which warehouse actions, approvals, corrections, reports, exports, and administration tasks are allowed? | Permission and warehouse-scope tests cannot be specified. |
| Q05 | B | May users operate all warehouses or only assigned ones? May one user have several warehouses? | Warehouse authorization and assignments are unknown. |
| Q07 | B | For confirmed BDT, what are the largest amounts, required monetary precision, and price/quantity precision? | `NUMERIC` precision/scale and validation cannot be finalized. |
| Q08 | B | What rounding method applies, at which calculation steps, and how are rounding differences booked? | Financial totals may disagree across documents and reports. |
| Q09 | M | Which documents need numbers, what is each sequence's scope/reset rule, and may gaps or manual numbers occur? | Numbering and concurrency constraints are unknown. |
| Q10 | M | Is general ledger accounting required? Provide chart of accounts, dimensions, and opening balance cutover rules. | Ledger and migration design cannot be specified. |
| Q11 | M | How are fiscal periods closed, reopened, and year-end balances carried forward? | Posting restrictions and reports are unknown. |
| Q12 | M | What are financial draft/post/approve/cancel/correct states, and who may perform each? | Immutable posting and reversal workflow cannot be implemented. |
| Q13 | M | How is profit and loss calculated: cash/accrual basis, COGS method, revenue/expense recognition, and report period? | P&L could be materially wrong. |
| Q14 | M | What goods/services, parties, units, and purchase/sales flows are required? Provide sample documents. | Trade entities and stock impact are uncertain. |
| Q15 | M | How are purchase and sales prices set and overridden? Which units and conversions apply? | Pricing and valuation are undefined. |
| Q16 | M | Are discounts or taxes applicable? Specify bases, order, rates, exemptions, and document/report treatment. | Invoice totals and journals cannot be validated. |
| Q17 | M | How are previous dues brought in and distinguished from new dues? How are receipts/payments allocated, advanced, refunded, and aged? | Party balances and settlement reports may be wrong. |
| Q18 | M | Are partial receipts/payments and overpayments allowed? Which dates determine due and outstanding balances? | Payment lifecycle and aging are unknown. |
| Q19 | B | What item types, units and conversions, opening-stock entry, costing method, and valuation date apply? | Stock ledger and balances cannot be designed. |
| Q20 | B | Is negative stock permitted, and what happens with shortages, adjustments, or backdated movement? | Posting validation and valuation are unknown. |
| Q21 | M | Which purchase/sales returns are allowed, against which originals, and with what stock and financial effects? | Return workflows could corrupt balances. |
| Q22 | M | When may documents be cancelled, and what approval, reversal, and numbering treatment applies? | Historical corrections cannot be designed. |
| Q23 | B | Is a transfer posted in one step or through dispatch/receipt and in-transit stock? How are partial receipt, discrepancy, loss, reversal, and dates handled? | Per-warehouse balances and quantity conservation cannot be specified. |
| Q24 | M | Is delivery tracked? Define partial delivery, proof, status, inventory posting point, and returns. | Sales/stock timing cannot be determined. |
| Q25 | M | Is collection tracked separately from receipts? How are collected cash and handover reconciled? | Cash accountability and due calculations are unknown. |
| Q26 | M | Is commission used? Define eligible parties, earning basis, rate, approval, clawback, and payment. | Commission calculations and liabilities are unknown. |
| Q27 | M | Is AIT or another deduction applicable? Provide legal/business rules, rates, documents, and examples. | Deductions could be misstated. |
| Q28 | M | Are rent or other expenses tracked? Define recurring rules, allocation, approval, and payment. | Expense and P&L scope are unknown. |
| Q29 | M | Which actions need approval, by whom, with what thresholds and separation of duties? | Workflow and authorization design are incomplete. |
| Q30 | M | What audit events, retention, evidence, and correction history are required? | Audit model and retention cannot be finalized. |
| Q31 | M | Which Linux VPS or cloud host will be selected, and what are its final runtime, SSL, scale and operations constraints? | Production deployment cannot be finalized; Phase 1 documents the recommended runtime. |
| Q32 | M | What backup frequency, retention, recovery point/time targets, and restore-test schedule are required? | Recovery plan cannot be implemented or accepted. |
| Q33 | M | Which reports, exports, integrations, data import, and migration are required? Provide samples and visibility rules. | Reporting and integration scope cannot be tested. |

## Required before Inventory and Warehouse Management

Answer Q02–Q03, Q05, Q07–Q09, Q19–Q23 and relevant approval/audit questions Q29–Q30 before designing identity, warehouse, item, stock-ledger, or transfer tables. In particular, provide a few sample opening-stock entries, receipts, issues, transfers, and balance/history reports. Q04 and Q06 were resolved by the Phase 1 decisions and removed from the open list; Q01, Q02, Q05, Q19, and Q31 now ask only their unanswered parts.
