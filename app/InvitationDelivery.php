<?php

namespace App;

use DateTimeImmutable;

interface InvitationDelivery
{
    public function isAvailable(): bool;

    public function send(string $email, int $userId, #[\SensitiveParameter] string $token, DateTimeImmutable $expiresAt): void;
}
