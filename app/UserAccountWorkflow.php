<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use RuntimeException;
use Throwable;

/**
 * Source-only Pending account creation; no public route or permission grant.
 * The actor ID must come from authenticated server context, not request input.
 */
final class UserAccountWorkflow
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private HashManager $hashing,
    ) {}

    /** @param null|Closure(User): void $authorizeLockedActor */
    public function createPending(int $actorId, string $name, string $email, ?Closure $authorizeLockedActor = null): int
    {
        if ($actorId < 1 || ! mb_check_encoding($name, 'UTF-8')
            || trim($name) === '' || mb_strlen(trim($name), 'UTF-8') > 255 || str_contains($name, "\0")
            || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Account details are invalid.');
        }

        $name = trim($name);

        if ($this->hashing->getDefaultDriver() !== 'argon2id'
            || $this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Account creation is not configured.');
        }

        try {
            return $this->connection->transaction(function () use ($actorId, $name, $email, $authorizeLockedActor): int {
                $actorRow = $this->connection->table('users')->where('id', $actorId)->lockForUpdate()->first();

                if ($actorRow === null
                    || ! AccountState::permitsAuthenticationForStoredValue($actorRow->account_state ?? null)) {
                    throw new RuntimeException('Account could not be created.');
                }

                $actor = new User;
                $actor->setConnection($this->connection->getName());
                $actor->setRawAttributes((array) $actorRow, true);
                $actor->exists = true;
                $this->gate->forUser($actor)->authorize('create', User::class);
                if ($authorizeLockedActor !== null) {
                    $authorizeLockedActor($actor);
                }

                $hasher = $this->hashing->driver();
                $passwordHash = $hasher->make(bin2hex(random_bytes(32)));

                if (($hasher->info($passwordHash)['algoName'] ?? null) !== 'argon2id') {
                    throw new RuntimeException('Account could not be created.');
                }

                $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:sP');
                $id = $this->connection->table('users')->insertGetId([
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash,
                    'account_state' => AccountState::initial()->value,
                    'email_verified_at' => null,
                    'remember_token' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);

                if (! is_int($id) || $id < 1) {
                    throw new RuntimeException('Account could not be created.');
                }
                (new AccountLifecycleAudit($this->connection))->record($id, $actorId, 'created_pending', null, AccountState::Pending->value, 1);

                return $id;
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Account could not be created.');
        }
    }
}
