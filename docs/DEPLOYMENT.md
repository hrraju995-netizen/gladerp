# Runtime and deployment options — Phase 1

**Phase 1: PENDING VERIFICATION — NOT PASSED OR ACCEPTED.** Runtime/build observations below are historical records from the original foundation work, not current certification. Recheck compatibility and support before choosing a deployment target. Step 1 changes documentation only.

No production host has been purchased or configured. This is a requirement for selecting a Linux VPS or cloud service, not a claim of deployment.

## Compatible runtime recommendation

| Component | Previously proposed production target | Historical Phase 1 evidence |
| --- | --- | --- |
| Laravel | 13.x with committed `composer.lock` | Framework 13.37.0 installed; Laravel 13 requires PHP 8.3+. |
| PHP | 8.4 preferred on a host offering required extensions; 8.3 remains compatible | Laragon CLI 8.3.33 used; default CLI 8.2 is incompatible with Laravel 13. |
| PostgreSQL | 17.x current minor preferred; 18.x is also suitable if hosting supports it | PostgreSQL 16 used for migration and test verification. |
| Livewire | 4.x with committed Composer lockfile | Livewire 4.4.7 installed. |
| Frontend build | Node/npm in development or CI; serve built static assets in production | Node 22.21.1 and npm 10.9.4 used; Vite/Tailwind build passed. |

The recommendation uses [Laravel's release support policy](https://laravel.com/docs/13.x/releases), [Laravel's deployment requirements](https://laravel.com/docs/13.x/deployment), and [PostgreSQL's version policy](https://www.postgresql.org/support/versioning/). Recheck current minor and security support when selecting the actual host. The application has no dependency on a specific PostgreSQL 17-only feature.

## Hosting choices

1. A Linux VPS with Nginx or Apache, PHP-FPM, a managed or self-hosted PostgreSQL service, HTTPS, backups, monitoring, and an operator responsible for patches.
2. A managed cloud application host with PHP 8.3+ and PostgreSQL, provided it supports the required PHP extensions, persistent secrets, migrations, private storage, HTTPS, and backup/restore access.

Choose the host after expected users, data volume, availability, recovery targets, and budget are confirmed. PostgreSQL 16 is still supported and may be used if the eventual host does not offer 17/18, subject to a documented upgrade plan. Do not expose PostgreSQL to the public internet unless an approved secure network design requires it.

## Deployment requirements

These requirements describe a separately approved deployment workflow, not permission to execute commands against this existing installation. Test provisioning is separate from production deployment. Dedicated test infrastructure, effective role privileges and production exclusion remain unverified; follow [LOCAL_SETUP.md](LOCAL_SETUP.md) and [SECURITY.md](SECURITY.md). Never use the existing port-5432 instance for testing. The default PHPUnit suite performs no PostgreSQL connectivity verification.

Connectivity must use a restricted, non-owning test role; those privileges have not yet been verified. Future migrations require a separate controlled harness and separately approved provisioning/migration credentials; do not grant migration authority to the connectivity role. No such infrastructure or harness is established by this documentation step.

- Serve only `public/`; run PHP 8.3+ with `pdo_pgsql`, `pgsql`, `bcmath`, `intl`, `mbstring`, `openssl`, `fileinfo`, `zip`, and Laravel-required extensions.
- Use `composer install --no-dev --prefer-dist --no-interaction` from the lockfile; build frontend assets in CI or on the host; set writable permissions for `storage/` and `bootstrap/cache/`.
- Configure production environment secrets outside Git. Set `APP_ENV=production`, `APP_DEBUG=false`, HTTPS URL and session security, unique `APP_KEY`, least-privilege database credentials, and appropriate PostgreSQL TLS mode.
- Use `Asia/Dhaka` as the application and database session timezone. Maintain consistent timestamp storage and conversion when business tables are introduced. Use BDT and the July–June fiscal calendar; exact monetary precision and rounding await approval.
- Run migrations under release control with a tested backup and rollback plan. The three bundled migrations create Laravel users, cache, and jobs support tables; no inventory or financial table is deployed in Phase 1.
- Confirm backup frequency, retention, restore drills, scheduler/queue needs, alerting, audit retention, and recovery objectives before production launch. See Q31–Q33 in [OPEN_QUESTIONS.md](OPEN_QUESTIONS.md).
