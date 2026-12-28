<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Unrouted Warehouse Low-Stock Thresholds & Alert Evaluation service
 * (threshold configuration, ledger on-hand evaluation, acknowledgment audit,
 * and fail-closed notification delivery).
 *
 * External alert dispatch fails closed until a LowStockAlertDelivery channel
 * policy (Q36) is explicitly bound.
 */
final class LowStockAlertService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?LowStockAlertDelivery $alertDelivery = null,
    ) {}

    /**
     * @return array{
     *     threshold_id: string,
     *     warehouse_id: int,
     *     product_id: int,
     *     minimum_quantity: string,
     *     reorder_target_quantity: ?string,
     *     note: ?string,
     *     is_active: bool,
     *     version: int,
     * }
     */
    public function saveThreshold(
        Request $request,
        int $warehouseId,
        int $productId,
        ?int $expectedVersion,
        string $minimumQuantity,
        ?string $reorderTargetQuantity,
        ?string $note,
        bool $isActive = true,
    ): array {
        if ($warehouseId < 1 || $productId < 1) {
            throw new DomainException('Invalid warehouse or product identity for low-stock threshold.');
        }

        if ($expectedVersion !== null && ($expectedVersion < 1 || $expectedVersion > 2147483647)) {
            throw new DomainException('Invalid low-stock threshold version.');
        }

        return $this->inTransaction(
            $request,
            'inventory.alerts.configure',
            'Low-stock threshold update was not confirmed. Check warehouse threshold state before retrying.',
            function (int $actor) use (
                $warehouseId,
                $productId,
                $expectedVersion,
                $minimumQuantity,
                $reorderTargetQuantity,
                $note,
                $isActive,
            ): array {
                $this->requireActiveWarehouseAccess($actor, $warehouseId);
                $this->requireActiveProduct($productId);

                $stored = $this->connection->table('low_stock_thresholds')->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->first();

                $now = now('UTC');

                if ($stored === null) {
                    if ($expectedVersion !== null || ! $isActive) {
                        throw new DomainException('Creating a low-stock threshold requires an active initial configuration without expected_version.');
                    }

                    $doc = LowStockThresholdDocument::create(
                        warehouseId: $warehouseId,
                        productId: $productId,
                        minimumQuantity: $minimumQuantity,
                        reorderTargetQuantity: $reorderTargetQuantity,
                        note: $note,
                    );

                    $thresholdId = $this->connection->table('low_stock_thresholds')->insertGetId([
                        'warehouse_id' => $doc->warehouseId,
                        'product_id' => $doc->productId,
                        'minimum_quantity' => $doc->minimumQuantity,
                        'reorder_target_quantity' => $doc->reorderTargetQuantity,
                        'note' => $doc->note,
                        'is_active' => $doc->isActive,
                        'version' => $doc->version,
                        'updated_by' => $actor,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    if (! is_int($thresholdId) || $thresholdId < 1) {
                        throw new RuntimeException('Invalid low-stock threshold identity.');
                    }

                    if (! $this->connection->table('low_stock_threshold_events')->insert([
                        'threshold_id' => $thresholdId,
                        'warehouse_id' => $doc->warehouseId,
                        'product_id' => $doc->productId,
                        'actor_id' => $actor,
                        'action' => 'created',
                        'after_version' => $doc->version,
                        'before_values' => null,
                        'after_values' => json_encode($doc->snapshot(), JSON_THROW_ON_ERROR),
                        'recorded_at' => $now,
                    ])) {
                        throw new RuntimeException('Low-stock threshold event persistence failed.');
                    }

                    return [
                        'threshold_id' => (string) $thresholdId,
                        'warehouse_id' => $doc->warehouseId,
                        'product_id' => $doc->productId,
                        'minimum_quantity' => $doc->minimumQuantity,
                        'reorder_target_quantity' => $doc->reorderTargetQuantity,
                        'note' => $doc->note,
                        'is_active' => $doc->isActive,
                        'version' => $doc->version,
                    ];
                }

                if ($expectedVersion === null) {
                    throw new DomainException('Updating an existing low-stock threshold requires expected_version.');
                }

                $thresholdId = $this->identity($stored->id);
                $before = $this->restoreThreshold($stored);
                $after = $before->revise(
                    expectedVersion: $expectedVersion,
                    minimumQuantity: $minimumQuantity,
                    reorderTargetQuantity: $reorderTargetQuantity,
                    note: $note,
                    isActive: $isActive,
                );

                $changed = $this->connection->table('low_stock_thresholds')
                    ->where('id', $thresholdId)
                    ->where('version', $expectedVersion)
                    ->update([
                        'minimum_quantity' => $after->minimumQuantity,
                        'reorder_target_quantity' => $after->reorderTargetQuantity,
                        'note' => $after->note,
                        'is_active' => $after->isActive,
                        'version' => $after->version,
                        'updated_by' => $actor,
                        'updated_at' => $now,
                    ]);

                $action = 'revised';
                if ($before->isActive && ! $after->isActive) {
                    $action = 'deactivated';
                } elseif (! $before->isActive && $after->isActive) {
                    $action = 'reactivated';
                }

                if ($changed !== 1 || ! $this->connection->table('low_stock_threshold_events')->insert([
                    'threshold_id' => $thresholdId,
                    'warehouse_id' => $after->warehouseId,
                    'product_id' => $after->productId,
                    'actor_id' => $actor,
                    'action' => $action,
                    'after_version' => $after->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Low-stock threshold update failed.');
                }

                return [
                    'threshold_id' => (string) $thresholdId,
                    'warehouse_id' => $after->warehouseId,
                    'product_id' => $after->productId,
                    'minimum_quantity' => $after->minimumQuantity,
                    'reorder_target_quantity' => $after->reorderTargetQuantity,
                    'note' => $after->note,
                    'is_active' => $after->isActive,
                    'version' => $after->version,
                ];
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function evaluateWarehouseAlerts(Request $request, int $warehouseId): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for low-stock evaluation.');
        }

        return $this->inTransaction(
            $request,
            'inventory.alerts.view',
            'Warehouse low-stock alert report could not be verified.',
            function (int $actor) use ($warehouseId): array {
                $warehouse = $this->requireActiveWarehouseAccess($actor, $warehouseId);

                return $this->buildAlertReport($warehouseId, $warehouse['code'], $warehouse['name']);
            },
        );
    }

    /**
     * @return array{
     *     acknowledgment_key: string,
     *     threshold_id: string,
     *     warehouse_id: int,
     *     product_id: int,
     *     on_hand_quantity: string,
     *     minimum_quantity: string,
     *     replayed: bool,
     * }
     */
    public function acknowledgeAlert(
        Request $request,
        string $acknowledgmentKey,
        int $warehouseId,
        int $productId,
        string $note,
    ): array {
        $this->requireUuid($acknowledgmentKey);
        if ($warehouseId < 1 || $productId < 1) {
            throw new DomainException('Invalid warehouse or product identity for low-stock acknowledgment.');
        }
        if (! TradeReturnDocument::validConditionNote($note)) {
            throw new InvalidArgumentException('Low-stock acknowledgment note must be 1 to 250 visible non-control characters.');
        }

        return $this->inTransaction(
            $request,
            'inventory.alerts.acknowledge',
            'Low-stock alert acknowledgment was not confirmed. Reconcile using the original key.',
            function (int $actor) use ($acknowledgmentKey, $warehouseId, $productId, $note): array {
                $this->requireActiveWarehouseAccess($actor, $warehouseId);

                $storedThreshold = $this->connection->table('low_stock_thresholds')->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if ($storedThreshold === null) {
                    throw new DomainException('Active low-stock threshold unavailable for product.');
                }

                $thresholdId = $this->identity($storedThreshold->id);
                $threshold = $this->restoreThreshold($storedThreshold);

                $latestLedger = $this->connection->table('stock_ledger_entries')->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first(['on_hand_after']);

                $onHand = $latestLedger === null
                    ? '0.000000'
                    : StockQuantity::from((string) $latestLedger->on_hand_after, LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS)->decimal();

                if (BigDecimal::of($onHand)->compareTo($threshold->minimumQuantity) > 0) {
                    throw new DomainException('Cannot acknowledge a low-stock alert while stock on hand exceeds the minimum threshold.');
                }

                $ackHash = hash('sha256', json_encode([
                    'low_stock_alert_acknowledgment',
                    $acknowledgmentKey,
                    $thresholdId,
                    $warehouseId,
                    $productId,
                    $onHand,
                    $threshold->minimumQuantity,
                    $note,
                ], JSON_THROW_ON_ERROR));

                $now = now('UTC');
                $inserted = $this->connection->table('low_stock_alert_acknowledgments')->insertOrIgnore([
                    'acknowledgment_key' => $acknowledgmentKey,
                    'threshold_id' => $thresholdId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'on_hand_quantity' => $onHand,
                    'minimum_quantity' => $threshold->minimumQuantity,
                    'note' => $note,
                    'acknowledgment_hash' => $ackHash,
                    'acknowledged_by' => $actor,
                    'acknowledged_at' => $now,
                ]);

                $storedAck = $this->connection->table('low_stock_alert_acknowledgments')->useWritePdo()
                    ->where('acknowledgment_key', $acknowledgmentKey)
                    ->lockForUpdate()
                    ->first();

                if (
                    $storedAck === null
                    || $this->identity($storedAck->threshold_id) !== $thresholdId
                    || $this->identity($storedAck->warehouse_id) !== $warehouseId
                    || $this->identity($storedAck->product_id) !== $productId
                    || $this->identity($storedAck->acknowledged_by) !== $actor
                    || ! is_string($storedAck->acknowledgment_hash ?? null)
                    || ! hash_equals($ackHash, $storedAck->acknowledgment_hash)
                ) {
                    throw new DomainException('Low-stock acknowledgment key conflicts with another record.');
                }

                return [
                    'acknowledgment_key' => $acknowledgmentKey,
                    'threshold_id' => (string) $thresholdId,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $productId,
                    'on_hand_quantity' => StockQuantity::from((string) $storedAck->on_hand_quantity, LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS)->decimal(),
                    'minimum_quantity' => StockQuantity::from((string) $storedAck->minimum_quantity, LowStockThresholdDocument::QUANTITY_INTEGER_DIGITS)->decimal(),
                    'replayed' => $inserted === 0,
                ];
            },
        );
    }

    /**
     * Dispatch evaluated low-stock alerts via an approved Q36 notification channel.
     * Fails closed until a LowStockAlertDelivery implementation is explicitly bound.
     *
     * @return array{
     *     warehouse_id: int,
     *     triggered_alerts: int,
     *     channel: string,
     *     delivered_count: int,
     * }
     */
    public function dispatchAlerts(Request $request, int $warehouseId): array
    {
        if ($warehouseId < 1) {
            throw new DomainException('Invalid warehouse identity for low-stock alert dispatch.');
        }

        $this->authorizeGateOnly($request, 'inventory.alerts.dispatch');
        if ($this->alertDelivery === null) {
            throw new DomainException('Low-stock alert delivery is unavailable without approved Q36 notification channel policy.');
        }

        return $this->inTransaction(
            $request,
            'inventory.alerts.dispatch',
            'Low-stock alert dispatch was not confirmed.',
            function (int $actor) use ($warehouseId): array {
                $warehouse = $this->requireActiveWarehouseAccess($actor, $warehouseId);
                $report = $this->buildAlertReport($warehouseId, $warehouse['code'], $warehouse['name']);
                $delivery = $this->alertDelivery->dispatch($warehouseId, $actor, $report);

                return [
                    'warehouse_id' => $warehouseId,
                    'triggered_alerts' => $report['triggered_alerts'],
                    'channel' => $delivery['channel'],
                    'delivered_count' => $delivery['delivered_count'],
                ];
            },
            true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAlertReport(int $warehouseId, string $warehouseCode, string $warehouseName): array
    {
        $thresholdRows = $this->connection->table('low_stock_thresholds')->useWritePdo()
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->orderBy('product_id')
            ->get(['id', 'product_id', 'minimum_quantity', 'reorder_target_quantity', 'is_active']);

        $thresholds = [];
        $thresholdIds = [];
        $productIds = [];

        foreach ($thresholdRows as $row) {
            $thresholdId = $this->identity($row->id);
            $productId = $this->identity($row->product_id);
            $thresholdIds[] = $thresholdId;
            $productIds[$productId] = true;

            $thresholds[] = [
                'threshold_id' => $thresholdId,
                'product_id' => $productId,
                'minimum_quantity' => (string) $row->minimum_quantity,
                'reorder_target_quantity' => $row->reorder_target_quantity === null ? null : (string) $row->reorder_target_quantity,
                'is_active' => (bool) $row->is_active,
            ];
        }

        $productsById = [];
        $onHandByProductId = [];
        $latestAcks = [];

        if ($productIds !== []) {
            $uniqueProductIds = array_keys($productIds);
            foreach ($this->connection->table('products')->useWritePdo()
                ->whereIn('id', $uniqueProductIds)
                ->get(['id', 'code', 'name', 'unit']) as $prod) {
                $productsById[$this->identity($prod->id)] = [
                    'code' => $prod->code,
                    'name' => $prod->name,
                    'unit' => $prod->unit,
                ];
            }

            foreach ($this->connection->table('stock_ledger_entries')->useWritePdo()
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_id', $uniqueProductIds)
                ->orderBy('product_id')
                ->orderBy('id')
                ->get(['id', 'product_id', 'on_hand_after']) as $ledgerRow) {
                $onHandByProductId[$this->identity($ledgerRow->product_id)] = (string) $ledgerRow->on_hand_after;
            }
        }

        if ($thresholdIds !== []) {
            foreach ($this->connection->table('low_stock_alert_acknowledgments')->useWritePdo()
                ->whereIn('threshold_id', array_values(array_unique($thresholdIds)))
                ->orderBy('acknowledged_at')
                ->orderBy('acknowledgment_key')
                ->get(['threshold_id', 'acknowledged_at', 'acknowledged_by', 'note']) as $ackRow) {
                $latestAcks[$this->identity($ackRow->threshold_id)] = [
                    'acknowledged_at' => (string) $ackRow->acknowledged_at,
                    'acknowledged_by' => $this->identity($ackRow->acknowledged_by),
                    'note' => (string) $ackRow->note,
                ];
            }
        }

        return LowStockAlertReport::evaluate(
            warehouseId: $warehouseId,
            warehouseCode: $warehouseCode,
            warehouseName: $warehouseName,
            thresholds: $thresholds,
            productsById: $productsById,
            onHandByProductId: $onHandByProductId,
            latestAcknowledgmentsByThresholdId: $latestAcks,
        );
    }

    /**
     * @return array{code: string, name: string}
     */
    private function requireActiveWarehouseAccess(int $actor, int $warehouseId): array
    {
        $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
            ->where('user_id', $actor)
            ->where('warehouse_id', $warehouseId)
            ->sharedLock()
            ->first(['warehouse_id']);

        $warehouse = $this->connection->table('warehouses')->useWritePdo()
            ->where('id', $warehouseId)
            ->lockForUpdate()
            ->first(['id', 'code', 'name', 'is_active']);

        if ($assignment === null || $warehouse === null || $warehouse->is_active !== true) {
            throw new DomainException('Low-stock warehouse access denied or inactive.');
        }

        return [
            'code' => (string) $warehouse->code,
            'name' => (string) $warehouse->name,
        ];
    }

    private function requireActiveProduct(int $productId): void
    {
        $product = $this->connection->table('products')->useWritePdo()
            ->where('id', $productId)
            ->lockForUpdate()
            ->first(['id', 'is_active']);

        if ($product === null || $product->is_active !== true) {
            throw new DomainException('Low-stock threshold product is unavailable or inactive.');
        }
    }

    private function restoreThreshold(object $stored): LowStockThresholdDocument
    {
        return LowStockThresholdDocument::restore([
            'warehouse_id' => $this->identity($stored->warehouse_id),
            'product_id' => $this->identity($stored->product_id),
            'minimum_quantity' => (string) $stored->minimum_quantity,
            'reorder_target_quantity' => $stored->reorder_target_quantity === null ? null : (string) $stored->reorder_target_quantity,
            'note' => $stored->note,
            'is_active' => (bool) $stored->is_active,
            'version' => $this->identity($stored->version),
        ]);
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        Closure $operation,
        bool $preAuthorizedGate = false,
    ): mixed {
        $actor = $preAuthorizedGate ? $this->authorizeMfaOnly($request) : $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Low-stock alert operation requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Low-stock alert operation requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Low-stock alert access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (AuthorizationException|DomainException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated low-stock alert actor required.');
        }

        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated low-stock alert actor required.');
        }

        $actor = $this->identity($user->getKey());

        if (
            ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Low-stock alert operation requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);

        if (
            ! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Low-stock alert operation requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid low-stock alert UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if (
            (! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
        ) {
            throw new DomainException('Invalid low-stock alert record identity.');
        }

        return $id;
    }
}
