<?php

namespace App;

enum StockMovementKind: string
{
    case Opening = 'opening';
    case Receipt = 'receipt';
    case Issue = 'issue';
    case TransferDispatch = 'transfer_dispatch';
    case TransferReceipt = 'transfer_receipt';

    public function increasesOnHand(): bool
    {
        return in_array($this, [self::Opening, self::Receipt, self::TransferReceipt], true);
    }
}
