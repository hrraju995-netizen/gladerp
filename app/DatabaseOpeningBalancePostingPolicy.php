<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Enforces independent approval and fingerprint integrity before COA opening balance cutover posting.
 */
final class DatabaseOpeningBalancePostingPolicy implements OpeningBalancePostingAuthorization
{
    public function authorize(FinancialOpeningBalanceDocument $document, int $actorId): void
    {
        if ($actorId < 1
            || $document->workflow->state !== OrderApprovalState::Approved
            || $document->workflow->approvedBy === null
            || $document->workflow->approvedBy === $document->workflow->creatorId
            || $document->workflow->approvedContentHash !== $document->workflow->contentHash) {
            throw new DomainException('Financial opening balance requires independent approval before posting.');
        }
    }
}
