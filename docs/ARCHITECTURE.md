# Architecture — provisional Phase 0 design

## Current interpretation — 2026-11-11

The modular-monolith/company/warehouse/platform principles remain applicable. The graph below is a historical dependency proposal, not current optional-module scope or implementation order. [MASTER_IMPLEMENTATION_PLAN.md](MASTER_IMPLEMENTATION_PLAN.md) now requires Accounting, Inventory, Purchase, Sales and Reports in its nine-phase plan; [ERP_BUSINESS_RULES.md](ERP_BUSINESS_RULES.md) preserves confirmed rules and distinguishes unresolved mechanics. Do not infer implemented modules, approved privileges or schema from this diagram. **Phase 1 remains PENDING VERIFICATION — NOT PASSED OR ACCEPTED.**

## System shape

The required architecture is an online Laravel modular monolith using PostgreSQL for transactional data, Livewire + Blade for server-rendered interactions, and Tailwind CSS for styling. It serves one company with multiple warehouses and no initial branches. A single deployable application and database are planned; production hosting remains undecided. Module boundaries below are logical boundaries; physical folders and service classes should follow actual implementation needs.

## Proposed boundaries and dependencies

```mermaid
flowchart LR
    Identity[Identity and authorization] --> Org[Organization settings]
    Org --> Master[Business master data]
    Org --> Periods[Fiscal periods and numbering]
    Master --> Inventory[Inventory, if required]
    Master --> Trade[Purchasing and sales, if required]
    Periods --> Trade
    Inventory --> Trade
    Trade --> Finance[Accounting and settlement, if required]
    Periods --> Finance
    Trade --> Reports[Reports and exports]
    Finance --> Reports
    Inventory --> Reports
```

This graph shows possible dependencies, not approved scope. If accounting is required to post each trade document, implement the ledger foundation before live trade posting. [IMPLEMENTATION_ROADMAP.md](IMPLEMENTATION_ROADMAP.md) defines gates.

## Transaction lifecycles to confirm

- **Financial:** draft → validated/approved → posted → reversed/corrected, with immutable posted facts and linked reversal records. Whether draft, approval, void, and correction states are actually needed requires Q12 and Q30.
- **Inventory:** source document → validated movement → stock ledger posting → reversal or compensating movement. For transfer, dispatch and receipt stages, in-transit ownership, and discrepancy handling require Q23. Quantity conservation is mandatory.
- **Cross-module:** a posting operation that creates business documents, stock movements, and financial entries must be atomic where one database transaction can cover them. Retrying must not duplicate posting; design an idempotency or uniqueness mechanism after document rules are confirmed.

## Roles, scope, approvals and audit

The proposed initial roles are Super Admin, Admin, Warehouse Manager, Storekeeper, and Read-only User. Their exact permission matrix and warehouse scope are unconfirmed. Model permissions as server-checked abilities; do not grant broad access based only on a role name. Approval thresholds, separation of duties, audit events, retention, and visibility await Q03, Q05 and Q29–Q30. Preserve who posted and corrected each record, timestamps, and source links when those entities are designed.

## Operations and integrations

Hosting, tenancy, integrations, report formats, data volume, backup targets, recovery targets, and maintenance windows are unknown. Plan encrypted access-controlled backups, restoration drills, migrations under release control, monitoring, and documented rollback. Concrete services and intervals await Q31–Q33. Do not assume a queue, object store, or external service before a requirement calls for it.
