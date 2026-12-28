<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/**
 * First-stage Sales Invoice document linked to a single posted Sales Delivery,
 * preserving full-precision line amounts, single Half-Up invoice subtotal rounding,
 * independent review workflow (no self-approval) and receivable evaluation.
 */
final readonly class SalesInvoiceDocument
{
    /**
     * @param  list<array{
     *     order_line_key: string,
     *     product_id: int,
     *     quantity: string,
     *     unit_price_bdt: string,
     *     unrounded_amount_bdt: string
     * }>  $lines
     */
    private function __construct(
        public string $invoiceKey,
        public string $deliveryKey,
        public int $deliveryVersion,
        public string $orderKey,
        public int $customerId,
        public int $warehouseId,
        public string $invoiceDate,
        public array $lines,
        public string $unroundedSubtotalBdt,
        public string $goodsSubtotalBdt,
        public string $creationFingerprint,
        public OrderApprovalWorkflow $workflow,
    ) {}

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @param  array<string, string>  $alreadyInvoicedByLine
     * @param  array<mixed>  $requestedLines
     */
    public static function draft(
        string $invoiceKey,
        string $deliveryKey,
        int $deliveryVersion,
        string $orderKey,
        int $customerId,
        int $warehouseId,
        string $invoiceDate,
        array $deliveryLines,
        array $alreadyInvoicedByLine,
        array $requestedLines,
        int $creatorId,
    ): self {
        self::validateKeys($invoiceKey, $deliveryKey, $orderKey);
        self::validateIds($deliveryVersion, $customerId, $warehouseId, $creatorId);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($invoiceDate);
        $calculated = self::normalizeAndCalculateLines($deliveryLines, $alreadyInvoicedByLine, $requestedLines);
        $hash = self::computeHash(
            $invoiceKey,
            $deliveryKey,
            $deliveryVersion,
            $orderKey,
            $customerId,
            $warehouseId,
            $normalizedDate,
            $calculated['lines'],
            $calculated['unrounded_subtotal_bdt'],
            $calculated['goods_subtotal_bdt'],
        );
        $workflow = OrderApprovalWorkflow::draft($creatorId, $hash);

        return new self(
            $invoiceKey,
            $deliveryKey,
            $deliveryVersion,
            $orderKey,
            $customerId,
            $warehouseId,
            $normalizedDate,
            $calculated['lines'],
            $calculated['unrounded_subtotal_bdt'],
            $calculated['goods_subtotal_bdt'],
            hash('sha256', $creatorId.':'.$hash),
            $workflow,
        );
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @param  array<string, string>  $alreadyInvoicedExcludingSelfByLine
     * @param  array<mixed>  $requestedLines
     */
    public function revise(
        int $actorId,
        int $expectedVersion,
        string $invoiceDate,
        array $deliveryLines,
        array $alreadyInvoicedExcludingSelfByLine,
        array $requestedLines,
    ): self {
        if ($actorId < 1 || $expectedVersion < 1) {
            throw new DomainException('Invalid sales invoice revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($invoiceDate);
        $calculated = self::normalizeAndCalculateLines($deliveryLines, $alreadyInvoicedExcludingSelfByLine, $requestedLines);
        $hash = self::computeHash(
            $this->invoiceKey,
            $this->deliveryKey,
            $this->deliveryVersion,
            $this->orderKey,
            $this->customerId,
            $this->warehouseId,
            $normalizedDate,
            $calculated['lines'],
            $calculated['unrounded_subtotal_bdt'],
            $calculated['goods_subtotal_bdt'],
        );
        $nextWorkflow = $this->workflow->revise($actorId, $expectedVersion, $hash);
        if ($nextWorkflow === $this->workflow) {
            return $this;
        }

        return new self(
            $this->invoiceKey,
            $this->deliveryKey,
            $this->deliveryVersion,
            $this->orderKey,
            $this->customerId,
            $this->warehouseId,
            $normalizedDate,
            $calculated['lines'],
            $calculated['unrounded_subtotal_bdt'],
            $calculated['goods_subtotal_bdt'],
            $this->creationFingerprint,
            $nextWorkflow,
        );
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->submit($actorId, $expectedVersion));
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return $this->withWorkflow($this->workflow->approve($actorId, $expectedVersion));
    }

    public function returnToDraft(int $actorId, int $expectedVersion, string $reason): self
    {
        if ($this->workflow->state !== OrderApprovalState::Submitted) {
            throw new DomainException('Only a submitted sales invoice can be returned to draft.');
        }
        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Provide a valid return reason for the sales invoice draft.');
        }

        return $this->withWorkflow($this->workflow->returnToDraft($actorId, $expectedVersion));
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @param  array<string, string>  $alreadyInvoicedExcludingSelfByLine
     * @return array<string, string>
     */
    public function remainingDeliveryQuantities(array $deliveryLines, array $alreadyInvoicedExcludingSelfByLine): array
    {
        $catalog = self::validateDeliveryCatalog($deliveryLines, $alreadyInvoicedExcludingSelfByLine);
        $invoicedNow = [];
        foreach ($this->lines as $line) {
            $key = $line['order_line_key'];
            if (! isset($catalog[$key]) || $catalog[$key]['product_id'] !== $line['product_id']) {
                throw new DomainException('Sales invoice line does not match the posted delivery.');
            }
            $invoicedNow[$key] = StockQuantity::from($line['quantity'], 18);
        }

        $remaining = [];
        foreach ($catalog as $key => $info) {
            $used = $info['already_invoiced'];
            if (isset($invoicedNow[$key])) {
                $used = $used->plus($invoicedNow[$key]);
            }
            $remaining[$key] = $info['delivered']->minus($used)->decimal();
        }

        return $remaining;
    }

    /**
     * @param  array<array-key, mixed>  $chargeConfirmations
     */
    public function evaluateReceivable(?string $printedTotalBdt = null, array $chargeConfirmations = []): SupplierBillPayable
    {
        if ($this->workflow->state !== OrderApprovalState::Approved) {
            throw new DomainException('Sales Invoice must be approved before receivable determination.');
        }

        $evaluationLines = [];
        foreach ($this->lines as $line) {
            $evaluationLines[] = [
                'order_line_key' => $line['order_line_key'],
                'product_id' => $line['product_id'],
                'quantity' => $line['quantity'],
                'unit_price_bdt' => $line['unit_price_bdt'],
            ];
        }

        $evaluation = SupplierBillPayable::evaluate($evaluationLines, $printedTotalBdt, $chargeConfirmations);
        if ($evaluation->goodsSubtotalBdt !== $this->goodsSubtotalBdt) {
            throw new DomainException('Sales Invoice line amounts do not match stored invoice subtotal.');
        }

        return $evaluation;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function restore(array $data): self
    {
        $documentKeys = [
            'invoice_key', 'delivery_key', 'delivery_version', 'order_key', 'customer_id',
            'warehouse_id', 'invoice_date', 'lines', 'unrounded_subtotal_bdt',
            'goods_subtotal_bdt', 'creation_hash',
        ];
        OrderApprovalWorkflow::assertDocumentKeys($data, $documentKeys, 'Invalid sales invoice snapshot.');
        if (! is_string($data['invoice_key']) || ! is_string($data['delivery_key']) || ! is_string($data['order_key'])
            || ! is_int($data['delivery_version']) || ! is_int($data['customer_id']) || ! is_int($data['warehouse_id'])
            || ! is_array($data['lines']) || ! is_string($data['unrounded_subtotal_bdt'])
            || ! is_string($data['goods_subtotal_bdt']) || ! is_string($data['creation_hash'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['creation_hash']) !== 1) {
            throw new DomainException('Malformed sales invoice snapshot.');
        }

        self::validateKeys($data['invoice_key'], $data['delivery_key'], $data['order_key']);
        self::validateIds($data['delivery_version'], $data['customer_id'], $data['warehouse_id'], 1);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($data['invoice_date']);

        if (! array_is_list($data['lines']) || $data['lines'] === [] || count($data['lines']) > 1000) {
            throw new DomainException('Sales invoice snapshot requires 1 to 1000 lines.');
        }

        $normalizedLines = [];
        $unroundedAmounts = [];
        $seenLines = [];
        foreach ($data['lines'] as $line) {
            if (! is_array($line)) {
                throw new DomainException('Malformed sales invoice snapshot line.');
            }
            $lineKeys = ['order_line_key', 'product_id', 'quantity', 'unit_price_bdt'];
            if (array_diff($lineKeys, array_keys($line)) !== []
                || ! is_string($line['order_line_key'])
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['order_line_key']) !== 1
                || isset($seenLines[$line['order_line_key']])
                || ! is_int($line['product_id']) || $line['product_id'] < 1) {
                throw new DomainException('Invalid sales invoice snapshot line identity.');
            }
            $seenLines[$line['order_line_key']] = true;
            $qty = StockQuantity::from($line['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Sales invoice snapshot quantity must be positive.');
            }
            $price = SupplierBillUnitPrice::decimal($line['unit_price_bdt']);
            $unrounded = (string) BigDecimal::of($qty->decimal())->multipliedBy($price)->strippedOfTrailingZeros();
            if (isset($line['unrounded_amount_bdt']) && $line['unrounded_amount_bdt'] !== $unrounded) {
                throw new DomainException('Stored sales invoice line amount mismatch.');
            }
            $unroundedAmounts[] = $unrounded;
            $normalizedLines[] = [
                'order_line_key' => $line['order_line_key'],
                'product_id' => $line['product_id'],
                'quantity' => $qty->decimal(),
                'unit_price_bdt' => $price,
                'unrounded_amount_bdt' => $unrounded,
            ];
        }

        $totals = SupplierBillPayable::subtotalFromUnroundedAmounts($unroundedAmounts);
        if ($totals['unrounded_subtotal_bdt'] !== $data['unrounded_subtotal_bdt']
            || $totals['goods_subtotal_bdt'] !== $data['goods_subtotal_bdt']) {
            throw new DomainException('Stored sales invoice subtotal mismatch.');
        }

        $expectedHash = self::computeHash(
            $data['invoice_key'],
            $data['delivery_key'],
            $data['delivery_version'],
            $data['order_key'],
            $data['customer_id'],
            $data['warehouse_id'],
            $normalizedDate,
            $normalizedLines,
            $totals['unrounded_subtotal_bdt'],
            $totals['goods_subtotal_bdt'],
        );
        $workflow = OrderApprovalWorkflow::restoreFromDocument($data, $expectedHash);

        return new self(
            $data['invoice_key'],
            $data['delivery_key'],
            $data['delivery_version'],
            $data['order_key'],
            $data['customer_id'],
            $data['warehouse_id'],
            $normalizedDate,
            $normalizedLines,
            $totals['unrounded_subtotal_bdt'],
            $totals['goods_subtotal_bdt'],
            $data['creation_hash'],
            $workflow,
        );
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return [
            'invoice_key' => $this->invoiceKey,
            'delivery_key' => $this->deliveryKey,
            'delivery_version' => $this->deliveryVersion,
            'order_key' => $this->orderKey,
            'customer_id' => $this->customerId,
            'warehouse_id' => $this->warehouseId,
            'invoice_date' => $this->invoiceDate,
            'unrounded_subtotal_bdt' => $this->unroundedSubtotalBdt,
            'goods_subtotal_bdt' => $this->goodsSubtotalBdt,
            'creation_hash' => $this->creationFingerprint,
            'lines' => $this->lines,
            ...$this->workflow->snapshot(),
        ];
    }

    private function withWorkflow(OrderApprovalWorkflow $workflow): self
    {
        return new self(
            $this->invoiceKey,
            $this->deliveryKey,
            $this->deliveryVersion,
            $this->orderKey,
            $this->customerId,
            $this->warehouseId,
            $this->invoiceDate,
            $this->lines,
            $this->unroundedSubtotalBdt,
            $this->goodsSubtotalBdt,
            $this->creationFingerprint,
            $workflow,
        );
    }

    private static function validateKeys(string $invoiceKey, string $deliveryKey, string $orderKey): void
    {
        foreach ([$invoiceKey, $deliveryKey, $orderKey] as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid sales invoice, delivery or order UUID.');
            }
        }
    }

    private static function validateIds(int $deliveryVersion, int $customerId, int $warehouseId, int $actorId): void
    {
        if ($deliveryVersion < 1 || $deliveryVersion > 2147483647 || $customerId < 1 || $warehouseId < 1 || $actorId < 1) {
            throw new DomainException('Invalid sales invoice revision, customer, warehouse or actor identity.');
        }
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @param  array<string, string>  $alreadyInvoicedByLine
     * @return array<string, array{product_id: int, delivered: StockQuantity, already_invoiced: StockQuantity, available: StockQuantity}>
     */
    private static function validateDeliveryCatalog(array $deliveryLines, array $alreadyInvoicedByLine): array
    {
        if (! array_is_list($deliveryLines) || $deliveryLines === [] || count($deliveryLines) > 1000) {
            throw new DomainException('Posted sales delivery lines are required.');
        }
        if (count($alreadyInvoicedByLine) !== count($deliveryLines)) {
            throw new DomainException('Complete delivery invoicing totals are required.');
        }

        $catalog = [];
        foreach ($deliveryLines as $line) {
            if (! is_array($line) || ! is_string($line['order_line_key'] ?? null)
                || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $line['order_line_key']) !== 1
                || ! is_int($line['product_id'] ?? null) || $line['product_id'] < 1
                || isset($catalog[$line['order_line_key']])) {
                throw new DomainException('Invalid posted delivery line reference.');
            }
            $key = $line['order_line_key'];
            $delivered = StockQuantity::from($line['quantity'] ?? null, 18);
            if ($delivered->isZero()) {
                throw new DomainException('Delivered quantity must be positive.');
            }
            if (! array_key_exists($key, $alreadyInvoicedByLine)) {
                throw new DomainException('Missing prior invoiced total for delivery line.');
            }
            $alreadyInvoiced = StockQuantity::from($alreadyInvoicedByLine[$key], 18);
            $available = $delivered->minus($alreadyInvoiced);
            $catalog[$key] = [
                'product_id' => $line['product_id'],
                'delivered' => $delivered,
                'already_invoiced' => $alreadyInvoiced,
                'available' => $available,
            ];
        }

        return $catalog;
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $deliveryLines
     * @param  array<string, string>  $alreadyInvoicedByLine
     * @param  array<mixed>  $requestedLines
     * @return array{
     *     lines: list<array{order_line_key: string, product_id: int, quantity: string, unit_price_bdt: string, unrounded_amount_bdt: string}>,
     *     unrounded_subtotal_bdt: string,
     *     goods_subtotal_bdt: string
     * }
     */
    private static function normalizeAndCalculateLines(array $deliveryLines, array $alreadyInvoicedByLine, array $requestedLines): array
    {
        $catalog = self::validateDeliveryCatalog($deliveryLines, $alreadyInvoicedByLine);
        if (! array_is_list($requestedLines) || $requestedLines === [] || count($requestedLines) > count($catalog)) {
            throw new DomainException('Sales invoice requires between 1 and '.count($catalog).' lines.');
        }

        $requestedByKey = [];
        foreach ($requestedLines as $line) {
            if (! is_array($line) || count($line) !== 3 || ! is_string($line['order_line_key'] ?? null)
                || ! array_key_exists('quantity', $line) || ! array_key_exists('unit_price_bdt', $line)) {
                throw new DomainException('Invalid sales invoice line input.');
            }
            $key = $line['order_line_key'];
            if (! isset($catalog[$key]) || isset($requestedByKey[$key])) {
                throw new DomainException('Unknown or duplicate sales invoice order line.');
            }
            $qty = StockQuantity::from($line['quantity'], 18);
            if ($qty->isZero()) {
                throw new DomainException('Sales invoice line quantity must be positive.');
            }
            $catalog[$key]['available']->minus($qty);
            $price = SupplierBillUnitPrice::decimal($line['unit_price_bdt']);
            $unrounded = (string) BigDecimal::of($qty->decimal())->multipliedBy($price)->strippedOfTrailingZeros();
            $requestedByKey[$key] = [
                'order_line_key' => $key,
                'product_id' => $catalog[$key]['product_id'],
                'quantity' => $qty->decimal(),
                'unit_price_bdt' => $price,
                'unrounded_amount_bdt' => $unrounded,
            ];
        }

        $normalized = [];
        $unroundedAmounts = [];
        foreach ($deliveryLines as $deliveryLine) {
            $key = $deliveryLine['order_line_key'];
            if (! isset($requestedByKey[$key])) {
                continue;
            }
            $normalized[] = $requestedByKey[$key];
            $unroundedAmounts[] = $requestedByKey[$key]['unrounded_amount_bdt'];
        }

        $totals = SupplierBillPayable::subtotalFromUnroundedAmounts($unroundedAmounts);
        if ($totals['unrounded_subtotal_bdt'] === null || $totals['goods_subtotal_bdt'] === null) {
            throw new DomainException('Sales invoice subtotal could not be calculated.');
        }

        return [
            'lines' => $normalized,
            'unrounded_subtotal_bdt' => $totals['unrounded_subtotal_bdt'],
            'goods_subtotal_bdt' => $totals['goods_subtotal_bdt'],
        ];
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string, unit_price_bdt: string, unrounded_amount_bdt: string}>  $lines
     */
    private static function computeHash(
        string $invoiceKey,
        string $deliveryKey,
        int $deliveryVersion,
        string $orderKey,
        int $customerId,
        int $warehouseId,
        string $invoiceDate,
        array $lines,
        string $unroundedSubtotalBdt,
        string $goodsSubtotalBdt,
    ): string {
        return hash('sha256', json_encode([
            'sales_invoice',
            $invoiceKey,
            $deliveryKey,
            $deliveryVersion,
            $orderKey,
            $customerId,
            $warehouseId,
            $invoiceDate,
            $lines,
            $unroundedSubtotalBdt,
            $goodsSubtotalBdt,
        ], JSON_THROW_ON_ERROR));
    }
}
