<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Untrusted Goods Receipt / Delivery quantity intent, never a posted document.
 * The future adapter must authorize the actor, warehouse and delivery eligibility,
 * lock the current order and effective fulfilment records, and persist atomically.
 */
final readonly class TradeFulfilmentRequest
{
    /** @param list<array{order_line_key: string, product_id: int, quantity: string}> $lines */
    private function __construct(
        public string $requestKey,
        public TradeOrderKind $orderKind,
        public string $orderKey,
        public int $warehouseId,
        public int $orderVersion,
        public string $orderContentHash,
        public array $lines,
    ) {}

    /** @param array<mixed> $lines */
    public static function forOrder(string $requestKey, TradeOrderDocument $order, array $lines): self
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $requestKey) !== 1) {
            throw new DomainException('Invalid fulfilment request identity.');
        }
        if (! array_is_list($lines) || $lines === [] || count($lines) > 1000) {
            throw new DomainException('Fulfilment requires 1 to 1000 lines.');
        }
        $products = array_column($order->lines, 'product_id', 'line_key');
        $seen = [];
        $normalized = [];
        foreach ($lines as $line) {
            if (! is_array($line) || count($line) !== 2 || ! is_string($line['order_line_key'] ?? null)
                || ! array_key_exists('quantity', $line) || ! isset($products[$line['order_line_key']])) {
                throw new DomainException('Invalid fulfilment line.');
            }
            $key = $line['order_line_key'];
            if (isset($seen[$key])) {
                throw new DomainException('Duplicate fulfilment order line.');
            }
            $quantity = StockQuantity::from($line['quantity'], 18);
            $order->remainingAfter($key, StockQuantity::from('0', 18), $quantity);
            $seen[$key] = true;
            $normalized[] = ['order_line_key' => $key, 'product_id' => $products[$key], 'quantity' => $quantity->decimal()];
        }

        return new self($requestKey, $order->kind, $order->orderKey, $order->warehouseId, $order->workflow->version, $order->workflow->contentHash, $normalized);
    }

    /**
     * Pure calculation, not a reservation. Totals must be freshly derived by a
     * trusted adapter under the same lock/transaction as future persistence.
     * Require exactly the requested keys; a missing total must not default to zero.
     *
     * @param  array<string, string>  $fulfilledByLine
     * @return array<string, string>
     */
    public function remainingAfter(TradeOrderDocument $currentOrder, array $fulfilledByLine): array
    {
        if ($currentOrder->kind !== $this->orderKind || $currentOrder->orderKey !== $this->orderKey
            || $currentOrder->warehouseId !== $this->warehouseId
            || $currentOrder->workflow->version !== $this->orderVersion
            || $currentOrder->workflow->contentHash !== $this->orderContentHash) {
            throw new DomainException('Fulfilment requires the current approved order revision.');
        }
        if (count($fulfilledByLine) !== count($this->lines)) {
            throw new DomainException('Complete fulfilment totals are required.');
        }
        $remaining = [];
        foreach ($this->lines as $line) {
            $key = $line['order_line_key'];
            if (! array_key_exists($key, $fulfilledByLine)) {
                throw new DomainException('Missing fulfilment total.');
            }
            $remaining[$key] = $currentOrder->remainingAfter(
                $key, StockQuantity::from($fulfilledByLine[$key], 18), StockQuantity::from($line['quantity'], 18),
            )->decimal();
        }

        return $remaining;
    }

    /**
     * Sum already verified effective fulfilment quantities for each requested line.
     * The caller must establish that every list is complete, authoritative and
     * read under the same lock as persistence. Empty lists explicitly mean no
     * effective records; an omitted line must never be interpreted as zero.
     * This calculation neither reserves quantities nor identifies duplicate records.
     *
     * @param  array<string, list<string>>  $effectiveQuantitiesByLine
     * @return array<string, string>
     */
    public function remainingAfterEffectiveQuantities(TradeOrderDocument $currentOrder, array $effectiveQuantitiesByLine): array
    {
        if (count($effectiveQuantitiesByLine) !== count($this->lines)) {
            throw new DomainException('Complete fulfilment records are required.');
        }

        $totals = [];
        foreach ($this->lines as $line) {
            $key = $line['order_line_key'];
            if (! array_key_exists($key, $effectiveQuantitiesByLine)
                || ! is_array($effectiveQuantitiesByLine[$key])
                || ! array_is_list($effectiveQuantitiesByLine[$key])) {
                throw new DomainException('A fulfilment record list is required for each line.');
            }
            $total = StockQuantity::from('0', 18);
            foreach ($effectiveQuantitiesByLine[$key] as $quantity) {
                $amount = StockQuantity::from($quantity, 18);
                if ($amount->isZero()) {
                    throw new DomainException('Effective fulfilment quantity must be positive.');
                }
                $total = $total->plus($amount);
            }
            $totals[$key] = $total->decimal();
        }

        return $this->remainingAfter($currentOrder, $totals);
    }

    /** Request identity/fingerprint alone does not enforce durable idempotency. */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->requestKey, $this->orderKind->value, $this->orderKey,
            $this->orderVersion, $this->orderContentHash, $this->warehouseId, $this->lines,
        ], JSON_THROW_ON_ERROR));
    }
}
