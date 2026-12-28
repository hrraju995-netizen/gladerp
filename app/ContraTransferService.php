<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted Contra Voucher / Internal Cash-Bank Transfer service (draft/review/GL posting
 * and register). Posting remains disabled until an approved ContraTransferPostingAuthorization
 * implementation is bound.
 */
final class ContraTransferService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?ContraTransferPostingAuthorization $postingAuthorization = null,
    ) {}

    /**
     * @return array{
     *     transfer_key: string,
     *     source_account_id: int,
     *     destination_account_id: int,
     *     transfer_date: string,
     *     amount_bdt: string,
     *     version: int,
     *     replayed: bool
     * }
     */
    public function createDraft(
        Request $request,
        string $transferKey,
        int $sourceAccountId,
        int $destinationAccountId,
        string $transferDate,
        string $amountBdt,
        string $referenceNote,
    ): array {
        $this->requireUuid($transferKey);
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);

        return $this->inTransaction(
            $request,
            'accounting.contra.create',
            'Contra transfer draft was not confirmed. Reconcile using the original transfer key.',
            function (int $actor) use (
                $transferKey,
                $sourceAccountId,
                $destinationAccountId,
                $normalizedDate,
                $amountBdt,
                $referenceNote,
            ): array {
                $draft = ContraTransferDocument::draft(
                    $transferKey,
                    $sourceAccountId,
                    $destinationAccountId,
                    $normalizedDate,
                    $amountBdt,
                    $referenceNote,
                    $actor,
                );
                $this->lockAssetLedgerAccounts([$sourceAccountId, $destinationAccountId]);

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('contra_transfer_drafts')->insertOrIgnore([
                    'transfer_key' => $draft->transferKey,
                    'source_account_id' => $draft->sourceAccountId,
                    'destination_account_id' => $draft->destinationAccountId,
                    'transfer_date' => $draft->transferDate,
                    'amount_bdt' => $draft->amountBdt,
                    'reference_note' => $draft->referenceNote,
                    'creation_hash' => $draft->creationFingerprint,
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
                $stored = $this->connection->table('contra_transfer_drafts')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()->first();
                if ($stored === null
                    || $this->identity($stored->source_account_id) !== $sourceAccountId
                    || $this->identity($stored->destination_account_id) !== $destinationAccountId
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->creationFingerprint, $stored->creation_hash)) {
                    throw new DomainException('Contra transfer draft key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreDraft($stored);
                    if ($restored->workflow->state !== OrderApprovalState::Draft || $restored->workflow->version !== 1) {
                        throw new DomainException('Contra transfer replay requires reconciliation.');
                    }

                    return [
                        'transfer_key' => $transferKey,
                        'source_account_id' => $sourceAccountId,
                        'destination_account_id' => $destinationAccountId,
                        'transfer_date' => $restored->transferDate,
                        'amount_bdt' => $restored->amountBdt,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('contra_transfer_events')->insert([
                    'transfer_key' => $transferKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Contra transfer draft audit failed.');
                }

                return [
                    'transfer_key' => $transferKey,
                    'source_account_id' => $sourceAccountId,
                    'destination_account_id' => $destinationAccountId,
                    'transfer_date' => $draft->transferDate,
                    'amount_bdt' => $draft->amountBdt,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    public function reviseDraft(
        Request $request,
        string $transferKey,
        int $expectedVersion,
        int $sourceAccountId,
        int $destinationAccountId,
        string $transferDate,
        string $amountBdt,
        string $referenceNote,
    ): ContraTransferDocument {
        $this->requireUuid($transferKey);
        if ($expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid contra transfer revision request.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($transferDate);

        return $this->inTransaction(
            $request,
            'accounting.contra.edit',
            'Contra transfer revision was not confirmed. Check the draft state before retrying.',
            function (int $actor) use (
                $transferKey,
                $expectedVersion,
                $sourceAccountId,
                $destinationAccountId,
                $normalizedDate,
                $amountBdt,
                $referenceNote,
            ): ContraTransferDocument {
                $stored = $this->connection->table('contra_transfer_drafts')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Contra transfer draft unavailable.');
                }
                $this->requireUnposted($transferKey);
                $before = $this->restoreDraft($stored);
                $after = $before->revise(
                    $actor,
                    $expectedVersion,
                    $sourceAccountId,
                    $destinationAccountId,
                    $normalizedDate,
                    $amountBdt,
                    $referenceNote,
                );
                if ($after === $before) {
                    return $before;
                }

                $this->lockAssetLedgerAccounts([
                    $before->sourceAccountId,
                    $before->destinationAccountId,
                    $after->sourceAccountId,
                    $after->destinationAccountId,
                ]);

                $now = now('UTC');
                $changed = $this->connection->table('contra_transfer_drafts')
                    ->where('transfer_key', $transferKey)
                    ->where('version', $expectedVersion)
                    ->where('state', OrderApprovalState::Draft->value)
                    ->update([
                        'source_account_id' => $after->sourceAccountId,
                        'destination_account_id' => $after->destinationAccountId,
                        'transfer_date' => $after->transferDate,
                        'amount_bdt' => $after->amountBdt,
                        'reference_note' => $after->referenceNote,
                        'content_hash' => $after->workflow->contentHash,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'version' => $after->workflow->version,
                        'updated_at' => $now,
                    ]);
                if ($changed !== 1 || ! $this->connection->table('contra_transfer_events')->insert([
                    'transfer_key' => $transferKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Contra transfer revision update failed.');
                }

                return $after;
            },
        );
    }

    public function reviewDraft(
        Request $request,
        string $transferKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): ContraTransferDocument {
        $this->requireUuid($transferKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)
            || $expectedVersion < 1
            || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid contra transfer review request.');
        }

        return $this->inTransaction(
            $request,
            'accounting.contra.'.$action,
            'Contra transfer review was not confirmed. Check the draft state before retrying.',
            function (int $actor) use ($transferKey, $expectedVersion, $action, $reason): ContraTransferDocument {
                $stored = $this->connection->table('contra_transfer_drafts')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Contra transfer draft unavailable.');
                }
                $this->requireUnposted($transferKey);
                $before = $this->restoreDraft($stored);
                $this->lockAssetLedgerAccounts([$before->sourceAccountId, $before->destinationAccountId]);

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion, $reason ?? ''),
                };

                $changed = $this->connection->table('contra_transfer_drafts')
                    ->where('transfer_key', $transferKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => now('UTC'),
                    ]);
                if ($changed !== 1 || ! $this->connection->table('contra_transfer_events')->insert([
                    'transfer_key' => $transferKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => now('UTC'),
                ])) {
                    throw new RuntimeException('Contra transfer review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Post an approved Contra Transfer to the General Ledger (Dr Destination Asset, Cr Source Asset).
     * Remains disabled until an approved ContraTransferPostingAuthorization implementation is bound.
     *
     * @return array{
     *     transfer_key: string,
     *     journal_entry_id: string,
     *     entry_key: string,
     *     amount_bdt: string,
     *     posting_date: string,
     *     replayed: bool
     * }
     */
    public function postTransfer(
        Request $request,
        string $transferKey,
        int $expectedVersion,
        string $entryKey,
        string $postingDate,
    ): array {
        $this->requireUuid($transferKey, $entryKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid contra transfer posting version.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);

        $this->authorizeGateOnly($request, 'accounting.contra.post');
        if ($this->postingAuthorization === null) {
            throw new DomainException('Contra transfer posting is unavailable without approved posting policy.');
        }

        return $this->inTransaction(
            $request,
            'accounting.contra.post',
            'Contra transfer posting was not confirmed. Reconcile using the original transfer key.',
            function (int $actor) use ($transferKey, $expectedVersion, $entryKey, $normalizedDate): array {
                $stored = $this->connection->table('contra_transfer_drafts')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Contra transfer draft unavailable.');
                }
                $transfer = $this->restoreDraft($stored);
                if ($transfer->workflow->state !== OrderApprovalState::Approved
                    || $transfer->workflow->version !== $expectedVersion) {
                    throw new DomainException('Posting requires the current approved Contra Transfer.');
                }

                $this->lockAssetLedgerAccounts([$transfer->sourceAccountId, $transfer->destinationAccountId]);

                $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                    ->where('start_date', '<=', $normalizedDate)
                    ->where('end_date', '>=', $normalizedDate)
                    ->sharedLock()
                    ->get(['start_date', 'end_date']);
                FiscalPeriod::assertOpen($normalizedDate, $locks);

                $validatedEntry = PostedJournalEntry::posting(
                    1,
                    $entryKey,
                    'contra_transfer',
                    $transferKey,
                    $normalizedDate,
                    $actor,
                    [
                        ['account_id' => $transfer->destinationAccountId, 'side' => 'debit', 'amount_bdt' => $transfer->amountBdt],
                        ['account_id' => $transfer->sourceAccountId, 'side' => 'credit', 'amount_bdt' => $transfer->amountBdt],
                    ],
                );
                $postingHash = hash('sha256', json_encode([
                    'contra_transfer_posting',
                    $transferKey,
                    $expectedVersion,
                    $transfer->workflow->contentHash,
                    $entryKey,
                    $normalizedDate,
                    $transfer->sourceAccountId,
                    $transfer->destinationAccountId,
                    $transfer->amountBdt,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('contra_transfer_postings')->useWritePdo()
                    ->where('transfer_key', $transferKey)->lockForUpdate()
                    ->first(['journal_entry_id', 'posting_hash', 'posting_date']);
                if ($existing !== null) {
                    if (! is_string($existing->posting_hash ?? null)
                        || ! hash_equals($postingHash, $existing->posting_hash)
                        || $existing->posting_date !== $normalizedDate) {
                        throw new DomainException('Contra transfer is already posted with different details.');
                    }
                    $existingEntryId = $this->identity($existing->journal_entry_id);
                    $reversed = $this->connection->table('journal_entries')->useWritePdo()
                        ->where('reverses_entry_id', $existingEntryId)->sharedLock()->first(['id']);
                    if ($reversed !== null) {
                        throw new DomainException('The posted contra transfer journal has been reversed.');
                    }

                    $this->postingAuthorization->authorizeContraTransferPosting(
                        $this->connection,
                        $transferKey,
                        $transfer->sourceAccountId,
                        $transfer->destinationAccountId,
                        $transfer->amountBdt,
                        $actor,
                        $normalizedDate,
                    );

                    return [
                        'transfer_key' => $transferKey,
                        'journal_entry_id' => (string) $existingEntryId,
                        'entry_key' => $entryKey,
                        'amount_bdt' => $transfer->amountBdt,
                        'posting_date' => $normalizedDate,
                        'replayed' => true,
                    ];
                }

                $this->postingAuthorization->authorizeContraTransferPosting(
                    $this->connection,
                    $transferKey,
                    $transfer->sourceAccountId,
                    $transfer->destinationAccountId,
                    $transfer->amountBdt,
                    $actor,
                    $normalizedDate,
                );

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
                    throw new RuntimeException('Invalid posted contra journal entry identity.');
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

                if (! $this->connection->table('journal_entry_lines')->insert($lineRows)
                    || ! $this->connection->table('contra_transfer_postings')->insert([
                        'transfer_key' => $transferKey,
                        'source_account_id' => $transfer->sourceAccountId,
                        'destination_account_id' => $transfer->destinationAccountId,
                        'journal_entry_id' => $entryId,
                        'amount_bdt' => $transfer->amountBdt,
                        'posting_date' => $normalizedDate,
                        'posting_hash' => $postingHash,
                        'posted_by' => $actor,
                        'posted_at' => $now,
                    ])) {
                    throw new RuntimeException('Posted contra transfer persistence failed.');
                }

                return [
                    'transfer_key' => $transferKey,
                    'journal_entry_id' => (string) $entryId,
                    'entry_key' => $entryKey,
                    'amount_bdt' => $transfer->amountBdt,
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
     *     total_transfers: int,
     *     active_transfers: int,
     *     reversed_transfers: int,
     *     total_transferred_bdt: string,
     *     combined_liquidity_impact_bdt: string,
     *     transfers: list<array{
     *         transfer_key: string,
     *         journal_entry_id: int,
     *         posting_date: string,
     *         source_account_code: string,
     *         source_account_name: string,
     *         destination_account_code: string,
     *         destination_account_name: string,
     *         reference_note: string,
     *         amount_bdt: string,
     *         is_reversed: bool,
     *         status: string
     *     }>
     * }
     */
    public function register(Request $request, string $fromDate, string $toDate): array
    {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Contra transfer register start date cannot follow end date.');
        }

        return $this->inTransaction(
            $request,
            'accounting.contra.view',
            'Contra transfer register could not be verified.',
            function () use ($from, $to): array {
                $rows = $this->connection->table('contra_transfer_postings as p')->useWritePdo()
                    ->join('contra_transfer_drafts as d', 'd.transfer_key', '=', 'p.transfer_key')
                    ->where('p.posting_date', '>=', $from)
                    ->where('p.posting_date', '<=', $to)
                    ->orderBy('p.posting_date')
                    ->orderBy('p.journal_entry_id')
                    ->get([
                        'p.transfer_key',
                        'p.source_account_id',
                        'p.destination_account_id',
                        'p.journal_entry_id',
                        'p.amount_bdt',
                        'p.posting_date',
                        'd.reference_note',
                    ]);

                $journalIds = [];
                $accountIds = [];
                foreach ($rows as $row) {
                    $journalIds[] = $this->identity($row->journal_entry_id);
                    $accountIds[$this->identity($row->source_account_id)] = true;
                    $accountIds[$this->identity($row->destination_account_id)] = true;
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

                $totalTransferred = BigDecimal::zero()->toScale(2);
                $activeCount = 0;
                $reversedCount = 0;
                $transfers = [];

                foreach ($rows as $row) {
                    $entryId = $this->identity($row->journal_entry_id);
                    $sourceId = $this->identity($row->source_account_id);
                    $destId = $this->identity($row->destination_account_id);
                    if (! isset($accountsById[$sourceId], $accountsById[$destId])) {
                        throw new DomainException('Missing ledger account metadata in contra register.');
                    }

                    $amount = SupplierPaymentDocument::normalizeAmount($row->amount_bdt);
                    $isReversed = isset($reversedSet[$entryId]);
                    if ($isReversed) {
                        $reversedCount++;
                    } else {
                        $activeCount++;
                        $totalTransferred = $totalTransferred->plus($amount)->toScale(2);
                    }

                    $transfers[] = [
                        'transfer_key' => $row->transfer_key,
                        'journal_entry_id' => $entryId,
                        'posting_date' => $row->posting_date,
                        'source_account_code' => $accountsById[$sourceId]['code'],
                        'source_account_name' => $accountsById[$sourceId]['name'],
                        'destination_account_code' => $accountsById[$destId]['code'],
                        'destination_account_name' => $accountsById[$destId]['name'],
                        'reference_note' => $row->reference_note,
                        'amount_bdt' => $amount,
                        'is_reversed' => $isReversed,
                        'status' => $isReversed ? 'reversed' : 'posted',
                    ];
                }

                return [
                    'from_date' => $from,
                    'to_date' => $to,
                    'total_transfers' => count($transfers),
                    'active_transfers' => $activeCount,
                    'reversed_transfers' => $reversedCount,
                    'total_transferred_bdt' => (string) $totalTransferred,
                    'combined_liquidity_impact_bdt' => '0.00',
                    'transfers' => $transfers,
                ];
            },
        );
    }

    private function restoreDraft(object $stored): ContraTransferDocument
    {
        return ContraTransferDocument::restore([
            'transfer_key' => $stored->transfer_key,
            'source_account_id' => $this->identity($stored->source_account_id),
            'destination_account_id' => $this->identity($stored->destination_account_id),
            'transfer_date' => $stored->transfer_date,
            'amount_bdt' => SupplierPaymentDocument::normalizeAmount($stored->amount_bdt),
            'reference_note' => $stored->reference_note,
            'creation_hash' => $stored->creation_hash,
            'workflow' => [
                'creator_id' => $this->identity($stored->creator_id),
                'last_editor_id' => $this->identity($stored->last_editor_id),
                'content_hash' => $stored->content_hash,
                'state' => $stored->state,
                'version' => $this->identity($stored->version),
                'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
                'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
                'approved_content_hash' => $stored->approved_content_hash,
            ],
        ]);
    }

    private function requireUnposted(string $transferKey): void
    {
        $posted = $this->connection->table('contra_transfer_postings')->useWritePdo()
            ->where('transfer_key', $transferKey)->lockForUpdate()->first(['transfer_key']);
        if ($posted !== null) {
            throw new DomainException('Posted contra transfer cannot be revised or returned to draft.');
        }
    }

    /**
     * @param  list<int>  $accountIds
     */
    private function lockAssetLedgerAccounts(array $accountIds): void
    {
        $unique = array_values(array_unique($accountIds));
        sort($unique, SORT_NUMERIC);
        $rows = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('id', $unique)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'classification', 'kind']);
        if ($rows->count() !== count($unique)) {
            throw new DomainException('Contra transfer ledger account is unavailable.');
        }
        foreach ($rows as $row) {
            if ($row->classification !== LedgerAccountClass::Assets->value || $row->kind !== 'ledger') {
                throw new DomainException('Contra transfer requires postable asset ledger accounts.');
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
            throw new DomainException('Contra transfer requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Contra transfer requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Contra transfer access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated contra transfer actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated contra transfer actor required.');
        }
        $actor = $this->identity($user->getKey());
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Contra transfer requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);
        if (! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Contra transfer requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid contra transfer UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid contra transfer record identity.');
        }

        return $id;
    }
}
