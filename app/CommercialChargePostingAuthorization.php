<?php

declare(strict_types=1);

namespace App;

use Illuminate\Database\Connection;

/**
 * Unbound commercial itemized posting policy for Supplier Bills and Sales Invoices
 * carrying discounts, VAT/Tax, signed AIT (+/-), freight, and other charges.
 */
interface CommercialChargePostingAuthorization
{
    /**
     * @return array<string, int>
     */
    public function resolveItemizedSupplierBillAccounts(
        Connection $connection,
        string $billKey,
        CommercialChargeBreakdown $breakdown,
        int $actorId,
        string $postingDate,
    ): array;

    /**
     * @return array<string, int>
     */
    public function resolveItemizedSalesInvoiceAccounts(
        Connection $connection,
        string $invoiceKey,
        CommercialChargeBreakdown $breakdown,
        int $actorId,
        string $postingDate,
    ): array;
}
