<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Quantity and ledger projection for Stage 2 Stock Transfer Receipt.
 * Enforces exact replay verification and remaining in-transit calculation without
 * double-subtracting on retry.
 */
final readonly class StockTransferReceiptPostingPlan
{
    /**
     * @param  list<StockPostingRequest>  $entries
     * @param  array<string, string>  $remainingInTransitByLine
     */
    private function __construct(
        public array $entries,
        public array $remainingInTransitByLine,
        public bool $replayed,
    ) {}

    /**
     * @param  list<array{line_key: string, product_id: int, dispatch_ledger_entry_id: int, dispatched_quantity: string}>  $dispatchedLines
     * @param  array<string, string>  $alreadyReceivedByLine  Effective posted receipt totals including any prior posting of this receipt.
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this receipt's ledger identity.
     */
    public static function prepare(
        StockTransferReceiptDocument $receipt,
        int $expectedVersion,
        int $actorId,
        array $dispatchedLines,
        array $alreadyReceivedByLine,
        array $postedHashes,
    ): self {
        if ($actorId < 1
            || $receipt->workflow->state !== OrderApprovalState::Approved
            || $receipt->workflow->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Stock Transfer Receipt.');
        }

        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($receipt->lines)) {
            throw new DomainException('Incomplete stock transfer receipt posting requires reconciliation.');
        }

        $entries = [];
        foreach ($receipt->lines as $line) {
            $key = $line['transfer_line_key'];
            $entry = new StockPostingRequest(
                StockMovementKind::TransferReceipt,
                $actorId,
                $line['product_id'],
                $receipt->destinationWarehouseId,
                'stock_transfer_receipt',
                $receipt->receiptKey,
                $key,
                $line['quantity'],
                null,
                $line['dispatch_ledger_entry_id'],
            );
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting stock transfer receipt posting requires reconciliation.');
                }
                $alreadyReceivedByLine[$key] = StockQuantity::from($alreadyReceivedByLine[$key] ?? null, 18)
                    ->minus($entry->quantity)->decimal();
            } else {
                $entries[] = $entry;
            }
        }

        return new self(
            $entries,
            $receipt->remainingInTransitByLine($dispatchedLines, $alreadyReceivedByLine),
            $replayed,
        );
    }
}
