<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;

/** The caller holds the supplier bill posting locks until the journal is complete. */
final class SupplierCredit
{
    public const APPLICATION = 'supplier_credit_application';

    public const REFUND = 'supplier_credit_refund';

    public function __construct(private Connection $connection) {}

    /** @param array{supplier_id:int,warehouse_id:int,payable_account_id:int,payable_bdt:string,journal_entry_id:int} $bill
     * @return array<string,string|bool>
     */
    public function refund(array $bill, string $from, string $note, string $key, string $method, string $amount, string $date, int $actor): array
    {
        $code = match ($method) {
            'cash' => config('business.coa.cash_in_hand'),
            'bank' => config('business.coa.cash_at_bank'),
            default => throw new DomainException('Invalid refund method.'),
        };
        $asset = $this->connection->table('ledger_accounts')->useWritePdo()->where('code', $code)
            ->where('kind', 'ledger')->sharedLock()->first(['id', 'classification']);
        if (! $asset || $asset->classification !== LedgerAccountClass::Assets->value || (int) $asset->id === $bill['payable_account_id']) {
            throw new DomainException('Cash or bank asset account required.');
        }
        $journal = PostedJournalEntry::posting(1, $key, self::REFUND, $note.':'.$key, $date, $actor, [
            ['account_id' => (int) $asset->id, 'side' => 'debit', 'amount_bdt' => $amount],
            ['account_id' => $bill['payable_account_id'], 'side' => 'credit', 'amount_bdt' => $amount,
                'supplier_id' => $bill['supplier_id'], 'bill_key' => $from],
        ]);

        return $this->post($journal, $bill, $from, $note) + ['refund_key' => $key, 'method' => $method];
    }

    /** @param array<string,int|string> $bill
     * @return array<string,string|bool>
     */
    public function apply(array $bill, array $target, string $from, string $to, string $note, string $key, string $amount, string $date, int $actor): array
    {
        if ($from === $to || $bill['supplier_id'] !== $target['supplier_id']) {
            throw new DomainException('Choose another bill from the same supplier.');
        }
        $journal = PostedJournalEntry::posting(1, $key, self::APPLICATION, $note.':'.$key, $date, $actor, [
            ['account_id' => $target['payable_account_id'], 'side' => 'debit', 'amount_bdt' => $amount,
                'supplier_id' => $bill['supplier_id'], 'bill_key' => $to],
            ['account_id' => $bill['payable_account_id'], 'side' => 'credit', 'amount_bdt' => $amount,
                'supplier_id' => $bill['supplier_id'], 'bill_key' => $from],
        ]);

        return $this->post($journal, $bill, $from, $note, $target) + ['application_key' => $key, 'target_bill_key' => $to];
    }

    /** @param array<string,int|string> $bill
     * @param  array<string,int|string>|null  $target
     * @return array<string,string|bool>
     */
    private function post(PostedJournalEntry $journal, array $bill, string $from, string $note, ?array $target = null): array
    {
        if ($this->connection->transactionLevel() < 1) {
            throw new DomainException('Supplier credit requires a posting transaction.');
        }
        $existing = $this->connection->table('journal_entries')->useWritePdo()
            ->where('entry_key', $journal->entryKey)->sharedLock()->first(['id', 'posted_by', 'request_hash']);
        if ($existing) {
            if ((int) $existing->posted_by !== $journal->postedBy || ! hash_equals($existing->request_hash, $journal->fingerprint())
                || $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $existing->id)->first(['id'])) {
                throw new DomainException('Conflicting or reversed supplier credit.');
            }
            $id = (int) $existing->id;
        } else {
            $date = $journal->postingDate;
            if ($date !== now('Asia/Dhaka')->format('Y-m-d')) {
                throw new DomainException('Record supplier credit on the current business date.');
            }
            $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->sharedLock()->get(['start_date', 'end_date']);
            FiscalPeriod::assertOpen($date, $locks);
            $available = $this->available($bill, $from, $note, $date);
            if ($target !== null) {
                $due = $this->available($target, $journal->lines[0]['bill_key'], null, $date);
                $available = BigDecimal::min($available, $due);
            }
            if ($available->compareTo($journal->balancedTotalBdt) < 0) {
                throw new DomainException('Insufficient unused supplier credit.');
            }
            $id = (new SalesJournalWriter($this->connection))->insert($journal, now('UTC'));
        }

        return ['bill_key' => $from, 'debit_note_key' => $note, 'supplier_id' => (string) $bill['supplier_id'],
            'amount_bdt' => $journal->balancedTotalBdt, 'journal_entry_id' => (string) $id, 'replayed' => $existing !== null];
    }

    /** @param array<string,int|string> $bill */
    private function available(array $bill, string $key, ?string $note, string $date): BigDecimal
    {
        $rows = $this->connection->table('journal_entry_lines as ap')->useWritePdo()
            ->join('journal_entries as j', 'j.id', '=', 'ap.journal_entry_id')
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'j.id')
            ->where('ap.supplier_id', $bill['supplier_id'])->where('ap.bill_key', $key)
            ->where('j.kind', 'posting')->whereNull('undo.id')
            ->get(['j.id', 'j.entry_key', 'j.source_type', 'j.source_id', 'j.posting_date', 'ap.account_id', 'ap.side', 'ap.amount_bdt']);
        $balance = $unused = BigDecimal::of('0.00');
        $found = false;
        foreach ($rows as $row) {
            if ($row->posting_date > $date || (int) $row->account_id !== $bill['payable_account_id']) {
                throw new DomainException('Unreconciled supplier activity.');
            }
            $amount = BigDecimal::of($row->amount_bdt);
            if ($row->source_type === 'supplier_bill' && ! $found && (int) $row->id === $bill['journal_entry_id']
                && $row->source_id === $key && $row->side === 'credit' && $amount->compareTo($bill['payable_bdt']) === 0) {
                $found = true;
                $balance = $balance->minus($amount);
            } elseif (in_array($row->source_type, [SupplierDebitNote::SOURCE, SupplierDebitNote::RECEIPT_ADJUSTMENT, 'supplier_payment', self::APPLICATION], true) && $row->side === 'debit') {
                $balance = $balance->plus($amount);
                if ($row->source_type === SupplierDebitNote::SOURCE && $row->entry_key === $note) {
                    $unused = $unused->plus($amount);
                }
            } elseif (in_array($row->source_type, [self::REFUND, self::APPLICATION], true) && $row->side === 'credit') {
                $balance = $balance->minus($amount);
                if (explode(':', $row->source_id, 2)[0] === $note) {
                    $unused = $unused->minus($amount);
                }
            } else {
                throw new DomainException('Unexpected supplier journal.');
            }
        }
        if (! $found) {
            throw new DomainException('Missing original supplier bill.');
        }

        return $note === null ? $balance->negated() : BigDecimal::min($unused, $balance);
    }

    /** @param list<string> $keys
     * @return array<string,string>
     */
    public function refunds(array $keys, ?string $through = null): array
    {
        return $this->totals($keys, $through, self::REFUND);
    }

    /** @param list<string> $keys
     * @return array<string,string>
     */
    public function movements(array $keys, ?string $through = null): array
    {
        return $this->totals($keys, $through, self::APPLICATION);
    }

    /** @param list<string> $keys
     * @return array<string,string>
     */
    private function totals(array $keys, ?string $through, string $source): array
    {
        return $this->connection->table('journal_entry_lines as sc')->useWritePdo()
            ->join('journal_entries as j', 'j.id', '=', 'sc.journal_entry_id')
            ->leftJoin('journal_entries as undo', static function (JoinClause $join) use ($through): void {
                $join->on('undo.reverses_entry_id', '=', 'j.id');
                if ($through !== null) {
                    $join->where('undo.posting_date', '<=', $through);
                }
            })->where('j.kind', 'posting')->whereNull('undo.id')->where('j.source_type', $source)
            ->when($through !== null, fn ($q) => $q->where('j.posting_date', '<=', $through))
            ->whereIn('sc.bill_key', $keys)->groupBy('sc.bill_key')
            ->selectRaw("sc.bill_key, SUM(CASE WHEN sc.side = 'credit' THEN sc.amount_bdt ELSE -sc.amount_bdt END) AS amount")->pluck('amount', 'bill_key')->all();
    }
}
