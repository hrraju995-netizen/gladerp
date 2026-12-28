<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted Single-Company Profile & Settings service with locked Bangladesh regional
 * defaults, optimistic concurrency, idempotent initialization, and audit history.
 */
final class CompanySettingsService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @return array{
     *     profile: ?CompanySettingsProfile,
     *     events: list<array{action: string, actor_id: int, after_version: int, recorded_at: string}>
     * }
     */
    public function load(Request $request): array
    {
        return $this->inTransaction(
            $request,
            'company.settings.view',
            'Company settings could not be verified.',
            function (): array {
                $row = $this->connection->table('company_settings')->useWritePdo()
                    ->where('id', 1)->first();
                if ($row === null) {
                    return ['profile' => null, 'events' => []];
                }

                $profile = $this->restoreProfile($row);
                $eventRows = $this->connection->table('company_settings_events')->useWritePdo()
                    ->where('company_settings_id', 1)
                    ->orderByDesc('after_version')
                    ->limit(25)
                    ->get(['action', 'actor_id', 'after_version', 'recorded_at']);

                $events = [];
                foreach ($eventRows as $event) {
                    $events[] = [
                        'action' => $event->action,
                        'actor_id' => $this->identity($event->actor_id),
                        'after_version' => $this->identity($event->after_version),
                        'recorded_at' => (string) $event->recorded_at,
                    ];
                }

                return ['profile' => $profile, 'events' => $events];
            },
        );
    }

    /**
     * @return array{profile: CompanySettingsProfile, replayed: bool}
     */
    public function initialize(
        Request $request,
        string $companyName,
        ?string $legalName,
        ?string $phone,
        ?string $email,
        ?string $address,
        ?string $taxRegistrationNumber,
    ): array {
        return $this->inTransaction(
            $request,
            'company.settings.manage',
            'Company settings initialization was not confirmed.',
            function (int $actor) use (
                $companyName,
                $legalName,
                $phone,
                $email,
                $address,
                $taxRegistrationNumber,
            ): array {
                $profile = CompanySettingsProfile::initialize(
                    $companyName,
                    $legalName,
                    $phone,
                    $email,
                    $address,
                    $taxRegistrationNumber,
                    $actor,
                );
                $now = now('UTC');
                $snapshot = $profile->snapshot();

                $inserted = $this->connection->table('company_settings')->insertOrIgnore([
                    'id' => 1,
                    'company_name' => $profile->companyName,
                    'legal_name' => $profile->legalName,
                    'phone' => $profile->phone,
                    'email' => $profile->email,
                    'address' => $profile->address,
                    'tax_registration_number' => $profile->taxRegistrationNumber,
                    'currency_code' => $profile->currencyCode,
                    'timezone' => $profile->timezone,
                    'display_date_format' => $profile->displayDateFormat,
                    'fiscal_year_start_month' => $profile->fiscalYearStartMonth,
                    'version' => $profile->version,
                    'content_hash' => $profile->contentHash,
                    'updated_by' => $profile->updatedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $stored = $this->connection->table('company_settings')->useWritePdo()
                    ->where('id', 1)->lockForUpdate()->first();
                if ($stored === null
                    || ! is_string($stored->content_hash ?? null)
                    || ! hash_equals($profile->contentHash, $stored->content_hash)) {
                    throw new DomainException('Company settings profile is already initialized with different values.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreProfile($stored);
                    if ($restored->version !== 1 || $restored->updatedBy !== $actor) {
                        throw new DomainException('Company settings initialization replay requires reconciliation.');
                    }

                    return ['profile' => $restored, 'replayed' => true];
                }

                if ($inserted !== 1 || ! $this->connection->table('company_settings_events')->insert([
                    'company_settings_id' => 1,
                    'actor_id' => $actor,
                    'action' => 'initialized',
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Company settings initialization audit failed.');
                }

                return ['profile' => $profile, 'replayed' => false];
            },
        );
    }

    public function update(
        Request $request,
        int $expectedVersion,
        string $companyName,
        ?string $legalName,
        ?string $phone,
        ?string $email,
        ?string $address,
        ?string $taxRegistrationNumber,
    ): CompanySettingsProfile {
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid company settings version.');
        }

        return $this->inTransaction(
            $request,
            'company.settings.manage',
            'Company settings update was not confirmed. Refresh and check the current version.',
            function (int $actor) use (
                $expectedVersion,
                $companyName,
                $legalName,
                $phone,
                $email,
                $address,
                $taxRegistrationNumber,
            ): CompanySettingsProfile {
                $stored = $this->connection->table('company_settings')->useWritePdo()
                    ->where('id', 1)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Company settings must be initialized before updating.');
                }

                $before = $this->restoreProfile($stored);
                $after = $before->update(
                    $actor,
                    $expectedVersion,
                    $companyName,
                    $legalName,
                    $phone,
                    $email,
                    $address,
                    $taxRegistrationNumber,
                );
                if ($after === $before) {
                    return $before;
                }

                $now = now('UTC');
                $changed = $this->connection->table('company_settings')
                    ->where('id', 1)
                    ->where('version', $expectedVersion)
                    ->update([
                        'company_name' => $after->companyName,
                        'legal_name' => $after->legalName,
                        'phone' => $after->phone,
                        'email' => $after->email,
                        'address' => $after->address,
                        'tax_registration_number' => $after->taxRegistrationNumber,
                        'version' => $after->version,
                        'content_hash' => $after->contentHash,
                        'updated_by' => $after->updatedBy,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1 || ! $this->connection->table('company_settings_events')->insert([
                    'company_settings_id' => 1,
                    'actor_id' => $actor,
                    'action' => 'updated',
                    'after_version' => $after->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Company settings update or audit failed.');
                }

                return $after;
            },
        );
    }

    private function restoreProfile(object $row): CompanySettingsProfile
    {
        return CompanySettingsProfile::restore([
            'company_name' => $row->company_name,
            'legal_name' => $row->legal_name,
            'phone' => $row->phone,
            'email' => $row->email,
            'address' => $row->address,
            'tax_registration_number' => $row->tax_registration_number,
            'currency_code' => $row->currency_code,
            'timezone' => $row->timezone,
            'display_date_format' => $row->display_date_format,
            'fiscal_year_start_month' => $this->identity($row->fiscal_year_start_month),
            'version' => $this->identity($row->version),
            'updated_by' => $this->identity($row->updated_by),
            'content_hash' => $row->content_hash,
        ]);
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $ability, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Company settings requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Company settings requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Company settings access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated company settings actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Company settings requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid company settings record identity.');
        }

        return $id;
    }
}
