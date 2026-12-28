<?php

namespace App\Models;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Stored invitation eligibility, not an issuance or activation service.
 * Callers must lock and reload the user and invitation before consuming them.
 */
#[Hidden(['token_hash'])]
class UserInvitation extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $dateFormat = 'Y-m-d H:i:sP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'issued_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public static function expiresAt(DateTimeImmutable $issuedAt): DateTimeImmutable
    {
        return $issuedAt->setTimezone(new DateTimeZone('UTC'))->add(new DateInterval('PT24H'));
    }

    /**
     * The token must be a future issuer's 32-byte random value encoded as hex.
     * This method reads supplied model snapshots only and makes no database calls.
     */
    public function isUsableFor(User $user, #[\SensitiveParameter] string $token, DateTimeImmutable $now): bool
    {
        $account = $user->getAttributes();
        $invitation = $this->getAttributes();

        if (($account['account_state'] ?? null) !== AccountState::Pending->value
            || ! isset($account['id'], $account['email'], $invitation['user_id'], $invitation['email'])
            || (string) $account['id'] !== (string) $invitation['user_id']
            || $account['email'] !== $invitation['email']
            || ($invitation['consumed_at'] ?? null) !== null
            || ($invitation['revoked_at'] ?? null) !== null
            || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || ! is_string($invitation['token_hash'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/', $invitation['token_hash']) !== 1) {
            return false;
        }

        try {
            $issuedAt = $this->issued_at;
            $expiresAt = $this->expires_at;
        } catch (\InvalidArgumentException|\TypeError $exception) {
            return false;
        }

        if (! $issuedAt instanceof DateTimeInterface || ! $expiresAt instanceof DateTimeInterface
            || $expiresAt->getTimestamp() - $issuedAt->getTimestamp() !== 86400
            || $now < $issuedAt || $now >= $expiresAt) {
            return false;
        }

        return hash_equals($invitation['token_hash'], hash('sha256', $token));
    }
}
