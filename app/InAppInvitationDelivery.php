<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Request-scoped invitation delivery implementation that returns a one-time 24-hour
 * activation link to the issuing administrator without writing tokens to logs or disk.
 */
final class InAppInvitationDelivery implements InvitationDelivery
{
    /** @var array<int, array{email: string, activation_path: string, expires_at: string}> */
    private array $issued = [];

    public function isAvailable(): bool
    {
        return true;
    }

    public function send(string $email, int $userId, #[\SensitiveParameter] string $token, DateTimeImmutable $expiresAt): void
    {
        $this->issued[$userId] = [
            'email' => $email,
            'activation_path' => route('erp.invitation.show', ['user' => $userId, 'token' => $token], false),
            'expires_at' => $expiresAt->format('Y-m-d H:i:sP'),
        ];
    }

    /**
     * Retrieve and immediately clear the issued activation link from memory.
     *
     * @return array{email: string, activation_path: string, expires_at: string}|null
     */
    public function consumeIssuedFor(int $userId): ?array
    {
        $entry = $this->issued[$userId] ?? null;
        unset($this->issued[$userId]);

        return $entry;
    }
}
