# Business rules register

## Owner-selected documentation baseline — 2026-10-21

The owner requested professional recommendations to be used, then explicitly authorized updating documentation. The following baseline records that selection. It authorizes documentation only, not application implementation, schema design, PostgreSQL recovery, environment changes, migrations, or tests. Earlier Phase 1 reports remain historical records.

These are policy directions, not a completed specification. Unselected details remain **UNDECIDED**; no open question is closed by this update.

| Area | Selected baseline | Remaining decisions and dependencies |
| --- | --- | --- |
| Item identity | Require item code, name and a stockkeeping unit. Codes are unique company-wide, case-insensitive and not reusable for another item after deactivation. Duplicate item names are permitted. | Code format, generation, normalization details, reactivation, item types and variants: UNDECIDED (Q19, Q33). |
| Quantity display | Item-list quantity is the current on-hand balance for the item and warehouse (Option A). Movement quantity is specific to a transaction/stage, not an accumulated balance. | Effective cutoff, precise movement/date labels and event eligibility beyond the transfer baseline: UNDECIDED (Q19, Q20, Q23). No consolidated report permission is implied. |
| Units | Initially use one stockkeeping unit per item. Add alternative units only after a demonstrated need and confirmed conversion ratios. | Actual units, item-specific conversions, ratio changes and purchase/sales/display units: UNDECIDED (Q15, Q19). |
| Precision | Do not silently round excess quantity decimals. Determine allowed precision from real item/unit samples. | Decimal limits, validation behavior, conversion rounding and financial rounding remain separately UNDECIDED; no numeric defaults selected (Q07, Q08, Q19). |
| Transfers | Use source dispatch followed by destination receipt. Dispatch reduces source on-hand and increases in-transit; receipt reduces in-transit and increases destination on-hand. Support partial receipts; the unreceived quantity remains outstanding. Do not automatically write off shortages/loss. | Stage actors, approval gates, over-receipt, discrepancy/loss resolution, in-transit ownership/valuation, dates, cancellation and reversal: UNDECIDED (Q19–Q23, Q29, Q30). |
| Posting controls | Prohibit negative stock. Keep approval and posting distinct. Prohibit self-approval; no exception is granted by this baseline. | Concurrent/historical validation rules, backdating, adjustments, approval thresholds, participant definition and who may approve: UNDECIDED (Q20, Q29). |
| Posted history | Do not silently edit/delete posted movements. Use authorized linked correction/reversal. | Draft edits, correction dates, reversal mechanics and downstream stock/cost effects: UNDECIDED (Q20–Q23, Q29, Q30). |
| Opening stock | Record opening stock by warehouse/item with source evidence, an effective date and a separate approver. | Evidence standard, cutover, approver role, initial cost and correction procedure: UNDECIDED (Q19, Q29, Q30, Q33). |
| Access | Require explicit action permission and applicable warehouse authorization. Role names, assignment and transfer participation alone grant no operational rights. Preserve the basic-viewing boundaries below. | Full permission matrix, mixed-role precedence, assignment administration/removal, MFA and account recovery: UNDECIDED (Q02, Q03, Q05, Q29). |
| Costing | Do not select a costing method without the actual item and purchasing flows. Defer valuation-dependent work until the method is confirmed. | Costing method, valuation date, opening-cost evidence and applicable financial effects: UNDECIDED (Q19, Q07, Q08, Q10, Q13). |

### Basic viewing and role boundaries

- Warehouse Manager, Storekeeper and Read-only User share the same basic fields, limited to assigned warehouses. This supersedes the earlier company-wide Warehouse Manager viewing preference.
- Basic fields are warehouse name/identifier; item identity, unit and quantity; on-hand balance; and movement dates, quantities and plain document references. Exact identity/date fields remain UNDECIDED. A plain reference does not grant access to its document.
- An otherwise-authorized transfer initiator may see an unassigned destination's name/identifier during destination selection only. This limited exception grants no destination stock, costs, general details, unrelated transactions, audit access or dispatch/receipt authority. Later shared-transfer visibility remains UNDECIDED.
- Storekeeper movement creation/modification remains conditional on future explicit action and approval rules; it is not a blanket posting or correction grant.
- Read-only User has no business-data mutation, movement approval, export/download, product-management or warehouse-management permission. Personal password/MFA maintenance and mixed-role behavior remain UNDECIDED.
- Multiple warehouse assignments remain a carried-forward review preference pending the detailed assignment policy. Assignment alone grants no operation or approval capability.
- Reports, valuation, audit/evidence viewing, other roles' exports, Warehouse Manager operations, and all other unselected capabilities remain UNDECIDED. Audit recording and audit viewing are separate concerns.

### Implementation gate

Obtain representative item/unit samples, opening-stock evidence and transaction examples; resolve the applicable remaining questions before dependent schema or posting implementation. Database authentication, backup readiness and verified test-database isolation remain separate execution gates. This documentation update does not establish any of them.

## Confirmed engineering rules

1. Financial amounts use exact decimal storage and arithmetic. Precision, scale, rounding point, and rounding mode await Q07–Q08.
2. Posted financial transactions retain history. Any correction uses a business-approved reversal or correction workflow; its states and permissions await Q12 and Q30.
3. Every inventory movement is traceable in a stock ledger. Warehouse transfers conserve quantity; the selected transfer baseline above still requires the remaining Q19–Q23 details.
4. Server-side authorization applies to every mutation and export, including Livewire actions. Data access must respect the confirmed company boundary.
5. Fiscal year, timezone, currency, date format, and numbering must be confirmed before calculations and document issuance.
6. The confirmed application setting is BDT, Asia/Dhaka, DD-MM-YYYY display dates, and fiscal years beginning 1 July. Amount precision and rounding remain unresolved.
7. One company has multiple warehouses directly beneath it; there are no branches in the initial release. Warehouse access and transfer lifecycle follow the selected baseline above only to the extent stated; remaining details are unresolved.

## Rules requiring business evidence

| Topic | Rule or example needed | Question |
| --- | --- | --- |
| Accounting and opening balances | Chart of accounts, opening cutover date, balancing and corrections | Q10–Q12 |
| Profit and loss | Recognition basis, revenue/COGS/expense classification and period treatment | Q13 |
| Purchase and sales pricing | Price source, overrides, units, discount order and tax applicability | Q14–Q16 |
| Dues, receipts and payments | Prior due migration, allocations, advances, partial settlement and aging | Q17–Q18 |
| Returns and cancellations | Eligibility, approval, inventory/financial effects and reversal documents | Q21–Q22 |
| Stock costing and negative stock | Valuation method, timing, shortages and reconciliation | Q19–Q20 |
| Warehouse transfers | Dispatch/receipt lifecycle, in-transit stock, loss and discrepancies | Q23 |
| Delivery and collection | Ownership, proof, partial delivery and collection reconciliation | Q24–Q25 |
| Commission | Earning basis, calculation, reversals and payout | Q26 |
| AIT or other deductions | Applicability, base, rate, withholding and reporting | Q27 |
| Rent and other expenses | Categories, recurrence, allocation and payment treatment | Q28 |
| Document numbering and close | Scope, sequence, gaps, locking, reopening and year-end entries | Q09, Q11 |

These rows identify remaining evidence needs and do not override the selected baseline above. No owner-supplied representative transaction has yet established the remaining calculation rules.
