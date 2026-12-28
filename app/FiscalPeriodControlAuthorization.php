<?php

declare(strict_types=1);

namespace App;

/**
 * Fail-closed governance boundary for activating or reopening fiscal period locks.
 *
 * Intentionally left unbound until period close/reopen rules and separation of duties
 * (Q11, Q29) are finalized and explicitly bound in the container.
 */
interface FiscalPeriodControlAuthorization
{
    public function authorize(FiscalPeriodLockRequestDocument $document, int $actorId): void;
}
