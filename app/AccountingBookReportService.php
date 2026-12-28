<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted read-only General Ledger reporting service for Day Book, Cash & Bank Book,
 * and Comparative Profit & Loss and Balance Sheet statements.
 */
final class AccountingBookReportService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function dayBookReport(Request $request, string $fromDate, string $toDate): array
    {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Day Book start date cannot follow end date.');
        }

        return $this->inTransaction(
            $request,
            'Day Book report could not be verified.',
            function () use ($from, $to): array {
                $entryIds = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('posting_date', '>=', $from)
                    ->where('posting_date', '<=', $to)
                    ->orderBy('posting_date')
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn (mixed $id): int => $this->identity($id))
                    ->all();

                $hydrated = $this->hydratePostedEntries($entryIds);

                return ComparativeFinancialReport::dayBook(
                    $from,
                    $to,
                    $hydrated['accounts'],
                    $hydrated['entries'],
                );
            },
        );
    }

    /**
     * @param  list<int>  $cashBankAccountIds
     * @return array<string, mixed>
     */
    public function cashBookReport(
        Request $request,
        string $fromDate,
        string $toDate,
        array $cashBankAccountIds,
    ): array {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Cash Book start date cannot follow end date.');
        }
        if (! array_is_list($cashBankAccountIds) || $cashBankAccountIds === []) {
            throw new DomainException('Cash and bank ledger account IDs are required.');
        }

        $uniqueAccountIds = [];
        foreach ($cashBankAccountIds as $accountId) {
            if (! is_int($accountId) || $accountId < 1 || isset($uniqueAccountIds[$accountId])) {
                throw new DomainException('Duplicate or invalid cash/bank account ID.');
            }
            $uniqueAccountIds[$accountId] = true;
        }
        $accountIdList = array_keys($uniqueAccountIds);

        return $this->inTransaction(
            $request,
            'Cash Book report could not be verified.',
            function () use ($from, $to, $accountIdList): array {
                $requestedAccounts = [];
                foreach ($this->connection->table('ledger_accounts')->useWritePdo()
                    ->whereIn('id', $accountIdList)
                    ->get(['id', 'code', 'name', 'classification']) as $row) {
                    $id = $this->identity($row->id);
                    $class = LedgerAccountClass::from($row->classification);
                    if ($class !== LedgerAccountClass::Assets) {
                        throw new DomainException('Cash and bank accounts must belong to assets.');
                    }
                    $requestedAccounts[$id] = [
                        'code' => $row->code,
                        'name' => $row->name,
                        'classification' => $class,
                    ];
                }
                if (count($requestedAccounts) !== count($accountIdList)) {
                    throw new DomainException('Unknown cash or bank ledger account.');
                }

                $candidateIds = $this->connection->table('journal_entry_lines')->useWritePdo()
                    ->whereIn('account_id', $accountIdList)
                    ->distinct()
                    ->pluck('journal_entry_id')
                    ->map(fn (mixed $id): int => $this->identity($id))
                    ->all();

                $entryIds = $candidateIds === []
                    ? []
                    : $this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('id', $candidateIds)
                        ->where('posting_date', '<=', $to)
                        ->orderBy('posting_date')
                        ->orderBy('id')
                        ->pluck('id')
                        ->map(fn (mixed $id): int => $this->identity($id))
                        ->all();

                $hydrated = $this->hydratePostedEntries($entryIds);

                return ComparativeFinancialReport::cashBook(
                    $from,
                    $to,
                    $accountIdList,
                    $hydrated['accounts'] + $requestedAccounts,
                    $hydrated['entries'],
                );
            },
        );
    }

    /**
     * @return array{
     *     comparative_profit_and_loss: array<string, mixed>,
     *     comparative_balance_sheet: array<string, mixed>
     * }
     */
    public function comparativeStatementsReport(
        Request $request,
        string $currentFrom,
        string $currentTo,
        string $priorFrom,
        string $priorTo,
    ): array {
        $currFrom = SupplierPaymentDocument::validateCalendarDate($currentFrom);
        $currTo = SupplierPaymentDocument::validateCalendarDate($currentTo);
        $prevFrom = SupplierPaymentDocument::validateCalendarDate($priorFrom);
        $prevTo = SupplierPaymentDocument::validateCalendarDate($priorTo);
        if ($currFrom > $currTo || $prevFrom > $prevTo) {
            throw new DomainException('Comparative statement start date cannot follow end date.');
        }

        $maxDate = $currTo >= $prevTo ? $currTo : $prevTo;

        return $this->inTransaction(
            $request,
            'Comparative financial statements could not be verified.',
            function () use ($currFrom, $currTo, $prevFrom, $prevTo, $maxDate): array {
                $entryIds = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('posting_date', '<=', $maxDate)
                    ->orderBy('id')
                    ->pluck('id')
                    ->map(fn (mixed $id): int => $this->identity($id))
                    ->all();

                $hydrated = $this->hydratePostedEntries($entryIds);

                return [
                    'comparative_profit_and_loss' => ComparativeFinancialReport::comparativeProfitAndLoss(
                        $currFrom,
                        $currTo,
                        $prevFrom,
                        $prevTo,
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                    'comparative_balance_sheet' => ComparativeFinancialReport::comparativeBalanceSheet(
                        $currTo,
                        $prevTo,
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                ];
            },
        );
    }

    /**
     * @param  list<int>  $entryIds
     * @return array{
     *     accounts: array<int, array{code: string, name: string, classification: LedgerAccountClass}>,
     *     entries: list<PostedJournalEntry>
     * }
     */
    private function hydratePostedEntries(array $entryIds): array
    {
        if ($entryIds === []) {
            return ['accounts' => [], 'entries' => []];
        }

        $entryRows = $this->connection->table('journal_entries')->useWritePdo()
            ->whereIn('id', $entryIds)->orderBy('id')->get();
        $lineRows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->whereIn('journal_entry_id', $entryIds)->orderBy('journal_entry_id')->orderBy('line_number')->get();

        $linesByEntry = [];
        $accountIds = [];
        foreach ($lineRows as $row) {
            $entryId = $this->identity($row->journal_entry_id);
            $accountId = $this->identity($row->account_id);
            $accountIds[$accountId] = true;
            $linesByEntry[$entryId][] = [
                'account_id' => $accountId,
                'side' => $row->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                'supplier_id' => ($row->supplier_id ?? null) === null ? null : $this->identity($row->supplier_id),
                'bill_key' => $row->bill_key ?? null,
                'customer_id' => ($row->customer_id ?? null) === null ? null : $this->identity($row->customer_id),
                'invoice_key' => $row->invoice_key ?? null,
            ];
        }

        $accountsById = [];
        foreach ($this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', array_keys($accountIds))->get(['id', 'code', 'name', 'classification']) as $account) {
            $accountsById[$this->identity($account->id)] = [
                'code' => $account->code,
                'name' => $account->name,
                'classification' => LedgerAccountClass::from($account->classification),
            ];
        }

        $entries = [];
        foreach ($entryRows as $row) {
            $entryId = $this->identity($row->id);
            $entries[] = PostedJournalEntry::restore(
                $entryId,
                $row->entry_key,
                $row->kind,
                $row->reverses_entry_id === null ? null : $this->identity($row->reverses_entry_id),
                $row->reversal_reason,
                $row->source_type,
                $row->source_id,
                $row->posting_date,
                $this->identity($row->posted_by),
                $linesByEntry[$entryId] ?? [],
            );
        }

        return ['accounts' => $accountsById, 'entries' => $entries];
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Accounting book report requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Accounting book report requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request) !== $actor) {
                    throw new DomainException('Accounting book report access changed.');
                }

                return $operation();
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated accounting report actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize('accounting.reports.view');
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Accounting book report requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid accounting report record identity.');
        }

        return $id;
    }
}
