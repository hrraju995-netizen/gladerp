<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;

/** The invoice posting is locked before reading any settlement or refund balances. */
final class CustomerCreditRefund
{
    public const SOURCE = 'customer_credit_refund';

    public function __construct(private Connection $connection) {}

    /**
     * @param  array{customer_id:int,receivable_account_id:int,receivable_bdt:string,journal_entry_id:int,warehouse_id:int}  $invoice
     * @return array{refund_key:string,credit_note_key:string,invoice_key:string,customer_id:string,journal_entry_id:string,amount_bdt:string,replayed:bool}
     */
    public function post(array $invoice, string $invoiceKey, string $noteKey, string $refundKey, string $method, string $amount, string $date, int $actor): array
    {
        $code = match ($method) {
            'cash' => config('business.coa.cash_in_hand'),
            'bank' => config('business.coa.cash_at_bank'),
            default => throw new DomainException('Invalid refund method.'),
        };
        $cash = $this->connection->table('ledger_accounts')->useWritePdo()
            ->where('code', $code)->where('kind', 'ledger')->sharedLock()->first(['id', 'classification']);
        $ar = $invoice['receivable_account_id'];
        if (! $cash || $cash->classification !== LedgerAccountClass::Assets->value || (int) $cash->id === $ar) {
            throw new DomainException('Refund requires a distinct cash or bank asset ledger.');
        }
        $sourceId = $noteKey.':'.$refundKey;
        $journal = PostedJournalEntry::posting(1, $refundKey, self::SOURCE, $sourceId, $date, $actor, [
            ['account_id' => $ar, 'side' => 'debit', 'amount_bdt' => $amount, 'customer_id' => $invoice['customer_id'], 'invoice_key' => $invoiceKey],
            ['account_id' => (int) $cash->id, 'side' => 'credit', 'amount_bdt' => $amount],
        ]);
        $existing = $this->connection->table('journal_entries')->useWritePdo()
            ->where('entry_key', $refundKey)->sharedLock()->first(['id', 'posted_by', 'request_hash']);
        if ($existing !== null) {
            if ((int) $existing->posted_by !== $actor || ! hash_equals($journal->fingerprint(), $existing->request_hash)
                || $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $existing->id)->first(['id'])) {
                throw new DomainException('Conflicting or reversed refund.');
            }
            $id = (int) $existing->id;
        } else {
            if ($date !== now('Asia/Dhaka')->format('Y-m-d')) {
                throw new DomainException('Record refunds on the current business date.');
            }
            $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
                ->sharedLock()->get(['start_date', 'end_date']);
            FiscalPeriod::assertOpen($date, $locks);
            $available = $this->available($invoice, $invoiceKey, $noteKey, $date);
            if ($available->compareTo($amount) < 0) {
                throw new DomainException('Refund exceeds available customer credit.');
            }
            $id = (new SalesJournalWriter($this->connection))->insert($journal, now('UTC'));
        }

        return ['refund_key' => $refundKey, 'credit_note_key' => $noteKey, 'invoice_key' => $invoiceKey,
            'customer_id' => (string) $invoice['customer_id'], 'journal_entry_id' => (string) $id,
            'amount_bdt' => $amount, 'replayed' => $existing !== null];
    }

    /** @param array{customer_id:int,receivable_account_id:int,receivable_bdt:string,journal_entry_id:int,warehouse_id:int} $invoice */
    private function available(array $invoice, string $invoiceKey, string $noteKey, string $date): BigDecimal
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
            } elseif ($row->source_type === self::SOURCE && $row->side === 'debit') {
                $balance = $balance->minus($value);
                if (str_starts_with($row->source_id, $noteKey.':')) {
                    $note = $note->minus($value);
                }
            } elseif (in_array($row->source_type, ['customer_receipt', CustomerCreditNote::SOURCE], true) && $row->side === 'credit') {
                $balance = $balance->plus($value);
                if ($row->source_type === CustomerCreditNote::SOURCE && $row->entry_key === $noteKey) {
                    $note = $note->plus($value);
                }
            } else {
                throw new DomainException('Unexpected invoice posting.');
            }
        }

        return $found ? BigDecimal::min($balance, $note) : BigDecimal::zero();
    }

    /**
     * @param  list<string>  $keys
     * @return array<string,string>
     */
    public function totals(array $keys, ?string $through = null): array
    {
        return $this->connection->table('journal_entry_lines as rf')->useWritePdo()
            ->join('journal_entries as refund', 'refund.id', '=', 'rf.journal_entry_id')
            ->leftJoin('journal_entries as rev', static function (JoinClause $join) use ($through): void {
                $join->on('rev.reverses_entry_id', '=', 'refund.id');
                if ($through !== null) {
                    $join->where('rev.posting_date', '<=', $through);
                }
            })
            ->where('refund.source_type', self::SOURCE)->where('refund.kind', 'posting')->whereNull('rev.id')
            ->when($through !== null, fn ($query) => $query->where('refund.posting_date', '<=', $through))
            ->where('rf.side', 'debit')->whereIn('rf.invoice_key', $keys)
            ->groupBy('rf.invoice_key')->selectRaw('rf.invoice_key, SUM(rf.amount_bdt) AS refunded')
            ->pluck('refunded', 'invoice_key')->all();
    }
}
