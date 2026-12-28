<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * In-app audit channel adapter for warehouse low-stock alerts (Q36).
 */
final class InAppLowStockAlertDelivery implements LowStockAlertDelivery
{
    /**
     * @param  array<string, mixed>  $alertReport
     * @return array{channel: string, delivered_count: int}
     */
    public function dispatch(int $warehouseId, int $actorId, array $alertReport): array
    {
        $triggered = $alertReport['triggered_alerts'] ?? null;
        if ($warehouseId < 1 || $actorId < 1 || ! is_int($triggered) || $triggered < 0) {
            throw new DomainException('Invalid low-stock alert delivery payload.');
        }

        return [
            'channel' => 'in_app_audit',
            'delivered_count' => $triggered,
        ];
    }
}
