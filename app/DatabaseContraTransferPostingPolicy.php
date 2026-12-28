<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use DomainException;
use Illuminate\Database\Connection;

/**
 * Enforces active actor, open fiscal period, and distinct Cash/Bank asset accounts for Contra Transfers.
 */
final class DatabaseContraTransferPostingPolicy implements ContraTransferPostingAuthorization
{
    public function authorizeContraTransferPosting(
        Connection $connection,
        string $transferKey,
        int $sourceAccountId,
        int $destinationAccountId,
        string $amountBdt,
        int $actorId,
        string $postingDate,
    ): void {
        if ($actorId < 1
            || $sourceAccountId < 1
            || $destinationAccountId < 1
            || $sourceAccountId === $destinationAccountId) {
            throw new DomainException('Contra transfer requires distinct valid accounts and actor.');
        }

        SupplierPaymentDocument::normalizeAmount($amountBdt);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);

        $actorActive = $connection->table('users')->useWritePdo()
            ->where('id', $actorId)
            ->where('account_state', AccountState::Active->value)
            ->exists();
        if (! $actorActive) {
            throw new DomainException('Contra transfer actor account is not active.');
        }

        $locks = $connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $normalizedDate)
            ->where('end_date', '>=', $normalizedDate)
            ->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($normalizedDate, $locks);

        $accounts = $connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', [$sourceAccountId, $destinationAccountId])
            ->where('kind', 'ledger')
            ->where('classification', LedgerAccountClass::Assets->value)
            ->pluck('id')
            ->all();
        if (count($accounts) !== 2) {
            throw new DomainException('Contra transfer accounts must be active asset ledger accounts.');
        }
    }
}
