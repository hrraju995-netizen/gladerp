<?php

declare(strict_types=1);

namespace App;

/**
 * Fail-closed posting policy boundary for Cash/Bank Debit & Credit vouchers.
 *
 * Intentionally left unbound until open accounting and product decisions
 * (including Q12, Q28 bank-charge handling, and Q34 software-product treatment)
 * are finalized and explicitly bound in the container.
 */
interface CashVoucherPostingAuthorization
{
    public function authorize(CashVoucherDocument $document, int $actorId): void;
}
