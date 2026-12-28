<?php

namespace App;

use DateTimeImmutable;
use LogicException;

final class DisabledInvitationDelivery implements InvitationDelivery
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function send(string $email, int $userId, #[\SensitiveParameter] string $token, DateTimeImmutable $expiresAt): void
    {
        throw new LogicException('Invitation delivery is not enabled.');
    }
}
