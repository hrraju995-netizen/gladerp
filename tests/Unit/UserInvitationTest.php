<?php

namespace Tests\Unit;

use App\Models\User;
use App\Models\UserInvitation;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class UserInvitationTest extends TestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_pending_account_can_use_a_matching_invitation_before_expiry(): void
    {
        [$user, $invitation] = $this->snapshots();

        $this->assertTrue($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-14T12:00:00Z')));
        $this->assertFalse($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-15T00:00:00Z')));
        $this->assertFalse($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-13T23:59:59Z')));
    }

    public function test_expiry_is_twenty_four_elapsed_hours_across_a_clock_change(): void
    {
        $issuedAt = new DateTimeImmutable('2026-11-01 00:30:00', new \DateTimeZone('America/New_York'));

        $this->assertSame(86400, UserInvitation::expiresAt($issuedAt)->getTimestamp() - $issuedAt->getTimestamp());
    }

    public function test_changed_account_identity_or_state_denies_an_otherwise_valid_token(): void
    {
        foreach ([['id' => 8], ['email' => 'different@example.invalid'], ['account_state' => 'active'],
            ['account_state' => 'disabled'], ['account_state' => null], ['account_state' => 'unknown']] as $changes) {
            [$user, $invitation] = $this->snapshots();
            $user->setRawAttributes(array_replace($user->getAttributes(), $changes));

            $this->assertFalse($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-14T12:00:00Z')));
        }
    }

    public function test_consumed_revoked_missing_or_wrong_duration_invitations_are_denied(): void
    {
        foreach ([['consumed_at' => '2026-11-14 01:00:00+00:00'], ['revoked_at' => '2026-11-14 01:00:00+00:00'],
            ['issued_at' => null], ['expires_at' => null], ['expires_at' => 'not-a-timestamp'],
            ['expires_at' => '2026-11-16 00:00:00+00:00']] as $changes) {
            [$user, $invitation] = $this->snapshots();
            $invitation->setRawAttributes(array_replace($invitation->getAttributes(), $changes));

            $this->assertFalse($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-14T12:00:00Z')));
        }
    }

    public function test_wrong_token_and_replaced_verifier_deny_the_old_invitation(): void
    {
        [$user, $invitation] = $this->snapshots();
        $now = new DateTimeImmutable('2026-11-14T12:00:00Z');
        $this->assertFalse($invitation->isUsableFor($user, str_repeat('b', 64), $now));
        $this->assertFalse($invitation->isUsableFor($user, '', $now));
        $invitation->setRawAttributes(array_replace($invitation->getAttributes(), ['token_hash' => hash('sha256', str_repeat('b', 64))]));
        $this->assertFalse($invitation->isUsableFor($user, self::TOKEN, $now));
        $this->assertTrue($invitation->isUsableFor($user, str_repeat('b', 64), $now));
    }

    public function test_verification_does_not_consume_the_invitation_or_activate_the_user(): void
    {
        [$user, $invitation] = $this->snapshots();
        $beforeUser = $user->getAttributes();
        $beforeInvitation = $invitation->getAttributes();

        $this->assertTrue($invitation->isUsableFor($user, self::TOKEN, new DateTimeImmutable('2026-11-14T12:00:00Z')));
        $this->assertSame($beforeUser, $user->getAttributes());
        $this->assertSame($beforeInvitation, $invitation->getAttributes());
        $this->assertArrayNotHasKey('token_hash', $invitation->toArray());
    }

    /**
     * Hydrated synthetic snapshots only: no factory, persistence or relation loading.
     *
     * @return array{User, UserInvitation}
     */
    private function snapshots(): array
    {
        $user = new class extends User
        {
            public function getConnection(): never
            {
                throw new \LogicException('Synthetic user must not resolve a database connection.');
            }
        };
        $user->setRawAttributes(['id' => 7, 'email' => 'invitee@example.invalid', 'account_state' => 'pending']);
        $invitation = new class extends UserInvitation
        {
            public function getConnection(): never
            {
                throw new \LogicException('Synthetic invitation must not resolve a database connection.');
            }
        };
        $invitation->setRawAttributes([
            'user_id' => 7,
            'email' => 'invitee@example.invalid',
            'token_hash' => hash('sha256', self::TOKEN),
            'issued_at' => '2026-11-14 00:00:00+00:00',
            'expires_at' => '2026-11-15 00:00:00+00:00',
            'consumed_at' => null,
            'revoked_at' => null,
        ]);

        return [$user, $invitation];
    }
}
