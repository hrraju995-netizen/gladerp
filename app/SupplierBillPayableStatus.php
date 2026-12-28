<?php

declare(strict_types=1);

namespace App;

enum SupplierBillPayableStatus: string
{
    case Determined = 'determined';
    case TotalMismatch = 'total_mismatch';
    case ChargesUnknown = 'charges_unknown';
    case ChargesDeferred = 'charges_deferred';
    case PrintedTotalUnknown = 'printed_total_unknown';
    case LinePricingDeferred = 'line_pricing_deferred';
}
