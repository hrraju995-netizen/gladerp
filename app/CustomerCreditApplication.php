<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;

/** Both invoice postings must be locked before checking either balance. */
final class CustomerCreditApplication
{
    public const SOURCE = 'customer_credit_application';

    public function __construct(private Connection $connection) {}

    /**
     * @param  array<string,array{customer_id:int,receivable_account_id:int,receivable_bdt:string,journal_entry_id:int,warehouse_id:int}>  $invoices
     * @return array<string,string|bool>
     */
    public function post(array $invoices, string $from, string $to, string $note, string $key, string $amount, string $date, int $actor): array
    {
        $source = $invoices[$from];
        $target = $invoices[$to];
        if ($from === $to || $source['customer_id'] !== $target['customer_id']) {
            throw new DomainException('Select another invoice of the same customer.');
        }
        $journal = PostedJournalEntry::posting(1, $key, self::SOURCE, $note.':'.$key, $date, $actor, [
            ['account_id' => $source['receivable_account_id'], 'side' => 'debit', 'customer_id' => $source['customer_id'], 'invoice_key' => $from, 'amount_bdt' => $amount],
            ['account_id' => $target['receivable_account_id'], 'side' => 'credit', 'customer_id' => $target['customer_id'], 'invoice_key' => $to, 'amount_bdt' => $amount],
        ]);
        $existing = $this->connection->table('journal_entries')->useWritePdo()->where('entry_key', $key)
            ->sharedLock()->first(['id', 'posted_by', 'request_hash']);
        if ($existing !== null) {
            if ((int) $existing->posted_by !== $actor || ! hash_equals($journal->fingerprint(), $existing->request_hash)
                || $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $existing->id)->first(['id'])) {
                throw new DomainException('Credit application key already used.');
            }
            $id = (int) $existing->id;
        } else {
            if ($date !== now('Asia/Dhaka')->format('Y-m-d')) {
                throw new DomainException('Apply credits on the current business date.');
            }
            $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
                ->sharedLock()->get(['start_date', 'end_date']);
            FiscalPeriod::assertOpen($date, $locks);
            $available = $this->available($source, $from, $note, $date);
            $due = $this->available($target, $to, null, $date);
            if (BigDecimal::min($available, $due)->compareTo($amount) < 0) {
                throw new DomainException('Amount exceeds available credit or invoice balance.');
            }
            $id = (new SalesJournalWriter($this->connection))->insert($journal, now('UTC'));
        }

        return ['application_key' => $key, 'credit_note_key' => $note, 'invoice_key' => $from, 'target_invoice_key' => $to,
            'customer_id' => (string) $source['customer_id'], 'amount_bdt' => $amount, 'journal_entry_id' => (string) $id, 'replayed' => $existing !== null];
    }

    /** @param array{customer_id:int,receivable_account_id:int,receivable_bdt:string,journal_entry_id:int,warehouse_id:int} $invoice */
    public function available(array $invoice, string $invoiceKey, ?string $noteKey, string $date): BigDecimal
    {
        $rows = $this->connection->table('journal_entry_lines as ar')->useWritePdo()
            ->join('journal_entries as j', 'j.id', '=', 'ar.journal_entry_id')
            ->leftJoin('journal_entries as rev', 'rev.reverses_entry_id', '=', 'j.id')
            ->where('ar.customer_id', $invoice['customer_id'])->where('ar.invoice_key', $invoiceKey)
            ->where('j.kind', 'posting')->whereNull('rev.id')
            ->get(['j.id', 'j.source_type', 'j.source_id', 'j.entry_key', 'j.posting_date', 'ar.side', 'ar.account_id', 'ar.amount_bdt']);
        $balance = $note = BigDecimal::of('0.00');
        $found = false;
        foreach ($rows as $row) {
            if ((int) $row->account_id !== $invoice['receivable_account_id'] || $row->posting_date > $date) {
                throw new DomainException('Unreconciled invoice activity.');
            }
            $value = BigDecimal::of($row->amount_bdt);
            if ($row->source_type === 'sales_invoice' && (int) $row->id === $invoice['journal_entry_id']
                && $row->side === 'debit' && $row->source_id === $invoiceKey && $value->compareTo($invoice['receivable_bdt']) === 0) {
                $found = true;
                $balance = $balance->minus($value);
            } elseif (in_array($row->source_type, [CustomerCreditRefund::SOURCE, self::SOURCE], true) && $row->side === 'debit') {
                $balance = $balance->minus($value);
                if ($noteKey !== null && str_starts_with($row->source_id, $noteKey.':')) {
                    $note = $note->minus($value);
                }
            } elseif (in_array($row->source_type, ['customer_receipt', CustomerCreditNote::SOURCE, self::SOURCE], true) && $row->side === 'credit') {
                $balance = $balance->plus($value);
                if ($row->source_type === CustomerCreditNote::SOURCE && $row->entry_key === $noteKey) {
                    $note = $note->plus($value);
                }
            } else {
                throw new DomainException('Unexpected invoice posting.');
            }
        }

        if (! $found) {
            throw new DomainException('Missing original invoice journal.');
        }

        return $noteKey === null ? $balance->negated() : BigDecimal::min($balance, $note);
    }

    /**
     * Net debit increases outstanding on the source, net credit reduces it on the target.
     *
     * @param  list<string>  $keys
     * @return array<string,string>
     */
    public function movements(array $keys, ?string $through = null): array
    {
        return $this->connection->table('journal_entry_lines as transfer')->useWritePdo()
            ->join('journal_entries as application', 'application.id', '=', 'transfer.journal_entry_id')
            ->leftJoin('journal_entries as rev', static function (JoinClause $join) use ($through): void {
                $join->on('rev.reverses_entry_id', '=', 'application.id');
                if ($through !== null) {
                    $join->where('rev.posting_date', '<=', $through);
                }
            })->where('application.source_type', self::SOURCE)->where('application.kind', 'posting')->whereNull('rev.id')
            ->when($through !== null, fn ($query) => $query->where('application.posting_date', '<=', $through))
            ->whereIn('transfer.invoice_key', $keys)->groupBy('transfer.invoice_key')
            ->selectRaw("transfer.invoice_key, SUM(CASE WHEN transfer.side = 'debit' THEN transfer.amount_bdt ELSE -transfer.amount_bdt END) AS movement")
            ->pluck('movement', 'invoice_key')->all();
    }
}
