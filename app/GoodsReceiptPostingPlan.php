<?php

declare(strict_types=1);

namespace App;

use DomainException;

/** Quantity projection. A posting adapter must authorize and lock the order, receipt and ledger
 * before deriving these inputs, and commit the entire plan and audit in one transaction.
 */
final readonly class GoodsReceiptPostingPlan
{
    /** @param list<StockPostingRequest> $entries @param array<string, string> $remainingByOrderLine */
    private function __construct(public array $entries, public array $remainingByOrderLine, public bool $replayed) {}

    /**
     * @param  array<string, string>  $receivedByOrderLine  Effective totals, including any prior posting of this receipt.
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this receipt's ledger identity.
     */
    public static function prepare(TradeOrderDocument $order, TradeFulfilmentDraft $receipt, int $expectedVersion,
        int $actorId, array $receivedByOrderLine, array $postedHashes): self
    {
        $request = $receipt->request;
        if ($request->orderKind !== TradeOrderKind::Purchase || $receipt->state !== OrderApprovalState::Approved
            || $receipt->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Goods Receipt.');
        }
        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($request->lines)) {
            throw new DomainException('Incomplete receipt posting requires reconciliation.');
        }
        $entries = [];
        foreach ($request->lines as $line) {
            $key = $line['order_line_key'];
            $entry = new StockPostingRequest(StockMovementKind::Receipt, $actorId, $line['product_id'],
                $request->warehouseId, 'goods_receipt', $request->requestKey, $key, $line['quantity']);
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting receipt posting requires reconciliation.');
                }
                $receivedByOrderLine[$key] = StockQuantity::from($receivedByOrderLine[$key] ?? null, 18)
                    ->minus($entry->quantity)->decimal();
            } else {
                $entries[] = $entry;
            }
        }

        return new self($entries, $request->remainingAfter($order, $receivedByOrderLine), $replayed);
    }
}
