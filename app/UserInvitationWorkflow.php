<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use App\Models\UserInvitation;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Hashing\HashManager;
use RuntimeException;
use Throwable;

/**
 * Unwired workflow source. No route, provider binding or live transport enables it.
 */
final class UserInvitationWorkflow
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private HashManager $hashing,
        private InvitationDelivery $delivery = new DisabledInvitationDelivery,
    ) {}

    public function issue(int $actorId, int $recipientId): void
    {
        if (! $this->delivery->isAvailable()) {
            throw new RuntimeException('Invitation delivery is not enabled.');
        }

        if ($actorId < 1 || $recipientId < 1 || $actorId === $recipientId
            || $this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Invitation could not be issued.');
        }

        try {
            $token = bin2hex(random_bytes(32));
            $email = '';
            $expiresAt = null;

            $this->connection->transaction(function () use ($actorId, $recipientId, $token, &$email, &$expiresAt): void {
                $rows = $this->connection->table('users')
                    ->whereIn('id', [$actorId, $recipientId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $actorRow = $rows->get($actorId);
                $recipientRow = $rows->get($recipientId);

                if ($actorRow === null || $recipientRow === null
                    || ! AccountState::permitsAuthenticationForStoredValue($actorRow->account_state ?? null)
                    || ($recipientRow->account_state ?? null) !== AccountState::Pending->value) {
                    throw new RuntimeException('Invitation could not be issued.');
                }

                $actor = $this->userSnapshot((array) $actorRow);
                $recipient = $this->userSnapshot((array) $recipientRow);
                $this->gate->forUser($actor)->authorize('issue-user-invitation', $recipient);

                $email = $recipientRow->email;

                if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new RuntimeException('Invitation could not be issued.');
                }

                $issuedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $expiresAt = UserInvitation::expiresAt($issuedAt);
                $values = [
                    'issued_by' => $actorId,
                    'email' => $email,
                    'token_hash' => hash('sha256', $token),
                    'issued_at' => $issuedAt->format('Y-m-d H:i:sP'),
                    'expires_at' => $expiresAt->format('Y-m-d H:i:sP'),
                    'consumed_at' => null,
                    'revoked_at' => null,
                ];
                $existing = $this->connection->table('user_invitations')
                    ->where('user_id', $recipientId)->lockForUpdate()->first();

                if ($existing === null) {
                    if (! $this->connection->table('user_invitations')->insert(['user_id' => $recipientId, ...$values])) {
                        throw new RuntimeException('Invitation could not be issued.');
                    }
                } elseif ($this->connection->table('user_invitations')->where('user_id', $recipientId)->update($values) !== 1) {
                    throw new RuntimeException('Invitation could not be issued.');
                }
                if (! AccountAccessVersion::valid($recipientRow->account_access_version ?? null)) {
                    throw new RuntimeException('Invitation could not be issued.');
                }
                (new AccountLifecycleAudit($this->connection))->record($recipientId, $actorId, 'invitation_prepared',
                    AccountState::Pending->value, AccountState::Pending->value, $recipientRow->account_access_version);
            }, 1);

            if (! $expiresAt instanceof DateTimeImmutable) {
                throw new RuntimeException('Invitation could not be issued.');
            }

            $this->delivery->send($email, $recipientId, $token, $expiresAt);
        } catch (Throwable) {
            throw new RuntimeException('Invitation could not be issued or delivered.');
        }
    }

    public function activate(
        int $recipientId,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $confirmation,
    ): void {
        if ($recipientId < 1 || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || ! mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")
            || mb_strlen($password, 'UTF-8') < 15 || mb_strlen($password, 'UTF-8') > 128
            || ! hash_equals($password, $confirmation)) {
            throw new RuntimeException('Invitation activation could not be completed.');
        }

        if ($this->hashing->getDefaultDriver() !== 'argon2id'
            || $this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Invitation activation is not configured.');
        }

        try {
            $this->connection->transaction(function () use ($recipientId, $token, $password): void {
                $userRow = $this->connection->table('users')->where('id', $recipientId)->lockForUpdate()->first();
                $invitationRow = $this->connection->table('user_invitations')
                    ->where('user_id', $recipientId)->lockForUpdate()->first();

                if ($userRow === null || $invitationRow === null) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }
                if (! AccountAccessVersion::valid($userRow->account_access_version ?? null) || $userRow->account_access_version === 2147483647) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }

                $user = $this->userSnapshot((array) $userRow);
                $invitation = new UserInvitation;
                $invitation->setRawAttributes((array) $invitationRow, true);
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

                if (! $invitation->isUsableFor($user, $token, $now)) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }

                $hasher = $this->hashing->driver();
                $passwordHash = $hasher->make($password);
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

                if (($hasher->info($passwordHash)['algoName'] ?? null) !== 'argon2id'
                    || ! $invitation->isUsableFor($user, $token, $now)) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }

                $timestamp = $now->format('Y-m-d H:i:sP');

                if ($this->connection->table('users')->where('id', $recipientId)
                    ->where('account_state', AccountState::Pending->value)->update([
                        'password' => $passwordHash,
                        'account_state' => AccountState::Active->value,
                        'account_access_version' => $userRow->account_access_version + 1,
                        'remember_token' => null,
                        'updated_at' => $timestamp,
                    ]) !== 1) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }

                if ($this->connection->table('user_invitations')->where('user_id', $recipientId)
                    ->where('token_hash', $invitationRow->token_hash)
                    ->whereNull('consumed_at')->whereNull('revoked_at')
                    ->update(['consumed_at' => $timestamp]) !== 1) {
                    throw new RuntimeException('Invitation activation could not be completed.');
                }

                $this->connection->table('sessions')->where('user_id', $recipientId)->delete();
                (new AccountLifecycleAudit($this->connection))->record($recipientId, $recipientId, 'invitation_activated',
                    AccountState::Pending->value, AccountState::Active->value, $userRow->account_access_version + 1);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException('Invitation activation could not be completed.');
        }
    }

    /** @param array<string, mixed> $attributes */
    private function userSnapshot(array $attributes): User
    {
        $user = new User;
        $user->setConnection($this->connection->getName());
        $user->setRawAttributes($attributes, true);
        $user->exists = true;

        return $user;
    }
}
