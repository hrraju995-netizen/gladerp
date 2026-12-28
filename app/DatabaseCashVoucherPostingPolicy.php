<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Enforces approved dual-control authorization before Cash/Bank Debit or Credit Voucher posting.
 */
final class DatabaseCashVoucherPostingPolicy implements CashVoucherPostingAuthorization
{
    public function authorize(CashVoucherDocument $document, int $actorId): void
    {
        if ($actorId < 1
            || $document->workflow->state !== OrderApprovalState::Approved
            || $document->workflow->approvedBy === null
            || $document->workflow->approvedBy === $document->workflow->creatorId
            || $document->workflow->approvedContentHash !== $document->workflow->contentHash) {
            throw new DomainException('Cash voucher requires an independently approved document before posting.');
        }
    }
}
