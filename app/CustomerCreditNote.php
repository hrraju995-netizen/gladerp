<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Str;

/** The immutable journal is the credit note, keyed by the approved sales return. */
final class CustomerCreditNote
{
    public const SOURCE = 'customer_credit_note';

    public function __construct(private Connection $connection) {}

    /**
     * @param  list<string>  $keys
     * @return array<string,string>
     */
    public function totals(array $keys, ?string $through = null): array
    {
        if ($keys === []) {
            return [];
        }

        return $this->connection->table('journal_entry_lines as cn')->useWritePdo()
            ->join('journal_entries as note', 'note.id', '=', 'cn.journal_entry_id')
            ->leftJoin('journal_entries as reversal', static function (JoinClause $join) use ($through): void {
                $join->on('reversal.reverses_entry_id', '=', 'note.id');
                if ($through !== null) {
                    $join->where('reversal.posting_date', '<=', $through);
                }
            })
            ->where('note.source_type', self::SOURCE)->where('note.kind', 'posting')->whereNull('reversal.id')
            ->when($through !== null, fn ($query) => $query->where('note.posting_date', '<=', $through))
            ->where('cn.side', 'credit')->whereIn('cn.invoice_key', $keys)
            ->groupBy('cn.invoice_key')->selectRaw('cn.invoice_key, SUM(cn.amount_bdt) AS credited')
            ->pluck('credited', 'invoice_key')->all();
    }

    /** @return array{credit_note_key:string,journal_entry_id:string,amount_bdt:string,invoices:array<string,string>}|null */
    public function record(TradeReturnDocument $return, int $actor, DateTimeInterface $now, bool $replay): ?array
    {
        if ($return->orderKind !== TradeOrderKind::Sales || $this->connection->transactionLevel() < 1) {
            throw new DomainException('Credit notes require the sales return transaction.');
        }
        if ($replay) {
            return $this->existing($return, $actor);
        }

        $invoices = $this->connection->table('sales_invoice_postings as p')->useWritePdo()
            ->join('sales_invoice_drafts as d', 'd.invoice_key', '=', 'p.invoice_key')
            ->where('d.delivery_key', $return->fulfilmentKey)
            ->where('d.order_key', $return->orderKey)
            ->orderBy('p.journal_entry_id')->lockForUpdate()->get(['p.*', 'd.unrounded_subtotal_bdt', 'd.delivery_version']);
        if ($invoices->isEmpty()) {
            return null;
        }

        $credited = $this->totals($invoices->pluck('invoice_key')->all());
        $products = array_column($return->lines, 'product_id', 'order_line_key');
        $remaining = [];
        foreach ($return->lines as $line) {
            $remaining[$line['order_line_key']] = BigDecimal::of($line['quantity']);
        }
        $prior = [];
        $rows = $this->connection->table('trade_return_postings as t')->useWritePdo()
            ->join('stock_ledger_entries as s', function ($join): void {
                $join->whereRaw('t.return_key::text = s.source_id');
            })->join('journal_entries as j', 'j.source_id', '=', 's.source_id')
            ->leftJoin('journal_entries as undo', 'undo.reverses_entry_id', '=', 'j.id')->whereNull('undo.id')
            ->where('t.fulfilment_key', $return->fulfilmentKey)->where('t.order_kind', 'sales')
            ->where('s.source_type', 'sales_return')->where('j.source_type', self::SOURCE)->where('j.kind', 'posting')
            ->groupBy('s.source_line')->selectRaw('s.source_line, SUM(s.quantity) AS quantity')->get();
        foreach ($rows as $row) {
            $prior[$row->source_line] = BigDecimal::of($row->quantity);
        }

        $lines = [];
        $credits = [];
        foreach ($invoices as $invoice) {
            if ((int) $invoice->customer_id !== $return->partyId || (int) $invoice->warehouse_id !== $return->warehouseId
                || (int) $invoice->delivery_version !== $return->fulfilmentVersion) {
                throw new DomainException('Invoice scope does not match the return.');
            }
            if ($this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $invoice->journal_entry_id)->exists()) {
                continue;
            }
            $items = $this->connection->table('sales_invoice_draft_lines')->useWritePdo()
                ->where('invoice_key', $invoice->invoice_key)->orderBy('position')->get();
            $before = $added = $gross = BigDecimal::zero();
            foreach ($items as $item) {
                $key = $item->order_line_key;
                if (isset($products[$key]) && (int) $item->product_id !== $products[$key]) {
                    throw new DomainException('Returned product does not match the invoice line.');
                }
                $qty = BigDecimal::of($item->quantity);
                $price = SupplierBillUnitPrice::decimal($item->unit_price_bdt);
                $used = BigDecimal::min($qty, $prior[$key] ?? '0');
                $prior[$key] = ($prior[$key] ?? BigDecimal::zero())->minus($used);
                $take = BigDecimal::min($qty->minus($used), $remaining[$key] ?? '0');
                if ($take->isPositive()) {
                    $remaining[$key] = $remaining[$key]->minus($take);
                }
                $gross = $gross->plus($qty->multipliedBy($price));
                $before = $before->plus($used->multipliedBy($price));
                $added = $added->plus($take->multipliedBy($price));
            }
            if ($added->isZero()) {
                continue;
            }
            if ($invoice->posting_date > $return->returnDate || $gross->compareTo($invoice->unrounded_subtotal_bdt) !== 0) {
                throw new DomainException('Invoice date or goods value does not match the return.');
            }
            $previous = BigDecimal::of($invoice->receivable_bdt)->multipliedBy($before)->dividedBy($gross, 2, RoundingMode::HalfUp);
            if ($previous->compareTo($credited[$invoice->invoice_key] ?? '0.00') !== 0) {
                throw new DomainException('Prior credits do not match returned invoice quantities.');
            }
            $original = $this->connection->table('journal_entry_lines')->useWritePdo()
                ->where('journal_entry_id', $invoice->journal_entry_id)->orderBy('line_number')->sharedLock()->get();
            $part = self::allocate($invoice, $original->all(), $before, $before->plus($added), $gross);
            $credits[$invoice->invoice_key] = $part[0]['amount_bdt'];
            array_push($lines, ...$part);
        }
        foreach ([...array_values($remaining), ...array_values($prior)] as $qty) {
            if (! $qty->isZero()) {
                throw new DomainException('Insufficient active invoiced quantity for the return.');
            }
        }
        $journal = PostedJournalEntry::posting(1, (string) Str::uuid(), self::SOURCE, $return->returnKey, $return->returnDate, $actor, $lines);
        $id = (new SalesJournalWriter($this->connection))->insert($journal, $now);

        return self::present($journal->entryKey, $id, $credits);
    }

    /**
     * Reverse the original invoice components proportionally to returned goods value.
     * Cumulative rounding leaves any balancing paisa on sales revenue.
     *
     * @param  list<object>  $original
     * @return list<array{account_id:int,side:string,amount_bdt:string,customer_id?:int,invoice_key?:string}>
     */
    public static function allocate(object $invoice, array $original, BigDecimal $before, BigDecimal $after, BigDecimal $gross): array
    {
        $ar = $original[0] ?? null;
        if (! $ar || $ar->side !== 'debit' || (int) $ar->account_id !== (int) $invoice->receivable_account_id
            || (int) $ar->customer_id !== (int) $invoice->customer_id || $ar->invoice_key !== $invoice->invoice_key
            || $ar->amount_bdt !== $invoice->receivable_bdt || $before->isNegative() || $after->compareTo($gross) > 0
            || $after->compareTo($before) <= 0) {
            throw new DomainException('Invalid invoice receivable or return allocation.');
        }
        $lines = [];
        $balance = $check = BigDecimal::of('0.00');
        $revenue = false;
        foreach ($original as $index => $line) {
            if ($index !== 0 && (($line->customer_id ?? null) !== null || ($line->supplier_id ?? null) !== null
                || (int) $line->account_id === (int) $invoice->receivable_account_id)) {
                throw new DomainException('Unexpected invoice subledger line.');
            }
            $amount = BigDecimal::of($line->amount_bdt);
            $check = $line->side === 'debit' ? $check->plus($amount) : $check->minus($amount);
            if ($line->side === 'credit' && (int) $line->account_id === (int) $invoice->credit_account_id) {
                $revenue = true;

                continue;
            }
            $share = $amount->multipliedBy($after)->dividedBy($gross, 2, RoundingMode::HalfUp)
                ->minus($amount->multipliedBy($before)->dividedBy($gross, 2, RoundingMode::HalfUp));
            if ($share->isZero() && $index !== 0) {
                continue;
            }
            $balance = $line->side === 'debit' ? $balance->plus($share) : $balance->minus($share);
            $lines[] = ['account_id' => (int) $line->account_id, 'side' => $line->side === 'debit' ? 'credit' : 'debit',
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount((string) $share),
                ...($index === 0 ? ['customer_id' => (int) $invoice->customer_id, 'invoice_key' => $invoice->invoice_key] : [])];
        }
        if (! $revenue || ! $check->isZero() || ! $balance->isPositive()) {
            throw new DomainException('Invoice revenue cannot be reconciled.');
        }
        $lines[] = ['account_id' => (int) $invoice->credit_account_id, 'side' => 'debit', 'amount_bdt' => (string) $balance];

        return $lines;
    }

    private function existing(TradeReturnDocument $return, int $actor): ?array
    {
        $entry = $this->connection->table('journal_entries')->useWritePdo()->where('source_type', self::SOURCE)
            ->where('source_id', $return->returnKey)->where('kind', 'posting')->sharedLock()->first();
        if (! $entry) {
            return null;
        }
        if ((int) $entry->posted_by !== $actor || $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $entry->id)->exists()) {
            throw new DomainException('Credit note requires reconciliation.');
        }
        $credits = $this->connection->table('journal_entry_lines')->useWritePdo()->where('journal_entry_id', $entry->id)
            ->where('customer_id', $return->partyId)->where('side', 'credit')->orderBy('line_number')->pluck('amount_bdt', 'invoice_key')->all();

        return self::present($entry->entry_key, (int) $entry->id, $credits);
    }

    /** @param array<string,string> $credits */
    private static function present(string $key, int $id, array $credits): array
    {
        if ($credits === []) {
            throw new DomainException('Missing credit note allocations.');
        }

        return ['credit_note_key' => $key, 'journal_entry_id' => (string) $id,
            'amount_bdt' => (string) BigDecimal::sum(...array_values($credits))->toScale(2), 'invoices' => $credits];
    }
}
