<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Enforces independent dual-control approval before fiscal period lock or reopen execution.
 */
final class DatabaseFiscalPeriodControlPolicy implements FiscalPeriodControlAuthorization
{
    public function authorize(FiscalPeriodLockRequestDocument $document, int $actorId): void
    {
        if ($actorId < 1
            || $document->workflow->state !== OrderApprovalState::Approved
            || $document->workflow->approvedBy === null
            || $document->workflow->approvedBy === $document->workflow->creatorId
            || $document->workflow->approvedContentHash !== $document->workflow->contentHash) {
            throw new DomainException('Fiscal period control requires independent approval before execution.');
        }
    }
}
