<?php

declare(strict_types=1);

namespace App;

/**
 * Fail-closed external notification channel boundary for low-stock alerts.
 *
 * Intentionally left unbound until alert recipients, channels, frequency, and
 * deduplication rules (Q36) are finalized and explicitly bound in the container.
 */
interface LowStockAlertDelivery
{
    /**
     * @param  array<string, mixed>  $alertReport
     * @return array{channel: string, delivered_count: int}
     */
    public function dispatch(int $warehouseId, int $actorId, array $alertReport): array;
}
