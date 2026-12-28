<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Unrouted Financial Opening Balances (COA Cutover) workflow service:
 * draft, revision, independent review, balanced GL posting, and cutover
 * trial balance reconciliation.
 *
 * GL posting fails closed until an OpeningBalancePostingAuthorization policy
 * implementation is explicitly bound.
 */
final class FinancialOpeningBalanceService
{
    public const string FISCAL_YEAR_PATTERN = '/\AFY([0-9]{4})-([0-9]{4})\z/';

    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?OpeningBalancePostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, side: mixed, amount_bdt: mixed, note?: mixed}>  $lines
     * @return array{
     *     opening_key: string,
     *     fiscal_year_code: string,
     *     effective_date: string,
     *     balanced_total_bdt: string,
     *     version: int,
     *     replayed: bool,
     * }
     */
    public function createDraft(
        Request $request,
        string $openingKey,
        string $effectiveDate,
        ?string $reference,
        string $cutoverNote,
        array $lines,
    ): array {
        $this->requireUuid($openingKey);
        FiscalPeriod::forDate($effectiveDate);

        return $this->inTransaction(
            $request,
            'accounting.opening-balances.create',
            'Financial opening balance draft was not confirmed. Reconcile using the original opening key.',
            function (int $actor) use ($openingKey, $effectiveDate, $reference, $cutoverNote, $lines): array {
                $draft = FinancialOpeningBalanceDocument::draft(
                    creatorId: $actor,
                    openingKey: $openingKey,
                    effectiveDate: $effectiveDate,
                    reference: $reference,
                    cutoverNote: $cutoverNote,
                    lines: $lines,
                );

                $this->lockLedgerAccounts($this->accountIds($draft->lines));

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('financial_opening_balance_drafts')->insertOrIgnore([
                    'opening_key' => $draft->openingKey,
                    'effective_date' => $draft->effectiveDate,
                    'fiscal_year_code' => $draft->fiscalYearCode,
                    'reference' => $draft->reference,
                    'cutover_note' => $draft->cutoverNote,
                    'balanced_total_bdt' => $draft->balancedTotalBdt,
                    'creation_hash' => $draft->workflow->contentHash,
                    'content_hash' => $draft->workflow->contentHash,
                    'approved_content_hash' => $draft->workflow->approvedContentHash,
                    'state' => $draft->workflow->state->value,
                    'version' => $draft->workflow->version,
                    'creator_id' => $draft->workflow->creatorId,
                    'last_editor_id' => $draft->workflow->lastEditorId,
                    'submitted_by' => $draft->workflow->submittedBy,
                    'approved_by' => $draft->workflow->approvedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $stored = $this->connection->table('financial_opening_balance_drafts')->useWritePdo()
                    ->where('opening_key', $openingKey)->lockForUpdate()->first();
                if (
                    $stored === null
                    || $stored->fiscal_year_code !== $draft->fiscalYearCode
                    || $stored->effective_date !== $draft->effectiveDate
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->workflow->contentHash, $stored->creation_hash)
                ) {
                    throw new DomainException('Opening balance key conflicts with another cutover draft.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreDraft($stored);
                    if (
                        $restored->workflow->state !== OrderApprovalState::Draft
                        || $restored->workflow->version !== 1
                    ) {
                        throw new DomainException('Opening balance draft replay requires reconciliation.');
                    }

                    return [
                        'opening_key' => $openingKey,
                        'fiscal_year_code' => $restored->fiscalYearCode,
                        'effective_date' => $restored->effectiveDate,
                        'balanced_total_bdt' => $restored->balancedTotalBdt,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('financial_opening_balance_draft_lines')->insert(
                    $this->buildLineRows($openingKey, $draft->lines),
                ) || ! $this->connection->table('financial_opening_balance_events')->insert([
                    'opening_key' => $openingKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Financial opening balance draft persistence failed.');
                }

                return [
                    'opening_key' => $openingKey,
                    'fiscal_year_code' => $draft->fiscalYearCode,
                    'effective_date' => $draft->effectiveDate,
                    'balanced_total_bdt' => $draft->balancedTotalBdt,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, side: mixed, amount_bdt: mixed, note?: mixed}>  $lines
     */
    public function reviseDraft(
        Request $request,
        string $openingKey,
        int $expectedVersion,
        string $effectiveDate,
        ?string $reference,
        string $cutoverNote,
        array $lines,
    ): FinancialOpeningBalanceDocument {
        $this->requireUuid($openingKey);
        $this->requireVersion($expectedVersion, 'Invalid opening balance revision request.');
        FiscalPeriod::forDate($effectiveDate);

        return $this->inTransaction(
            $request,
            'accounting.opening-balances.edit',
            'Financial opening balance revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($openingKey, $expectedVersion, $effectiveDate, $reference, $cutoverNote, $lines): FinancialOpeningBalanceDocument {
                $stored = $this->connection->table('financial_opening_balance_drafts')->useWritePdo()
                    ->where('opening_key', $openingKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Opening balance draft unavailable.');
                }
                $this->requireUnposted($openingKey);
                $before = $this->restoreDraft($stored);

                $after = $before->revise(
                    actorId: $actor,
                    expectedVersion: $expectedVersion,
                    effectiveDate: $effectiveDate,
                    reference: $reference,
                    cutoverNote: $cutoverNote,
                    lines: $lines,
                );

                $this->lockLedgerAccounts($this->accountIds($after->lines));

                $now = now('UTC');
                $changed = $this->connection->table('financial_opening_balance_drafts')
                    ->where('opening_key', $openingKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'effective_date' => $after->effectiveDate,
                        'fiscal_year_code' => $after->fiscalYearCode,
                        'reference' => $after->reference,
                        'cutover_note' => $after->cutoverNote,
                        'balanced_total_bdt' => $after->balancedTotalBdt,
                        'content_hash' => $after->workflow->contentHash,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'updated_at' => $now,
                    ]);

                $this->connection->table('financial_opening_balance_draft_lines')
                    ->where('opening_key', $openingKey)
                    ->delete();

                if ($changed !== 1 || ! $this->connection->table('financial_opening_balance_draft_lines')->insert(
                    $this->buildLineRows($openingKey, $after->lines),
                ) || ! $this->connection->table('financial_opening_balance_events')->insert([
                    'opening_key' => $openingKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Financial opening balance revision persistence failed.');
                }

                return $after;
            },
        );
    }

    public function reviewDraft(
        Request $request,
        string $openingKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): FinancialOpeningBalanceDocument {
        $this->requireUuid($openingKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)) {
            throw new DomainException('Unsupported opening balance review action.');
        }
        $this->requireVersion($expectedVersion, 'Invalid opening balance review request.');

        if ($action === 'return' && ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Returning an opening balance requires a valid reason.');
        }
        if ($action !== 'return' && $reason !== null) {
            throw new DomainException('Only return reviews accept a reason.');
        }

        return $this->inTransaction(
            $request,
            'accounting.opening-balances.'.$action,
            'Financial opening balance review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($openingKey, $expectedVersion, $action, $reason): FinancialOpeningBalanceDocument {
                $stored = $this->connection->table('financial_opening_balance_drafts')->useWritePdo()
                    ->where('opening_key', $openingKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Opening balance draft unavailable.');
                }
                $this->requireUnposted($openingKey);
                $before = $this->restoreDraft($stored);
                $this->lockLedgerAccounts($this->accountIds($before->lines));

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion),
                };

                $now = now('UTC');
                $changed = $this->connection->table('financial_opening_balance_drafts')
                    ->where('opening_key', $openingKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => $now,
                    ]);

                if ($changed !== 1 || ! $this->connection->table('financial_opening_balance_events')->insert([
                    'opening_key' => $openingKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Financial opening balance review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post an approved Financial Opening Balance cutover batch to the General Ledger.
     * Fails closed until an OpeningBalancePostingAuthorization policy is bound.
     *
     * @return array{
     *     opening_key: string,
     *     fiscal_year_code: string,
     *     effective_date: string,
     *     journal_entry_id: string,
     *     entry_key: string,
     *     balanced_total_bdt: string,
     *     replayed: bool,
     * }
     */
    public function postOpeningBalance(
        Request $request,
        string $openingKey,
        int $expectedVersion,
        string $entryKey,
    ): array {
        $this->requireUuid($openingKey, $entryKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid opening balance posting version.');
        }

        $this->authorizeGateOnly($request, 'accounting.opening-balances.post');
        if ($this->postingAuthorization === null) {
            throw new DomainException('Financial opening balance posting is unavailable without approved cutover posting policy.');
        }

        return $this->inTransaction(
            $request,
            'accounting.opening-balances.post',
            'Financial opening balance posting was not confirmed. Reconcile using the original opening key.',
            function (int $actor) use ($openingKey, $expectedVersion, $entryKey): array {
                $stored = $this->connection->table('financial_opening_balance_drafts')->useWritePdo()
                    ->where('opening_key', $openingKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Opening balance draft unavailable.');
                }

                $doc = $this->restoreDraft($stored);
                if (
                    $doc->workflow->state !== OrderApprovalState::Approved
                    || $doc->workflow->version !== $expectedVersion
                ) {
                    throw new DomainException('Posting requires the current approved opening balance.');
                }

                $this->lockLedgerAccounts($this->accountIds($doc->lines));

                $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                    ->where('start_date', '<=', $doc->effectiveDate)
                    ->where('end_date', '>=', $doc->effectiveDate)
                    ->sharedLock()
                    ->get(['start_date', 'end_date']);
                FiscalPeriod::assertOpen($doc->effectiveDate, $locks);

                $rawLines = [];
                foreach ($doc->lines as $line) {
                    $rawLines[] = [
                        'account_id' => $line['account_id'],
                        'side' => $line['side'],
                        'amount_bdt' => $line['amount_bdt'],
                    ];
                }

                $validatedEntry = PostedJournalEntry::posting(
                    1,
                    $entryKey,
                    'opening_balance',
                    $openingKey,
                    $doc->effectiveDate,
                    $actor,
                    $rawLines,
                );

                $postingHash = hash('sha256', json_encode([
                    'financial_opening_balance_posting',
                    $openingKey,
                    $expectedVersion,
                    $doc->workflow->contentHash,
                    $entryKey,
                    $doc->effectiveDate,
                    $doc->fiscalYearCode,
                    $doc->balancedTotalBdt,
                    $validatedEntry->fingerprint(),
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('financial_opening_balance_postings')->useWritePdo()
                    ->where('opening_key', $openingKey)->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'effective_date']);

                if ($existing !== null) {
                    if (
                        ! is_string($existing->posting_hash ?? null)
                        || ! hash_equals($postingHash, $existing->posting_hash)
                        || $existing->effective_date !== $doc->effectiveDate
                    ) {
                        throw new DomainException('Opening balance is already posted with different details.');
                    }

                    $existingEntryId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingEntryId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted opening balance journal has been reversed.');
                    }

                    $this->postingAuthorization->authorize($doc, $actor);

                    return [
                        'opening_key' => $openingKey,
                        'fiscal_year_code' => $doc->fiscalYearCode,
                        'effective_date' => $doc->effectiveDate,
                        'journal_entry_id' => (string) $existingEntryId,
                        'entry_key' => $entryKey,
                        'balanced_total_bdt' => $doc->balancedTotalBdt,
                        'replayed' => true,
                    ];
                }

                $priorPostings = $this->connection->table('financial_opening_balance_postings')->useWritePdo()
                    ->where('fiscal_year_code', $doc->fiscalYearCode)
                    ->where('opening_key', '!=', $openingKey)
                    ->lockForUpdate()
                    ->get(['opening_key', 'journal_entry_id']);

                if ($priorPostings->isNotEmpty()) {
                    $priorEntryIds = [];
                    foreach ($priorPostings as $prior) {
                        $priorEntryIds[] = $this->identity($prior->journal_entry_id);
                    }

                    $reversedPrior = [];
                    foreach ($this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('reverses_entry_id', array_values(array_unique($priorEntryIds)))
                        ->pluck('reverses_entry_id') as $reversedId) {
                        $reversedPrior[$this->identity($reversedId)] = true;
                    }

                    foreach ($priorEntryIds as $priorEntryId) {
                        if (! isset($reversedPrior[$priorEntryId])) {
                            throw new DomainException('An active financial opening balance posting already exists for this fiscal year.');
                        }
                    }
                }

                $this->postingAuthorization->authorize($doc, $actor);

                $now = now('UTC');
                $entryId = $this->connection->table('journal_entries')->insertGetId([
                    'entry_key' => $validatedEntry->entryKey,
                    'kind' => $validatedEntry->kind,
                    'reverses_entry_id' => null,
                    'reversal_reason' => null,
                    'source_type' => $validatedEntry->sourceType,
                    'source_id' => $validatedEntry->sourceId,
                    'posting_date' => $validatedEntry->postingDate,
                    'balanced_total_bdt' => $validatedEntry->balancedTotalBdt,
                    'request_hash' => $validatedEntry->fingerprint(),
                    'posted_by' => $actor,
                    'posted_at' => $now,
                ]);
                if (! is_int($entryId) || $entryId < 1) {
                    throw new RuntimeException('Invalid posted opening balance journal entry identity.');
                }

                $lineRows = [];
                foreach ($validatedEntry->lines as $line) {
                    $lineRows[] = [
                        'journal_entry_id' => $entryId,
                        'line_number' => $line['line_number'],
                        'account_id' => $line['account_id'],
                        'side' => $line['side'],
                        'amount_bdt' => $line['amount_bdt'],
                        'supplier_id' => null,
                        'bill_key' => null,
                        'customer_id' => null,
                        'invoice_key' => null,
                    ];
                }

                if (
                    ! $this->connection->table('journal_entry_lines')->insert($lineRows)
                    || ! $this->connection->table('financial_opening_balance_postings')->insert([
                        'opening_key' => $openingKey,
                        'fiscal_year_code' => $doc->fiscalYearCode,
                        'effective_date' => $doc->effectiveDate,
                        'journal_entry_id' => $entryId,
                        'balanced_total_bdt' => $doc->balancedTotalBdt,
                        'posting_hash' => $postingHash,
                        'posted_by' => $actor,
                        'posted_at' => $now,
                    ])
                ) {
                    throw new RuntimeException('Posted opening balance persistence failed.');
                }

                return [
                    'opening_key' => $openingKey,
                    'fiscal_year_code' => $doc->fiscalYearCode,
                    'effective_date' => $doc->effectiveDate,
                    'journal_entry_id' => (string) $entryId,
                    'entry_key' => $entryKey,
                    'balanced_total_bdt' => $doc->balancedTotalBdt,
                    'replayed' => false,
                ];
            },
            true,
        );
    }

    /**
     * @return array{
     *     fiscal_year_code: string,
     *     total_batches: int,
     *     active_batches: int,
     *     reversed_batches: int,
     *     total_debit_bdt: string,
     *     total_credit_bdt: string,
     *     is_balanced: bool,
     *     class_totals: array<string, array{debit_bdt: string, credit_bdt: string}>,
     *     batches: list<array{
     *         opening_key: string,
     *         effective_date: string,
     *         journal_entry_id: int,
     *         reference: ?string,
     *         cutover_note: string,
     *         balanced_total_bdt: string,
     *         is_reversed: bool,
     *         status: string,
     *     }>,
     *     lines: list<array{
     *         opening_key: string,
     *         effective_date: string,
     *         journal_entry_id: int,
     *         account_code: string,
     *         account_name: string,
     *         classification: string,
     *         side: string,
     *         amount_bdt: string,
     *         note: ?string,
     *         is_reversed: bool,
     *         status: string,
     *     }>,
     * }
     */
    public function reconciliation(Request $request, string $fiscalYearCode): array
    {
        $normalizedFy = $this->validateFiscalYearCode($fiscalYearCode);

        return $this->inTransaction(
            $request,
            'accounting.opening-balances.view',
            'Financial opening balance reconciliation could not be verified.',
            function () use ($normalizedFy): array {
                $postingRows = $this->connection->table('financial_opening_balance_postings as p')->useWritePdo()
                    ->join('financial_opening_balance_drafts as d', 'd.opening_key', '=', 'p.opening_key')
                    ->where('p.fiscal_year_code', $normalizedFy)
                    ->orderBy('p.effective_date')
                    ->orderBy('p.journal_entry_id')
                    ->get([
                        'p.opening_key',
                        'p.effective_date',
                        'p.journal_entry_id',
                        'p.balanced_total_bdt',
                        'd.reference',
                        'd.cutover_note',
                    ]);

                $journalIds = [];
                $openingKeys = [];
                $batchMeta = [];
                foreach ($postingRows as $row) {
                    $entryId = $this->identity($row->journal_entry_id);
                    $journalIds[] = $entryId;
                    $openingKeys[] = $row->opening_key;
                    $batchMeta[$row->opening_key] = [
                        'effective_date' => $row->effective_date,
                        'journal_entry_id' => $entryId,
                    ];
                }

                $reversedSet = [];
                if ($journalIds !== []) {
                    foreach ($this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('reverses_entry_id', array_values(array_unique($journalIds)))
                        ->pluck('reverses_entry_id') as $reversedId) {
                        $reversedSet[$this->identity($reversedId)] = true;
                    }
                }

                $lineRows = [];
                $accountIds = [];
                if ($openingKeys !== []) {
                    $lineRows = $this->connection->table('financial_opening_balance_draft_lines')->useWritePdo()
                        ->whereIn('opening_key', array_values(array_unique($openingKeys)))
                        ->orderBy('opening_key')
                        ->orderBy('line_number')
                        ->get(['opening_key', 'account_id', 'side', 'amount_bdt', 'note']);

                    foreach ($lineRows as $lineRow) {
                        $accountIds[$this->identity($lineRow->account_id)] = true;
                    }
                }

                $accountsById = [];
                if ($accountIds !== []) {
                    foreach ($this->connection->table('ledger_accounts')->useWritePdo()
                        ->whereIn('id', array_keys($accountIds))
                        ->get(['id', 'code', 'name', 'classification']) as $acc) {
                        $accountsById[$this->identity($acc->id)] = [
                            'code' => $acc->code,
                            'name' => $acc->name,
                            'classification' => $acc->classification,
                        ];
                    }
                }

                $batches = [];
                $activeCount = 0;
                $reversedCount = 0;
                foreach ($postingRows as $row) {
                    $entryId = $this->identity($row->journal_entry_id);
                    $isReversed = isset($reversedSet[$entryId]);
                    if ($isReversed) {
                        $reversedCount++;
                    } else {
                        $activeCount++;
                    }

                    $batches[] = [
                        'opening_key' => $row->opening_key,
                        'effective_date' => $row->effective_date,
                        'journal_entry_id' => $entryId,
                        'reference' => $row->reference,
                        'cutover_note' => $row->cutover_note,
                        'balanced_total_bdt' => SupplierPaymentDocument::normalizeAmount($row->balanced_total_bdt),
                        'is_reversed' => $isReversed,
                        'status' => $isReversed ? 'reversed' : 'posted',
                    ];
                }

                $classDecimals = [];
                foreach (LedgerAccountClass::cases() as $accountClass) {
                    $classDecimals[$accountClass->value] = [
                        'debit' => BigDecimal::zero(),
                        'credit' => BigDecimal::zero(),
                    ];
                }

                $totalDebit = BigDecimal::zero();
                $totalCredit = BigDecimal::zero();
                $lines = [];

                foreach ($lineRows as $lineRow) {
                    $accountId = $this->identity($lineRow->account_id);
                    if (! isset($accountsById[$accountId], $batchMeta[$lineRow->opening_key])) {
                        throw new DomainException('Missing ledger account metadata in opening balance reconciliation.');
                    }

                    $account = $accountsById[$accountId];
                    $classification = (string) $account['classification'];
                    if (! isset($classDecimals[$classification])) {
                        throw new DomainException('Invalid ledger account classification in opening balance reconciliation.');
                    }

                    $side = (string) $lineRow->side;
                    if ($side !== 'debit' && $side !== 'credit') {
                        throw new DomainException('Invalid opening balance line side stored in reconciliation.');
                    }

                    $amount = SupplierPaymentDocument::normalizeAmount($lineRow->amount_bdt);
                    $meta = $batchMeta[$lineRow->opening_key];
                    $isReversed = isset($reversedSet[$meta['journal_entry_id']]);

                    if (! $isReversed) {
                        $classDecimals[$classification][$side] = $classDecimals[$classification][$side]->plus($amount);
                        if ($side === 'debit') {
                            $totalDebit = $totalDebit->plus($amount);
                        } else {
                            $totalCredit = $totalCredit->plus($amount);
                        }
                    }

                    $lines[] = [
                        'opening_key' => $lineRow->opening_key,
                        'effective_date' => $meta['effective_date'],
                        'journal_entry_id' => $meta['journal_entry_id'],
                        'account_code' => $account['code'],
                        'account_name' => $account['name'],
                        'classification' => $classification,
                        'side' => $side,
                        'amount_bdt' => $amount,
                        'note' => $lineRow->note,
                        'is_reversed' => $isReversed,
                        'status' => $isReversed ? 'reversed' : 'posted',
                    ];
                }

                $classTotals = [];
                foreach ($classDecimals as $classKey => $pair) {
                    $classTotals[$classKey] = [
                        'debit_bdt' => $pair['debit']->toScale(2, RoundingMode::Unnecessary)->__toString(),
                        'credit_bdt' => $pair['credit']->toScale(2, RoundingMode::Unnecessary)->__toString(),
                    ];
                }

                return [
                    'fiscal_year_code' => $normalizedFy,
                    'total_batches' => count($batches),
                    'active_batches' => $activeCount,
                    'reversed_batches' => $reversedCount,
                    'total_debit_bdt' => $totalDebit->toScale(2, RoundingMode::Unnecessary)->__toString(),
                    'total_credit_bdt' => $totalCredit->toScale(2, RoundingMode::Unnecessary)->__toString(),
                    'is_balanced' => $totalDebit->compareTo($totalCredit) === 0,
                    'class_totals' => $classTotals,
                    'batches' => $batches,
                    'lines' => $lines,
                ];
            },
        );
    }

    private function restoreDraft(object $stored): FinancialOpeningBalanceDocument
    {
        $lineRows = $this->connection->table('financial_opening_balance_draft_lines')->useWritePdo()
            ->where('opening_key', $stored->opening_key)
            ->orderBy('line_number')
            ->lockForUpdate()
            ->get(['line_key', 'account_id', 'side', 'amount_bdt', 'note']);

        $lines = [];
        foreach ($lineRows as $lineRow) {
            $lines[] = [
                'line_key' => $lineRow->line_key,
                'account_id' => $this->identity($lineRow->account_id),
                'side' => $lineRow->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($lineRow->amount_bdt),
                'note' => $lineRow->note,
            ];
        }

        return FinancialOpeningBalanceDocument::restore([
            'opening_key' => $stored->opening_key,
            'effective_date' => $stored->effective_date,
            'fiscal_year_code' => $stored->fiscal_year_code,
            'reference' => $stored->reference,
            'cutover_note' => $stored->cutover_note,
            'balanced_total_bdt' => SupplierPaymentDocument::normalizeAmount($stored->balanced_total_bdt),
            'creator_id' => $this->identity($stored->creator_id),
            'last_editor_id' => $this->identity($stored->last_editor_id),
            'content_hash' => $stored->content_hash,
            'state' => $stored->state,
            'version' => $this->identity($stored->version),
            'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
            'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
            'approved_content_hash' => $stored->approved_content_hash,
        ], $lines);
    }

    /**
     * @param  list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>  $lines
     * @return list<int>
     */
    private function accountIds(array $lines): array
    {
        $ids = [];
        foreach ($lines as $line) {
            $ids[] = $line['account_id'];
        }

        return $ids;
    }

    /**
     * @param  list<array{line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>  $lines
     * @return list<array{opening_key: string, line_number: int, line_key: string, account_id: int, side: 'debit'|'credit', amount_bdt: string, note: ?string}>
     */
    private function buildLineRows(string $openingKey, array $lines): array
    {
        $rows = [];
        foreach ($lines as $index => $line) {
            $rows[] = [
                'opening_key' => $openingKey,
                'line_number' => $index + 1,
                'line_key' => $line['line_key'],
                'account_id' => $line['account_id'],
                'side' => $line['side'],
                'amount_bdt' => $line['amount_bdt'],
                'note' => $line['note'],
            ];
        }

        return $rows;
    }

    private function requireUnposted(string $openingKey): void
    {
        $posted = $this->connection->table('financial_opening_balance_postings')->useWritePdo()
            ->where('opening_key', $openingKey)->lockForUpdate()->first(['opening_key']);
        if ($posted !== null) {
            throw new DomainException('Posted opening balance cannot be revised or returned to draft.');
        }
    }

    /**
     * Lock all referenced ledger accounts in deterministic ascending ID order.
     *
     * @param  list<int>  $accountIds
     */
    private function lockLedgerAccounts(array $accountIds): void
    {
        $unique = array_values(array_unique($accountIds));
        sort($unique, SORT_NUMERIC);

        $rows = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', $unique)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'classification', 'kind']);

        if ($rows->count() !== count($unique)) {
            throw new DomainException('Opening balance ledger account is unavailable.');
        }

        foreach ($rows as $row) {
            if ($row->kind !== 'ledger') {
                throw new DomainException('Opening balance requires postable ledger accounts.');
            }
        }
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        Closure $operation,
        bool $preAuthorizedGate = false,
    ): mixed {
        $actor = $preAuthorizedGate ? $this->authorizeMfaOnly($request) : $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Opening balance requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Opening balance requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Opening balance access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (AuthorizationException|DomainException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated opening balance actor required.');
        }

        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated opening balance actor required.');
        }

        $actor = $this->identity($user->getKey());

        if (
            ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Opening balance requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);

        if (
            ! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Opening balance requires current MFA verification.');
        }

        return $actor;
    }

    private function validateFiscalYearCode(string $fiscalYearCode): string
    {
        if (preg_match(self::FISCAL_YEAR_PATTERN, $fiscalYearCode, $matches) !== 1) {
            throw new DomainException('Invalid July-June fiscal year code.');
        }

        $startYear = (int) $matches[1];
        $endYear = (int) $matches[2];
        if ($startYear < 1900 || $endYear !== $startYear + 1) {
            throw new DomainException('Invalid July-June fiscal year range.');
        }

        return $fiscalYearCode;
    }

    private function requireVersion(int $version, string $message): void
    {
        if ($version < 1 || $version > 2147483647) {
            throw new DomainException($message);
        }
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid opening balance UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if (
            (! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
        ) {
            throw new DomainException('Invalid opening balance record identity.');
        }

        return $id;
    }
}
