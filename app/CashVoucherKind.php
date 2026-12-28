<?php

declare(strict_types=1);

namespace App;

/**
 * Supported Cash/Bank voucher directions.
 *
 * Debit vouchers record cash or bank outflows against expense or asset/liability
 * counter ledgers; credit vouchers record cash or bank inflows against income
 * or other non-AR/AP counter ledgers.
 */
enum CashVoucherKind: string
{
    case DebitVoucher = 'debit_voucher';
    case CreditVoucher = 'credit_voucher';

    public function cashSide(): string
    {
        return match ($this) {
            self::DebitVoucher => 'credit',
            self::CreditVoucher => 'debit',
        };
    }

    public function counterSide(): string
    {
        return match ($this) {
            self::DebitVoucher => 'debit',
            self::CreditVoucher => 'credit',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::DebitVoucher => 'Debit Voucher',
            self::CreditVoucher => 'Credit Voucher',
        };
    }
}
