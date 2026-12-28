<?php

declare(strict_types=1);

namespace App;

use Illuminate\Database\Connection;

/**
 * Unbound Contra Transfer posting policy: no concrete implementation or container binding
 * exists until Q28 cash/bank transfer authorization, fee rules, and fiscal period rules
 * are explicitly approved by the owner.
 */
interface ContraTransferPostingAuthorization
{
    public function authorizeContraTransferPosting(
        Connection $connection,
        string $transferKey,
        int $sourceAccountId,
        int $destinationAccountId,
        string $amountBdt,
        int $actorId,
        string $postingDate,
    ): void;
}
