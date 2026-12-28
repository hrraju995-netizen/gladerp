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
 * Unrouted manual Journal Voucher approval/posting, cash-flow classification/split
 * and combined cash-flow/payable-aging reporting service.
 */
final class JournalVoucherService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?FinancialPostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * @return array{draft_id: string, draft_key: string, state: string, review_hash: string}
     */
    public function reviewJournalDraft(
        Request $request,
        int $draftId,
        string $expectedReviewHash,
        string $action,
        ?string $reason = null,
    ): array {
        if ($draftId < 1
            || preg_match('/\A[0-9a-f]{64}\z/', $expectedReviewHash) !== 1
            || ! in_array($action, ['submit', 'approve', 'return'], true)) {
            throw new DomainException('Invalid journal draft review request.');
        }
        if ($action === 'return' ? ! SupplierPaymentDocument::validReturnReason($reason) : $reason !== null) {
            throw new DomainException('Invalid journal draft return reason.');
        }

        return $this->inTransaction(
            $request,
            'accounting.journals.'.$action,
            'Journal draft review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($draftId, $expectedReviewHash, $action, $reason): array {
                $row = $this->connection->table('journal_drafts')->useWritePdo()
                    ->where('id', $draftId)->lockForUpdate()
                    ->first(['id', 'draft_key', 'created_by', 'review_hash', 'state', 'submitted_by', 'approved_by']);
                if ($row === null || ! is_string($row->review_hash ?? null) || ! hash_equals($row->review_hash, $expectedReviewHash)) {
                    throw new DomainException('Journal draft unavailable or modified.');
                }

                $posted = $this->connection->table('journal_draft_postings')->useWritePdo()
                    ->where('journal_draft_id', $draftId)->sharedLock()->first(['journal_draft_id']);
                if ($posted !== null) {
                    throw new DomainException('Posted journal draft cannot be reviewed.');
                }

                $now = now('UTC');
                $createdBy = $this->identity($row->created_by);
                if ($action === 'submit') {
                    if ($row->state !== 'draft') {
                        throw new DomainException('Only a draft journal can be submitted.');
                    }
                    $nextState = 'submitted';
                    $update = [
                        'state' => $nextState,
                        'submitted_by' => $actor,
                        'submitted_at' => $now,
                        'return_reason' => null,
                    ];
                } elseif ($action === 'approve') {
                    $submittedBy = $row->submitted_by === null ? null : $this->identity($row->submitted_by);
                    if ($row->state !== 'submitted' || $submittedBy === null || in_array($actor, [$createdBy, $submittedBy], true)) {
                        throw new DomainException('Journal approval requires an independent actor on a submitted draft.');
                    }
                    $nextState = 'approved';
                    $update = [
                        'state' => $nextState,
                        'approved_by' => $actor,
                        'approved_at' => $now,
                    ];
                } else {
                    if ($row->state !== 'submitted') {
                        throw new DomainException('Only a submitted journal draft can be returned.');
                    }
                    $nextState = 'draft';
                    $update = [
                        'state' => $nextState,
                        'submitted_by' => null,
                        'submitted_at' => null,
                        'return_reason' => $reason,
                    ];
                }

                $changed = $this->connection->table('journal_drafts')
                    ->where('id', $draftId)
                    ->where('state', $row->state)
                    ->where('review_hash', $expectedReviewHash)
                    ->update($update);
                if ($changed !== 1) {
                    throw new RuntimeException('Journal draft review update failed.');
                }

                return [
                    'draft_id' => (string) $draftId,
                    'draft_key' => $row->draft_key,
                    'state' => $nextState,
                    'review_hash' => $row->review_hash,
                ];
            },
        );
    }

    /**
     * @return array{draft_id: string, journal_entry_id: string, balanced_total_bdt: string, replayed: bool}
     */
    public function postApprovedJournalDraft(
        Request $request,
        int $draftId,
        string $expectedReviewHash,
        string $entryKey,
        string $postingDate,
    ): array {
        if ($draftId < 1
            || preg_match('/\A[0-9a-f]{64}\z/', $expectedReviewHash) !== 1
            || preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $entryKey) !== 1) {
            throw new DomainException('Invalid manual journal posting request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);
        if ($this->postingAuthorization === null) {
            throw new DomainException('Manual journal posting is unavailable until posting policy is approved.');
        }

        return $this->inTransaction(
            $request,
            'accounting.journals.post',
            'Manual journal posting was not confirmed. Reconcile using the original entry key.',
            function (int $actor) use ($draftId, $expectedReviewHash, $entryKey, $normalizedDate): array {
                $this->assertPostingDateOpen($normalizedDate);

                $draft = $this->connection->table('journal_drafts')->useWritePdo()
                    ->where('id', $draftId)->lockForUpdate()
                    ->first(['id', 'draft_key', 'review_hash', 'review_snapshot', 'state']);
                if ($draft === null
                    || $draft->state !== 'approved'
                    || ! is_string($draft->review_hash ?? null)
                    || ! hash_equals($draft->review_hash, $expectedReviewHash)) {
                    throw new DomainException('An approved manual journal draft is required before posting.');
                }

                $this->postingAuthorization->authorizeManualJournalPosting($this->connection, $draftId, $actor, $normalizedDate);

                $snapshot = json_decode((string) ($draft->review_snapshot ?? ''), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($snapshot) || ($snapshot['currency'] ?? null) !== 'BDT' || ! is_array($snapshot['lines'] ?? null) || ! array_is_list($snapshot['lines'])) {
                    throw new DomainException('Invalid journal draft snapshot.');
                }

                $rawLines = [];
                $accountIds = [];
                foreach ($snapshot['lines'] as $line) {
                    if (! is_array($line)) {
                        throw new DomainException('Malformed journal draft snapshot line.');
                    }
                    $accountId = $this->identity($line['account_id'] ?? null);
                    $accountIds[] = $accountId;
                    $rawLines[] = [
                        'account_id' => $accountId,
                        'side' => $line['side'] ?? null,
                        'amount_bdt' => SupplierPaymentDocument::normalizeAmount($line['amount'] ?? null),
                        'supplier_id' => null,
                        'bill_key' => null,
                    ];
                }

                $validated = PostedJournalEntry::posting(1, $entryKey, 'journal_voucher', (string) $draftId, $normalizedDate, $actor, $rawLines);

                $postingHash = hash('sha256', json_encode([
                    'journal_voucher_posting',
                    $draftId,
                    $expectedReviewHash,
                    $entryKey,
                    $normalizedDate,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('journal_draft_postings')->useWritePdo()
                    ->where('journal_draft_id', $draftId)->lockForUpdate()->first(['journal_entry_id', 'posting_hash']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null) || ! hash_equals($existing->posting_hash, $postingHash)) {
                        throw new DomainException('Journal draft is already posted with different details.');
                    }
                    $existingEntryId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingEntryId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted journal voucher has been reversed.');
                    }

                    return [
                        'draft_id' => (string) $draftId,
                        'journal_entry_id' => (string) $existingEntryId,
                        'balanced_total_bdt' => $validated->balancedTotalBdt,
                        'replayed' => true,
                    ];
                }

                $this->loadAndLockAccounts($accountIds);

                $entryId = $this->connection->table('journal_entries')->insertGetId([
                    'entry_key' => $validated->entryKey,
                    'kind' => $validated->kind,
                    'reverses_entry_id' => null,
                    'reversal_reason' => null,
                    'source_type' => $validated->sourceType,
                    'source_id' => $validated->sourceId,
                    'posting_date' => $validated->postingDate,
                    'balanced_total_bdt' => $validated->balancedTotalBdt,
                    'request_hash' => $validated->fingerprint(),
                    'posted_by' => $actor,
                    'posted_at' => now('UTC'),
                ]);
                if (! is_int($entryId) || $entryId < 1) {
                    throw new RuntimeException('Invalid posted journal entry identity.');
                }

                $lineRows = [];
                foreach ($validated->lines as $line) {
                    $lineRows[] = [
                        'journal_entry_id' => $entryId,
                        'line_number' => $line['line_number'],
                        'account_id' => $line['account_id'],
                        'side' => $line['side'],
                        'amount_bdt' => $line['amount_bdt'],
                        'supplier_id' => null,
                        'bill_key' => null,
                    ];
                }
                if (! $this->connection->table('journal_entry_lines')->insert($lineRows)
                    || ! $this->connection->table('journal_draft_postings')->insert([
                        'journal_draft_id' => $draftId,
                        'journal_entry_id' => $entryId,
                        'posting_date' => $normalizedDate,
                        'posting_hash' => $postingHash,
                        'posted_by' => $actor,
                        'posted_at' => now('UTC'),
                    ])) {
                    throw new RuntimeException('Posted manual journal persistence failed.');
                }

                return [
                    'draft_id' => (string) $draftId,
                    'journal_entry_id' => (string) $entryId,
                    'balanced_total_bdt' => $validated->balancedTotalBdt,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  list<int>  $cashBankAccountIds
     * @param  array<string, string>  $allocations
     * @return array<string, mixed>
     */
    public function allocateCashFlow(
        Request $request,
        int $journalEntryId,
        array $cashBankAccountIds,
        array $allocations,
    ): array {
        if ($journalEntryId < 1 || $cashBankAccountIds === [] || ! array_is_list($cashBankAccountIds)) {
            throw new DomainException('Invalid cash flow classification request.');
        }

        return $this->inTransaction(
            $request,
            'accounting.cash_flow.classify',
            'Cash flow classification was not confirmed.',
            function (int $actor) use ($journalEntryId, $cashBankAccountIds, $allocations): array {
                $entryRow = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('id', $journalEntryId)->lockForUpdate()->first();
                if ($entryRow === null || $entryRow->kind !== 'posting') {
                    throw new DomainException('An original posted journal entry is required for cash flow classification.');
                }

                $reversed = $this->connection->table('journal_entries')->useWritePdo()
                    ->where('reverses_entry_id', $journalEntryId)->sharedLock()->first(['id']);
                if ($reversed !== null) {
                    throw new DomainException('Reversed journal entries cannot change cash flow classification.');
                }

                $lines = $this->loadEntryLines($journalEntryId);
                $entry = PostedJournalEntry::restore(
                    $journalEntryId,
                    $entryRow->entry_key,
                    $entryRow->kind,
                    null,
                    null,
                    $entryRow->source_type,
                    $entryRow->source_id,
                    $entryRow->posting_date,
                    $this->identity($entryRow->posted_by),
                    $lines,
                );

                $accountIds = [...$cashBankAccountIds, ...array_column($lines, 'account_id')];
                $accountsById = $this->loadAndLockAccounts($accountIds);
                $report = GeneralLedgerReport::cashFlowStatement(
                    $cashBankAccountIds,
                    $accountsById,
                    [$entry],
                    [$journalEntryId => $allocations],
                );
                if ($report['entries'] === []) {
                    throw new DomainException('Only journal entries with net cash or bank movement can be classified.');
                }

                $this->connection->table('cash_flow_allocations')->where('journal_entry_id', $journalEntryId)->delete();
                if ($allocations !== []) {
                    $now = now('UTC');
                    $rows = [];
                    foreach ($allocations as $category => $amount) {
                        $rows[] = [
                            'journal_entry_id' => $journalEntryId,
                            'category' => $category,
                            'amount_bdt' => SupplierPaymentDocument::normalizeAmount($amount),
                            'allocated_by' => $actor,
                            'allocated_at' => $now,
                        ];
                    }
                    if (! $this->connection->table('cash_flow_allocations')->insert($rows)) {
                        throw new RuntimeException('Cash flow allocation persistence failed.');
                    }
                }

                return $report['entries'][0];
            },
        );
    }

    /**
     * @param  list<int>  $cashBankAccountIds
     * @return array{
     *     as_of_date: string,
     *     fiscal_period: FiscalPeriod,
     *     cash_flow: array<string, mixed>,
     *     payable_aging: array<string, mixed>
     * }
     */
    public function cashFlowAndAgingReport(Request $request, array $cashBankAccountIds, string $asOfDate): array
    {
        if ($cashBankAccountIds === [] || ! array_is_list($cashBankAccountIds)) {
            throw new DomainException('Provide at least one cash or bank ledger account ID.');
        }
        $normalizedCutoff = SupplierPaymentDocument::validateCalendarDate($asOfDate);

        return $this->inTransaction(
            $request,
            'accounting.reports.view',
            'Cash flow and payable aging report is unavailable.',
            function () use ($cashBankAccountIds, $normalizedCutoff): array {
                $cashAccounts = $this->loadAndLockAccounts($cashBankAccountIds);
                $entryIds = $this->connection->table('journal_entries')->useWritePdo()
                    ->orderBy('id')->pluck('id')->map(fn (mixed $id): int => $this->identity($id))->all();

                $hydrated = $this->hydratePostedEntries($entryIds);
                $accountsById = $hydrated['accounts'] + $cashAccounts;

                $allocationsByEntry = [];
                if ($entryIds !== []) {
                    foreach ($this->connection->table('cash_flow_allocations')->useWritePdo()
                        ->whereIn('journal_entry_id', $entryIds)
                        ->orderBy('journal_entry_id')
                        ->orderBy('category')
                        ->get(['journal_entry_id', 'category', 'amount_bdt']) as $allocation) {
                        $entryId = $this->identity($allocation->journal_entry_id);
                        $allocationsByEntry[$entryId][$allocation->category] = SupplierPaymentDocument::normalizeAmount($allocation->amount_bdt);
                    }
                }

                return [
                    'as_of_date' => $normalizedCutoff,
                    'fiscal_period' => FiscalPeriod::forDate($normalizedCutoff),
                    'cash_flow' => GeneralLedgerReport::cashFlowStatement($cashBankAccountIds, $accountsById, $hydrated['entries'], $allocationsByEntry),
                    'payable_aging' => GeneralLedgerReport::supplierPayableAging($normalizedCutoff, $accountsById, $hydrated['entries']),
                ];
            },
        );
    }

    private function assertPostingDateOpen(string $postingDate): void
    {
        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $postingDate)
            ->where('end_date', '>=', $postingDate)
            ->sharedLock()
            ->get(['start_date', 'end_date']);

        FiscalPeriod::assertOpen($postingDate, $locks);
    }

    /**
     * @param  list<int>  $accountIds
     * @return array<int, array{code: string, name: string, classification: LedgerAccountClass}>
     */
    private function loadAndLockAccounts(array $accountIds): array
    {
        $unique = array_values(array_unique($accountIds));
        sort($unique, SORT_NUMERIC);
        $accounts = [];

        foreach ($unique as $id) {
            $id = $this->identity($id);
            $row = $this->connection->table('ledger_accounts')->useWritePdo()
                ->where('id', $id)->where('kind', 'ledger')->sharedLock()->first(['id', 'code', 'name', 'classification']);
            if ($row === null) {
                throw new DomainException('Ledger operation requires an existing leaf ledger account.');
            }
            $accounts[$id] = [
                'code' => $row->code,
                'name' => $row->name,
                'classification' => LedgerAccountClass::from($row->classification),
            ];
        }

        return $accounts;
    }

    /**
     * @return list<array{
     *     account_id: int,
     *     side: 'debit'|'credit',
     *     amount_bdt: string,
     *     supplier_id: ?int,
     *     bill_key: ?string,
     *     customer_id: ?int,
     *     invoice_key: ?string
     * }>
     */
    private function loadEntryLines(int $journalEntryId): array
    {
        $rows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->where('journal_entry_id', $journalEntryId)->orderBy('line_number')->get();
        $lines = [];
        foreach ($rows as $index => $row) {
            if ($this->identity($row->line_number) !== $index + 1) {
                throw new DomainException('Stored journal line sequence is invalid.');
            }
            $lines[] = [
                'account_id' => $this->identity($row->account_id),
                'side' => $row->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($row->amount_bdt),
                'supplier_id' => ($row->supplier_id ?? null) === null ? null : $this->identity($row->supplier_id),
                'bill_key' => $row->bill_key ?? null,
                'customer_id' => ($row->customer_id ?? null) === null ? null : $this->identity($row->customer_id),
                'invoice_key' => $row->invoice_key ?? null,
            ];
        }

        return $lines;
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
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $ability, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Journal voucher operation requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Journal voucher operation requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Journal voucher access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated accounting actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Journal voucher operation requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid accounting record identity.');
        }

        return $id;
    }
}
