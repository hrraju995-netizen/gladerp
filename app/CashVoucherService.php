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
 * Unrouted Cash/Bank Debit Voucher & Credit Voucher workflow service
 * (draft, revision, independent review, balanced GL posting, and register).
 *
 * GL posting fails closed until a CashVoucherPostingAuthorization policy
 * implementation is explicitly bound.
 */
final class CashVoucherService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?CashVoucherPostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, amount_bdt: mixed, memo?: mixed}>  $lines
     * @return array{
     *     voucher_key: string,
     *     kind: string,
     *     voucher_date: string,
     *     cash_bank_account_id: int,
     *     total_amount_bdt: string,
     *     version: int,
     *     replayed: bool,
     * }
     */
    public function createDraft(
        Request $request,
        string $voucherKey,
        CashVoucherKind|string $kind,
        string $voucherDate,
        int $cashBankAccountId,
        string $payeeOrPayer,
        ?string $reference,
        string $narration,
        array $lines,
    ): array {
        $this->requireUuid($voucherKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($voucherDate);

        return $this->inTransaction(
            $request,
            'accounting.vouchers.create',
            'Cash voucher draft was not confirmed. Reconcile using the original voucher key.',
            function (int $actor) use (
                $voucherKey,
                $kind,
                $normalizedDate,
                $cashBankAccountId,
                $payeeOrPayer,
                $reference,
                $narration,
                $lines,
            ): array {
                $draft = CashVoucherDocument::draft(
                    creatorId: $actor,
                    voucherKey: $voucherKey,
                    kind: $kind,
                    voucherDate: $normalizedDate,
                    cashBankAccountId: $cashBankAccountId,
                    payeeOrPayer: $payeeOrPayer,
                    reference: $reference,
                    narration: $narration,
                    lines: $lines,
                );

                $this->lockVoucherAccounts(
                    $draft->cashBankAccountId,
                    $this->counterAccountIds($draft->lines),
                );

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('cash_voucher_drafts')->insertOrIgnore([
                    'voucher_key' => $draft->voucherKey,
                    'kind' => $draft->kind->value,
                    'voucher_date' => $draft->voucherDate,
                    'cash_bank_account_id' => $draft->cashBankAccountId,
                    'payee_or_payer' => $draft->payeeOrPayer,
                    'reference' => $draft->reference,
                    'narration' => $draft->narration,
                    'total_amount_bdt' => $draft->totalAmountBdt,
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

                $stored = $this->connection->table('cash_voucher_drafts')->useWritePdo()
                    ->where('voucher_key', $voucherKey)->lockForUpdate()->first();
                if (
                    $stored === null
                    || $stored->kind !== $draft->kind->value
                    || $this->identity($stored->cash_bank_account_id) !== $draft->cashBankAccountId
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->workflow->contentHash, $stored->creation_hash)
                ) {
                    throw new DomainException('Cash voucher key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreDraft($stored);
                    if (
                        $restored->workflow->state !== OrderApprovalState::Draft
                        || $restored->workflow->version !== 1
                    ) {
                        throw new DomainException('Cash voucher replay requires reconciliation.');
                    }

                    return [
                        'voucher_key' => $voucherKey,
                        'kind' => $restored->kind->value,
                        'voucher_date' => $restored->voucherDate,
                        'cash_bank_account_id' => $restored->cashBankAccountId,
                        'total_amount_bdt' => $restored->totalAmountBdt,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('cash_voucher_draft_lines')->insert(
                    $this->buildLineRows($voucherKey, $draft->lines),
                ) || ! $this->connection->table('cash_voucher_events')->insert([
                    'voucher_key' => $voucherKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Cash voucher draft persistence failed.');
                }

                return [
                    'voucher_key' => $voucherKey,
                    'kind' => $draft->kind->value,
                    'voucher_date' => $draft->voucherDate,
                    'cash_bank_account_id' => $draft->cashBankAccountId,
                    'total_amount_bdt' => $draft->totalAmountBdt,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    /**
     * @param  list<array{line_key: mixed, account_id: mixed, amount_bdt: mixed, memo?: mixed}>  $lines
     */
    public function reviseDraft(
        Request $request,
        string $voucherKey,
        int $expectedVersion,
        CashVoucherKind|string $kind,
        string $voucherDate,
        int $cashBankAccountId,
        string $payeeOrPayer,
        ?string $reference,
        string $narration,
        array $lines,
    ): CashVoucherDocument {
        $this->requireUuid($voucherKey);
        $this->requireVersion($expectedVersion, 'Invalid cash voucher revision request.');
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($voucherDate);

        return $this->inTransaction(
            $request,
            'accounting.vouchers.edit',
            'Cash voucher revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use (
                $voucherKey,
                $expectedVersion,
                $kind,
                $normalizedDate,
                $cashBankAccountId,
                $payeeOrPayer,
                $reference,
                $narration,
                $lines,
            ): CashVoucherDocument {
                $stored = $this->connection->table('cash_voucher_drafts')->useWritePdo()
                    ->where('voucher_key', $voucherKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Cash voucher draft unavailable.');
                }
                $this->requireUnposted($voucherKey);
                $before = $this->restoreDraft($stored);

                $after = $before->revise(
                    actorId: $actor,
                    expectedVersion: $expectedVersion,
                    kind: $kind,
                    voucherDate: $normalizedDate,
                    cashBankAccountId: $cashBankAccountId,
                    payeeOrPayer: $payeeOrPayer,
                    reference: $reference,
                    narration: $narration,
                    lines: $lines,
                );

                $this->lockVoucherAccounts(
                    $after->cashBankAccountId,
                    $this->counterAccountIds($after->lines),
                );

                $now = now('UTC');
                $changed = $this->connection->table('cash_voucher_drafts')
                    ->where('voucher_key', $voucherKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'kind' => $after->kind->value,
                        'voucher_date' => $after->voucherDate,
                        'cash_bank_account_id' => $after->cashBankAccountId,
                        'payee_or_payer' => $after->payeeOrPayer,
                        'reference' => $after->reference,
                        'narration' => $after->narration,
                        'total_amount_bdt' => $after->totalAmountBdt,
                        'content_hash' => $after->workflow->contentHash,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'updated_at' => $now,
                    ]);

                $this->connection->table('cash_voucher_draft_lines')
                    ->where('voucher_key', $voucherKey)
                    ->delete();

                if ($changed !== 1 || ! $this->connection->table('cash_voucher_draft_lines')->insert(
                    $this->buildLineRows($voucherKey, $after->lines),
                ) || ! $this->connection->table('cash_voucher_events')->insert([
                    'voucher_key' => $voucherKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Cash voucher revision persistence failed.');
                }

                return $after;
            },
        );
    }

    public function reviewDraft(
        Request $request,
        string $voucherKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): CashVoucherDocument {
        $this->requireUuid($voucherKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)) {
            throw new DomainException('Unsupported cash voucher review action.');
        }
        $this->requireVersion($expectedVersion, 'Invalid cash voucher review request.');

        if ($action === 'return' && ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Returning a cash voucher requires a valid reason.');
        }
        if ($action !== 'return' && $reason !== null) {
            throw new DomainException('Only return reviews accept a reason.');
        }

        return $this->inTransaction(
            $request,
            'accounting.vouchers.'.$action,
            'Cash voucher review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($voucherKey, $expectedVersion, $action, $reason): CashVoucherDocument {
                $stored = $this->connection->table('cash_voucher_drafts')->useWritePdo()
                    ->where('voucher_key', $voucherKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Cash voucher draft unavailable.');
                }
                $this->requireUnposted($voucherKey);
                $before = $this->restoreDraft($stored);
                $this->lockVoucherAccounts(
                    $before->cashBankAccountId,
                    $this->counterAccountIds($before->lines),
                );

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion),
                };

                $now = now('UTC');
                $changed = $this->connection->table('cash_voucher_drafts')
                    ->where('voucher_key', $voucherKey)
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

                if ($changed !== 1 || ! $this->connection->table('cash_voucher_events')->insert([
                    'voucher_key' => $voucherKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Cash voucher review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post an approved Cash/Bank Debit or Credit Voucher to the General Ledger.
     * Fails closed until a CashVoucherPostingAuthorization policy is bound.
     *
     * @return array{
     *     voucher_key: string,
     *     kind: string,
     *     journal_entry_id: string,
     *     entry_key: string,
     *     total_amount_bdt: string,
     *     posting_date: string,
     *     replayed: bool,
     * }
     */
    public function postVoucher(
        Request $request,
        string $voucherKey,
        int $expectedVersion,
        string $entryKey,
        string $postingDate,
    ): array {
        $this->requireUuid($voucherKey, $entryKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid cash voucher posting version.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);

        $this->authorizeGateOnly($request, 'accounting.vouchers.post');
        if ($this->postingAuthorization === null) {
            throw new DomainException('Cash voucher posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            'accounting.vouchers.post',
            'Cash voucher posting was not confirmed. Reconcile using the original voucher key.',
            function (int $actor) use ($voucherKey, $expectedVersion, $entryKey, $normalizedDate): array {
                $stored = $this->connection->table('cash_voucher_drafts')->useWritePdo()
                    ->where('voucher_key', $voucherKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Cash voucher draft unavailable.');
                }

                $voucher = $this->restoreDraft($stored);
                if (
                    $voucher->workflow->state !== OrderApprovalState::Approved
                    || $voucher->workflow->version !== $expectedVersion
                ) {
                    throw new DomainException('Posting requires the current approved Cash Voucher.');
                }

                $this->lockVoucherAccounts(
                    $voucher->cashBankAccountId,
                    $this->counterAccountIds($voucher->lines),
                );

                $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                    ->where('start_date', '<=', $normalizedDate)
                    ->where('end_date', '>=', $normalizedDate)
                    ->sharedLock()
                    ->get(['start_date', 'end_date']);
                FiscalPeriod::assertOpen($normalizedDate, $locks);

                $rawLines = [];
                $counterSide = $voucher->kind->counterSide();
                foreach ($voucher->lines as $line) {
                    $rawLines[] = [
                        'account_id' => $line['account_id'],
                        'side' => $counterSide,
                        'amount_bdt' => $line['amount_bdt'],
                    ];
                }
                $rawLines[] = [
                    'account_id' => $voucher->cashBankAccountId,
                    'side' => $voucher->kind->cashSide(),
                    'amount_bdt' => $voucher->totalAmountBdt,
                ];

                $validatedEntry = PostedJournalEntry::posting(
                    1,
                    $entryKey,
                    'cash_voucher',
                    $voucherKey,
                    $normalizedDate,
                    $actor,
                    $rawLines,
                );

                $postingHash = hash('sha256', json_encode([
                    'cash_voucher_posting',
                    $voucherKey,
                    $expectedVersion,
                    $voucher->workflow->contentHash,
                    $entryKey,
                    $normalizedDate,
                    $voucher->kind->value,
                    $voucher->cashBankAccountId,
                    $voucher->totalAmountBdt,
                    $validatedEntry->fingerprint(),
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('cash_voucher_postings')->useWritePdo()
                    ->where('voucher_key', $voucherKey)->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'posting_date']);

                if ($existing !== null) {
                    if (
                        ! is_string($existing->posting_hash ?? null)
                        || ! hash_equals($postingHash, $existing->posting_hash)
                        || $existing->posting_date !== $normalizedDate
                    ) {
                        throw new DomainException('Cash voucher is already posted with different details.');
                    }

                    $existingEntryId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingEntryId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted cash voucher journal has been reversed.');
                    }

                    $this->postingAuthorization->authorize($voucher, $actor);

                    return [
                        'voucher_key' => $voucherKey,
                        'kind' => $voucher->kind->value,
                        'journal_entry_id' => (string) $existingEntryId,
                        'entry_key' => $entryKey,
                        'total_amount_bdt' => $voucher->totalAmountBdt,
                        'posting_date' => $normalizedDate,
                        'replayed' => true,
                    ];
                }

                $this->postingAuthorization->authorize($voucher, $actor);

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
                    throw new RuntimeException('Invalid posted cash voucher journal entry identity.');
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
                    || ! $this->connection->table('cash_voucher_postings')->insert([
                        'voucher_key' => $voucherKey,
                        'kind' => $voucher->kind->value,
                        'cash_bank_account_id' => $voucher->cashBankAccountId,
                        'journal_entry_id' => $entryId,
                        'total_amount_bdt' => $voucher->totalAmountBdt,
                        'posting_date' => $normalizedDate,
                        'posting_hash' => $postingHash,
                        'posted_by' => $actor,
                        'posted_at' => $now,
                    ])
                ) {
                    throw new RuntimeException('Posted cash voucher persistence failed.');
                }

                return [
                    'voucher_key' => $voucherKey,
                    'kind' => $voucher->kind->value,
                    'journal_entry_id' => (string) $entryId,
                    'entry_key' => $entryKey,
                    'total_amount_bdt' => $voucher->totalAmountBdt,
                    'posting_date' => $normalizedDate,
                    'replayed' => false,
                ];
            },
            true,
        );
    }

    /**
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     kind_filter: ?string,
     *     total_vouchers: int,
     *     active_vouchers: int,
     *     reversed_vouchers: int,
     *     total_receipts_bdt: string,
     *     total_payments_bdt: string,
     *     net_cash_flow_bdt: string,
     *     vouchers: list<array{
     *         voucher_key: string,
     *         kind: string,
     *         kind_label: string,
     *         journal_entry_id: int,
     *         posting_date: string,
     *         cash_bank_account_code: string,
     *         cash_bank_account_name: string,
     *         payee_or_payer: string,
     *         reference: ?string,
     *         narration: string,
     *         line_count: int,
     *         total_amount_bdt: string,
     *         is_reversed: bool,
     *         status: string,
     *     }>,
     * }
     */
    public function register(
        Request $request,
        string $fromDate,
        string $toDate,
        CashVoucherKind|string|null $kind = null,
    ): array {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Cash voucher register start date cannot follow end date.');
        }

        $kindFilter = null;
        if ($kind !== null) {
            if ($kind instanceof CashVoucherKind) {
                $kindFilter = $kind;
            } else {
                $kindFilter = CashVoucherKind::tryFrom($kind);
                if ($kindFilter === null) {
                    throw new DomainException('Unsupported cash voucher register filter.');
                }
            }
        }

        return $this->inTransaction(
            $request,
            'accounting.vouchers.view',
            'Cash voucher register could not be verified.',
            function () use ($from, $to, $kindFilter): array {
                $query = $this->connection->table('cash_voucher_postings as p')->useWritePdo()
                    ->join('cash_voucher_drafts as d', 'd.voucher_key', '=', 'p.voucher_key')
                    ->where('p.posting_date', '>=', $from)
                    ->where('p.posting_date', '<=', $to);

                if ($kindFilter !== null) {
                    $query->where('p.kind', $kindFilter->value);
                }

                $rows = $query
                    ->orderBy('p.posting_date')
                    ->orderBy('p.journal_entry_id')
                    ->get([
                        'p.voucher_key',
                        'p.kind',
                        'p.cash_bank_account_id',
                        'p.journal_entry_id',
                        'p.total_amount_bdt',
                        'p.posting_date',
                        'd.payee_or_payer',
                        'd.reference',
                        'd.narration',
                    ]);

                $journalIds = [];
                $accountIds = [];
                $voucherKeys = [];
                foreach ($rows as $row) {
                    $journalIds[] = $this->identity($row->journal_entry_id);
                    $accountIds[$this->identity($row->cash_bank_account_id)] = true;
                    $voucherKeys[] = $row->voucher_key;
                }

                $reversedSet = [];
                if ($journalIds !== []) {
                    foreach ($this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('reverses_entry_id', array_values(array_unique($journalIds)))
                        ->pluck('reverses_entry_id') as $reversedId) {
                        $reversedSet[$this->identity($reversedId)] = true;
                    }
                }

                $accountsById = [];
                if ($accountIds !== []) {
                    foreach ($this->connection->table('ledger_accounts')->useWritePdo()
                        ->whereIn('id', array_keys($accountIds))
                        ->get(['id', 'code', 'name']) as $acc) {
                        $accountsById[$this->identity($acc->id)] = [
                            'code' => $acc->code,
                            'name' => $acc->name,
                        ];
                    }
                }

                $lineCounts = [];
                if ($voucherKeys !== []) {
                    foreach ($this->connection->table('cash_voucher_draft_lines')->useWritePdo()
                        ->whereIn('voucher_key', array_values(array_unique($voucherKeys)))
                        ->get(['voucher_key']) as $lineRow) {
                        $lineCounts[$lineRow->voucher_key] = ($lineCounts[$lineRow->voucher_key] ?? 0) + 1;
                    }
                }

                $totalReceipts = BigDecimal::zero();
                $totalPayments = BigDecimal::zero();
                $activeCount = 0;
                $reversedCount = 0;
                $vouchers = [];

                foreach ($rows as $row) {
                    $entryId = $this->identity($row->journal_entry_id);
                    $cashBankId = $this->identity($row->cash_bank_account_id);
                    if (! isset($accountsById[$cashBankId])) {
                        throw new DomainException('Missing cash/bank account metadata in voucher register.');
                    }

                    $resolvedKind = CashVoucherKind::tryFrom((string) $row->kind);
                    if ($resolvedKind === null) {
                        throw new DomainException('Invalid cash voucher kind stored in posting register.');
                    }

                    $amount = SupplierPaymentDocument::normalizeAmount($row->total_amount_bdt);
                    $isReversed = isset($reversedSet[$entryId]);
                    if ($isReversed) {
                        $reversedCount++;
                    } else {
                        $activeCount++;
                        if ($resolvedKind === CashVoucherKind::CreditVoucher) {
                            $totalReceipts = $totalReceipts->plus($amount);
                        } else {
                            $totalPayments = $totalPayments->plus($amount);
                        }
                    }

                    $vouchers[] = [
                        'voucher_key' => $row->voucher_key,
                        'kind' => $resolvedKind->value,
                        'kind_label' => $resolvedKind->label(),
                        'journal_entry_id' => $entryId,
                        'posting_date' => $row->posting_date,
                        'cash_bank_account_code' => $accountsById[$cashBankId]['code'],
                        'cash_bank_account_name' => $accountsById[$cashBankId]['name'],
                        'payee_or_payer' => $row->payee_or_payer,
                        'reference' => $row->reference,
                        'narration' => $row->narration,
                        'line_count' => $lineCounts[$row->voucher_key] ?? 0,
                        'total_amount_bdt' => $amount,
                        'is_reversed' => $isReversed,
                        'status' => $isReversed ? 'reversed' : 'posted',
                    ];
                }

                $receiptsString = $totalReceipts->toScale(2, RoundingMode::Unnecessary)->__toString();
                $paymentsString = $totalPayments->toScale(2, RoundingMode::Unnecessary)->__toString();
                $netCashFlowString = $totalReceipts->minus($totalPayments)
                    ->toScale(2, RoundingMode::Unnecessary)->__toString();

                return [
                    'from_date' => $from,
                    'to_date' => $to,
                    'kind_filter' => $kindFilter?->value,
                    'total_vouchers' => count($vouchers),
                    'active_vouchers' => $activeCount,
                    'reversed_vouchers' => $reversedCount,
                    'total_receipts_bdt' => $receiptsString,
                    'total_payments_bdt' => $paymentsString,
                    'net_cash_flow_bdt' => $netCashFlowString,
                    'vouchers' => $vouchers,
                ];
            },
        );
    }

    private function restoreDraft(object $stored): CashVoucherDocument
    {
        $lineRows = $this->connection->table('cash_voucher_draft_lines')->useWritePdo()
            ->where('voucher_key', $stored->voucher_key)
            ->orderBy('line_number')
            ->lockForUpdate()
            ->get(['line_key', 'account_id', 'amount_bdt', 'memo']);

        $lines = [];
        foreach ($lineRows as $lineRow) {
            $lines[] = [
                'line_key' => $lineRow->line_key,
                'account_id' => $this->identity($lineRow->account_id),
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($lineRow->amount_bdt),
                'memo' => $lineRow->memo,
            ];
        }

        return CashVoucherDocument::restore([
            'voucher_key' => $stored->voucher_key,
            'kind' => $stored->kind,
            'voucher_date' => $stored->voucher_date,
            'cash_bank_account_id' => $this->identity($stored->cash_bank_account_id),
            'payee_or_payer' => $stored->payee_or_payer,
            'reference' => $stored->reference,
            'narration' => $stored->narration,
            'total_amount_bdt' => SupplierPaymentDocument::normalizeAmount($stored->total_amount_bdt),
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
     * @param  list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>  $lines
     * @return list<int>
     */
    private function counterAccountIds(array $lines): array
    {
        $ids = [];
        foreach ($lines as $line) {
            $ids[] = $line['account_id'];
        }

        return $ids;
    }

    /**
     * @param  list<array{line_key: string, account_id: int, amount_bdt: string, memo: ?string}>  $lines
     * @return list<array{voucher_key: string, line_number: int, line_key: string, account_id: int, amount_bdt: string, memo: ?string}>
     */
    private function buildLineRows(string $voucherKey, array $lines): array
    {
        $rows = [];
        foreach ($lines as $index => $line) {
            $rows[] = [
                'voucher_key' => $voucherKey,
                'line_number' => $index + 1,
                'line_key' => $line['line_key'],
                'account_id' => $line['account_id'],
                'amount_bdt' => $line['amount_bdt'],
                'memo' => $line['memo'],
            ];
        }

        return $rows;
    }

    private function requireUnposted(string $voucherKey): void
    {
        $posted = $this->connection->table('cash_voucher_postings')->useWritePdo()
            ->where('voucher_key', $voucherKey)->lockForUpdate()->first(['voucher_key']);
        if ($posted !== null) {
            throw new DomainException('Posted cash voucher cannot be revised or returned to draft.');
        }
    }

    /**
     * Lock cash/bank and counter accounts in deterministic ascending ID order.
     *
     * @param  list<int>  $counterAccountIds
     */
    private function lockVoucherAccounts(int $cashBankAccountId, array $counterAccountIds): void
    {
        $allIds = array_values(array_unique([$cashBankAccountId, ...$counterAccountIds]));
        sort($allIds, SORT_NUMERIC);

        $rows = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', $allIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'classification', 'kind']);

        if ($rows->count() !== count($allIds)) {
            throw new DomainException('Cash voucher ledger account is unavailable.');
        }

        foreach ($rows as $row) {
            $id = $this->identity($row->id);
            if ($row->kind !== 'ledger') {
                throw new DomainException('Cash voucher accounts must be postable ledger accounts.');
            }
            if ($id === $cashBankAccountId && $row->classification !== LedgerAccountClass::Assets->value) {
                throw new DomainException('Cash/bank voucher header account must belong to assets.');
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
            throw new DomainException('Cash voucher requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Cash voucher requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Cash voucher access changed.');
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
            throw new DomainException('Authenticated cash voucher actor required.');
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
            throw new DomainException('Authenticated cash voucher actor required.');
        }

        $actor = $this->identity($user->getKey());

        if (
            ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Cash voucher requires current MFA verification.');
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
            throw new DomainException('Cash voucher requires current MFA verification.');
        }

        return $actor;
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
                throw new DomainException('Invalid cash voucher UUID.');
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
            throw new DomainException('Invalid cash voucher record identity.');
        }

        return $id;
    }
}
