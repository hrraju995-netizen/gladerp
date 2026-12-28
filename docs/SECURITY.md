# Security design — Phase 0

## Phase 1 test safety status — 2026-11-11 source reconciliation

**PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** Step 1 corrects documentation and the testing example only. Dedicated PostgreSQL test infrastructure, listener mapping, database ownership, effective role privileges and production exclusion remain unverified.

The current managed test guards require explicit integration opt-in, exact host/database/role assertions, an empty database URL and a non-5432 port; they reject cached configuration and ordinary-test database access. Dynamic connection, connector, resolver, callback and event restrictions must remain intact. These are source-level protections, not a PHP security sandbox or current runtime verification.

The guarded connection restricts caller-issued SQL to exact `SELECT 1 AS ready` and `SHOW TIME ZONE` strings, empty bindings and the supported read/fetch path. It rejects write, transaction, schema builder/state and macro APIs, with callback/event restrictions. Fixed connector initialization is separate: `set time zone 'Asia/Dhaka'` and `set search_path to "public"`, constrained by strict target configuration. Do not describe the two probes as all SQL in the connection lifecycle or as a PostgreSQL permission policy.

A raw PDO or PDOStatement handle already returned to PHP remains usable outside subsequent wrapper checks; clearing opt-in or disconnecting the wrapper cannot revoke an independently held reference. Direct SQL, session changes and transactions through retained handles, Reflection, arbitrary PHP, independent clients, pre-guard code and external processes remain outside this boundary. These limitations require infrastructure isolation and least-privilege roles, not a claim of a complete PHP sandbox.

## Separate test authorities

### Configuration provenance increment — source implemented, runtime pending

The test application now binds a guarded `LoadConfiguration` bootstrapper for both ordinary and connectivity tests. It rejects Laravel's `alwaysUse()` configuration callback before invocation without clearing or replacing the shared callback registry. Existing cache-file checks run immediately before and after configuration loading, and again at the project's post-configuration validation boundary. This closes a specific alternate-configuration path in source; it is not a complete provenance guarantee or a PHP sandbox.

That earlier configuration-bootstrap increment did not address connectivity environment-file fallback. The subsequent source implementation below adds a controlled environment boundary; neither increment approves infrastructure or supplies runtime evidence. No runtime test or syntax/formatter command was executed.

- **Database-free tests:** Default suite, no real database credentials. Ordinary `Tests\TestCase` boot uses a controlled read-only Laravel environment repository and skips environment-file loading; missing `.env.testing` does not cause `.env` fallback there. Required PHPUnit sentinels and cache refusal fail closed. Native parent-process variables are not erased; subprocess/artifact containment and runtime results remain unverified. Array service defaults are not global filesystem/network isolation.
- **Connectivity verification:** separate PostgreSQL suite with explicit process opt-in and matching target assertions as documented in [LOCAL_SETUP.md](LOCAL_SETUP.md). Use a restricted `shade_erp_test` login without database/schema ownership or migration authority.
- **Future migration/integration testing:** separately approved disposable-target harness, provisioning/migration role and application-test privileges. Do not grant those permissions to the connectivity role or relax its guard.

An administrator must establish a dedicated instance/data directory and direct listener mapping before approving any port. Never use port 5432 for testing or assume 55432 is available. A database named `shade_erp_test` does not establish separation from valuable data.

The connectivity class now uses `ConnectivityTestEnvironment` before application creation. On a separately approved execution, its fixed-path reader accepts only the project `.env.testing`, without development-file fallback or ambient dotenv adapters. Missing/unreadable/oversized sources, unsupported or duplicate keys, interpolation, invalid target values and nonempty URLs fail closed with sanitized errors. A reader-only repository and a connection snapshot isolate Laravel configuration from inherited database values and reject later changes. Both test lanes skip Laravel's normal environment-file selection. The Default suite does not invoke the real source reader; synthetic regressions inject in-memory contents.

This is not cryptographic or administrator provenance proof. Independent approval of source ownership/ACLs, hard-link and replacement-race controls, process launch containment and infrastructure identity is still mandatory. Matching expected variables cannot establish who approved a target; 55432 remains unapproved and 5432 remains forbidden. Native environment APIs, arbitrary PHP and retained raw database handles remain outside the repository boundary. No real environment file was read or changed and no runtime verification was performed for this source implementation. See [LOCAL_SETUP.md](LOCAL_SETUP.md) for the file contract and remaining gates.

Review effective role attributes, memberships, ownership, public grants and callable routines; direct grants alone are insufficient. Require evidence that test credentials are unique, production credentials are absent from test execution, and authentication/network rules exclude production access. Do not attempt production connections to prove rejection. Provisioning and any production-control changes require separate infrastructure approval.

### Native libpq environment guard — source only

Replacing Laravel's Env repository does not prevent libpq from consuming native environment settings. In particular, `PGHOSTADDR` can supply a network address independently of the configured `host`; service files and `PGOPTIONS` can supply other unspecified settings. The connectivity harness therefore rejects every case-insensitive PG-prefixed name in the native environment and both PHP environment superglobals, including empty values. It checks before and after source reading/validation and on guarded access, including immediately before delegation to the PostgreSQL connector. Diagnostics contain no variable names or values; no native environment is silently cleared or rewritten. The broad prefix policy intentionally also refuses unrelated PG-prefixed variables.

This is a fail-closed managed-path check, not proof of native-library isolation. Approved clean process launch, client authentication/default-file review, filesystem permissions, server isolation and restricted roles remain required. Concurrent/native environment mutation, arbitrary PHP/FFI and previously exported handles are not contained. Existing SQL, schema, macro, opt-in, exact-target and cache protections remain required. The new source and synthetic cases have not been executed.

## Execution and stop conditions

No credentials belong in examples, logs, command history or chat. A skipped integration test is not a connectivity pass. Unexpected target identity, missing infrastructure evidence, cache rejection or guard failure stops dependent verification; never bypass the restriction. Current Composer source has no setup, root-install, create-project or post-update provisioning/publication entries. Its test script uses the fixed no-argument Default launcher without Artisan or cache clearing. Preserved discovery/autoload and uninstall hooks, plugins and `dev` can still have side effects; they are not ordinary-test prerequisites. See [LOCAL_SETUP.md](LOCAL_SETUP.md).

The original business security requirements below remain future implementation requirements, not claims that authentication or warehouse authorization already exists.

## Required controls

- Authenticate users and check authorization on the server for routes, controllers, policies, Livewire actions, and exports. Role names and the permission matrix are pending.
- The initial deployment serves one company. Scope future inventory reads, writes, selections, and exports to each user's approved warehouse access. Validate related record ownership to prevent insecure direct object references.
- Validate input at mutation boundaries, explicitly allow assignable fields, escape rendered values, and retain Laravel CSRF protections.
- Keep credentials in environment or an approved secret store. Never commit `.env`, production secrets, or customer data.
- Put financially significant state changes in database transactions and capture actor/source information. Protect posted history from ordinary update/delete operations.
- Define backup access, encryption, retention, restore tests, and incident response once deployment and regulatory requirements are known.

## Threats to test

Unauthorized Livewire action invocation, forged warehouse IDs, manipulated amounts or statuses, replayed posting, concurrent numbering, unauthorized warehouse report export, mass assignment, stored XSS, and access to archived records.

## Decisions needed

The owner-selected [documentation baseline dated 2026-10-21](BUSINESS_RULES.md#owner-selected-documentation-baseline--2026-10-21) adds assigned-only basic viewing for Warehouse Manager, Storekeeper and Read-only User, Read-only business restrictions, a destination-name-only selection exception, and explicit action plus warehouse authorization. Approval and posting are distinct; self-approval is prohibited with no selected exception. Participant definitions, stage actors and the detailed permission matrix remain UNDECIDED. Audit recording does not grant audit viewing; basic stock viewing grants no reports, valuation or exports. These directions are documented, not implemented.

Email-and-password authentication is confirmed; MFA remains open (Q02). The proposed roles require a permission and warehouse-scope matrix (Q03, Q05). Approvals and audit retention (Q29–Q30), data retention and deployment controls (Q31–Q33) remain open. Phase 1A has presentation routes and an [access contract](AUTH_ACCESS_CONTRACT.md), not verified login or business authorization. Current scope and unresolved decisions are recorded in [ERP_BUSINESS_RULES.md](ERP_BUSINESS_RULES.md) and [ERP_OPEN_QUESTIONS.md](ERP_OPEN_QUESTIONS.md); role proposals grant no rights.
