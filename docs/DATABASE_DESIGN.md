# Database design — conceptual Phase 0

## Current design boundary — 2026-11-11

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** The relationships below are historical conceptual candidates. Current module scope/design milestones are in [MASTER_IMPLEMENTATION_PLAN.md](MASTER_IMPLEMENTATION_PLAN.md); confirmed rules and remaining decisions are in [ERP_BUSINESS_RULES.md](ERP_BUSINESS_RULES.md) and [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md). Accounting/trade are required scope, and two-stage transfers are a selected direction; their schema, stage permissions, costing and correction mechanics are not thereby approved. Preserve the pending numeric candidate and do not silently select precision, units, privileges or financial rules.

Migration files are source evidence only, not proof of a live schema. Dedicated PostgreSQL cluster/storage, approved port, role privileges and production exclusion remain unverified (Q40). The connectivity role must remain separate from future migration/provisioning authority; the current two-probe test is not a schema-verification or migration harness. This document authorizes no provisioning, connection or migration.

Phase 1 contains Laravel's users, password-reset, sessions, cache and queue support migrations. No business schema exists. This is a conceptual relationship map; **no business tables are authorized by this document**. Names and cardinalities must be refined using confirmed workflows and source documents.

## Candidate entity groups

| Group | Possible entities and relationships | Decision gate |
| --- | --- | --- |
| Access and organization | User ↔ permission/role; one company → many warehouses directly; no branch entity in the initial release | Q02–Q05 |
| Calendar and numbering | Confirmed July–June fiscal year; document series belongs to a scope still to be approved | Q09, Q11 |
| Parties and catalog | Customer/supplier, products/services, units and price definitions if needed | Q14–Q16 |
| Trade | Purchase/sale header → lines; party and location references; return links to originals | Q14–Q18, Q21–Q22 |
| Inventory | Stock ledger movement → source document/line, item and warehouse; transfer links source and destination movements so quantities reconcile | Q19–Q23 |
| Finance | Account → journal entry → balanced lines; receipt/payment → allocations; reversal references original | Q10–Q13, Q17–Q18 |
| Operations | Delivery, collection, commission, deductions and expenses only if evidenced | Q24–Q28 |
| Control | Approval and audit records associated with their source, if required | Q29–Q30 |

## Data integrity design principles

- Use PostgreSQL foreign keys, unique constraints, check constraints where meaningful, and indexes driven by confirmed queries and tenant boundaries.
- Use `NUMERIC(p,s)` for money. Proposed starting candidate is `NUMERIC(20,4)` for stored transaction amounts, **pending** maximum amount, smallest currency unit, tax/price precision, and rounding decisions in Q07–Q08. No schema should adopt this candidate without approval.
- Quantities require a separately confirmed exact decimal precision and unit conversion policy. Store original input and conversion context if multiple units are used.
- Ledger postings require a stable source identifier and uniqueness guard; posted rows should be append-only by application permission and workflow. Restrict database privileges where deployment permits.
- The initial release serves one company. Warehouse access still requires server-side scope checks. Keep entity relationships maintainable if branches are introduced later, without adding branch tables now.
- Index foreign keys, posting dates/periods, document series, and common report filters after workload and scope are known. Avoid speculative indexes or tables.

## Unresolved structure

The primary keys, warehouse access rules, party model, product variants, account dimensions, stock valuation layers, fiscal locking, document sequence concurrency, and audit retention are undecided. The future inventory design must specify how stock balances are derived from immutable movements by item and warehouse, including in-transit quantities if transfers have two stages. See [OPEN_QUESTIONS.md](OPEN_QUESTIONS.md).
