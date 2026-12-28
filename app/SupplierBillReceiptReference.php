<?php

declare(strict_types=1);

namespace App;

use DomainException;

/** Internal reference from locked records. Received quantities do not establish unbilled quantities. */
final readonly class SupplierBillReceiptReference
{
    /** @param list<array{order_line_key: string, product_id: int, quantity: string}> $lines */
    private function __construct(
        public int $supplierId,
        public int $warehouseId,
        public string $orderKey,
        public int $orderVersion,
        public string $receiptKey,
        public int $receiptVersion,
        public array $lines,
    ) {}

    public static function fromPosting(TradeOrderDocument $order, TradeFulfilmentDraft $receipt,
        string $postedReceiptKey, string $postedOrderKey, int $postedVersion, string $postedHash): self
    {
        $source = $receipt->request;
        if ($order->kind !== TradeOrderKind::Purchase || $source->orderKind !== TradeOrderKind::Purchase
            || $order->workflow->state !== OrderApprovalState::Approved || $receipt->state !== OrderApprovalState::Approved
            || $source->orderKey !== $order->orderKey || $source->warehouseId !== $order->warehouseId
            || $source->orderVersion !== $order->workflow->version || $source->orderContentHash !== $order->workflow->contentHash
            || $postedReceiptKey !== $source->requestKey || $postedOrderKey !== $order->orderKey
            || $postedVersion !== $receipt->version || ! hash_equals($source->fingerprint(), $postedHash)) {
            throw new DomainException('Goods Receipt reference does not match the approved purchase and posting record.');
        }

        return new self($order->partyId, $order->warehouseId, $order->orderKey, $source->orderVersion,
            $source->requestKey, $receipt->version, $source->lines);
    }

    /**
     * Project the remaining quantities after one partial bill. A persistence caller must lock this
     * receipt and read effective billed totals for this receipt in the same transaction as the bill.
     *
     * @param  array<string, string>  $billedByLine  Complete receipt-line totals, with explicit zeroes.
     * @param  list<array{order_line_key: string, quantity: string}>  $billLines
     * @return array<string, string> Remaining quantities keyed by line within this receipt.
     */
    public function remainingAfterBill(array $billedByLine, array $billLines): array
    {
        if (count($billedByLine) !== count($this->lines) || ! array_is_list($billLines)
            || $billLines === [] || count($billLines) > count($this->lines)) {
            throw new DomainException('Incomplete receipt totals or invalid bill lines.');
        }

        $remaining = $this->availableQuantities($billedByLine);

        $seen = [];
        foreach ($billLines as $line) {
            if (! is_array($line) || count($line) !== 2 || ! is_string($key = $line['order_line_key'] ?? null)
                || ! isset($remaining[$key]) || isset($seen[$key])) {
                throw new DomainException('Unknown or repeated receipt line on supplier bill.');
            }
            $quantity = StockQuantity::from($line['quantity'] ?? null, 18);
            if ($quantity->isZero()) {
                throw new DomainException('Bill quantity must be positive.');
            }
            $remaining[$key] = StockQuantity::from($remaining[$key], 18)->minus($quantity)->decimal();
            $seen[$key] = true;
        }

        return $remaining;
    }

    /**
     * @param  list<array{receipt: self, billed: array<string, string>, lines: list<array{order_line_key: string, quantity: string}>}>  $allocations
     * @return array<string, array<string, string>> Remaining quantities by receipt and original order line.
     */
    public static function remainingByReceipt(int $supplierId, int $warehouseId, array $allocations): array
    {
        if ($allocations === [] || ! array_is_list($allocations)) {
            throw new DomainException('A supplier bill requires receipt allocations.');
        }

        $remaining = [];
        foreach ($allocations as $allocation) {
            $receipt = $allocation['receipt'] ?? null;
            if (! $receipt instanceof self || $receipt->supplierId !== $supplierId || $receipt->warehouseId !== $warehouseId
                || isset($remaining[$receipt->receiptKey]) || ! is_array($allocation['billed'] ?? null)
                || ! is_array($allocation['lines'] ?? null)) {
                throw new DomainException('Invalid or repeated Goods Receipt for this supplier bill.');
            }
            $remaining[$receipt->receiptKey] = $receipt->remainingAfterBill($allocation['billed'], $allocation['lines']);
        }

        return $remaining;
    }

    /** @param array<string, string> $billedByLine @return array<string, string> */
    public function availableQuantities(array $billedByLine): array
    {
        if (count($billedByLine) !== count($this->lines)) {
            throw new DomainException('Incomplete receipt totals.');
        }
        $remaining = [];
        foreach ($this->lines as $line) {
            $key = $line['order_line_key'];
            $received = StockQuantity::from($line['quantity'], 18);
            $remaining[$key] = $received->minus(StockQuantity::from($billedByLine[$key] ?? null, 18))->decimal();
        }

        return $remaining;
    }
}
