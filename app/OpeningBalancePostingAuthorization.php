<?php

declare(strict_types=1);

namespace App;

/**
 * Fail-closed cutover posting policy boundary for Financial Opening Balances.
 *
 * Intentionally left unbound until open Chart of Accounts, prior-due mapping,
 * and cutover rules (Q10, Q11, Q17, Q39) are approved and explicitly bound.
 */
interface OpeningBalancePostingAuthorization
{
    public function authorize(FinancialOpeningBalanceDocument $document, int $actorId): void;
}
