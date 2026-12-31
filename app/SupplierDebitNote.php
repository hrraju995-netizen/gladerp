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

/** One immutable debit note per billed purchase return, in the stock posting transaction. */
final class SupplierDebitNote
{
    public const SOURCE = 'supplier_debit_note';

    public const RECEIPT_ADJUSTMENT = 'supplier_receipt_adjustment';

    public function __construct(private Connection $connection) {}

    /** @param list<string> $keys
     * @return array<string,string>
     */
    public function totals(array $keys, ?string $through = null): array
    {
        return $this->connection->table('journal_entry_lines as dn')->useWritePdo()
            ->join('journal_entries as note', 'note.id', '=', 'dn.journal_entry_id')
            ->leftJoin('journal_entries as undo', static function (JoinClause $join) use ($through): void {
                $join->on('undo.reverses_entry_id', '=', 'note.id');
                if ($through !== null) {
                    $join->where('undo.posting_date', '<=', $through);
                }
            })->whereIn('note.source_type', [self::SOURCE, self::RECEIPT_ADJUSTMENT])->where('note.kind', 'posting')->whereNull('undo.id')
            ->when($through !== null, fn ($q) => $q->where('note.posting_date', '<=', $through))
            ->whereIn('dn.bill_key', $keys)->where('dn.side', 'debit')->groupBy('dn.bill_key')
            ->selectRaw('dn.bill_key, SUM(dn.amount_bdt) AS debited')->pluck('debited', 'bill_key')->all();
    }

    public function record(TradeReturnPostingPlan $plan, TradeReturnDocument $return, int $actor, DateTimeInterface $now): TradeReturnPostingPlan
    {
        if ($return->orderKind !== TradeOrderKind::Purchase || $this->connection->transactionLevel() < 1) {
            throw new DomainException('Purchase return transaction required.');
        }
        $writer = new SalesJournalWriter($this->connection);
        if ($plan->replayed) {
            $row = $this->connection->table('journal_entries as debit')->useWritePdo()
                ->where('source_type', self::SOURCE)->where('source_id', $return->returnKey)->where('kind', 'posting')->sharedLock()->first();
            if (! $row) {
                return $plan;
            }
            if ((int) $row->posted_by !== $actor || $row->posting_date !== $return->returnDate
                || $this->connection->table('journal_entries')->useWritePdo()->where('reverses_entry_id', $row->id)->first(['id'])) {
                throw new DomainException('Invalid debit note replay.');
            }

            return $plan->withDebitNote($writer->original($row), (int) $row->id);
        }

        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $return->returnDate)->where('end_date', '>=', $return->returnDate)
            ->sharedLock()->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($return->returnDate, $locks);
        $bills = $this->connection->table('supplier_bill_postings as bill')->useWritePdo()
            ->join('supplier_bill_draft_receipts as link', 'link.bill_key', '=', 'bill.bill_key')
            ->where('link.receipt_key', $return->fulfilmentKey)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as undo')->whereColumn('undo.reverses_entry_id', 'bill.journal_entry_id'))
            ->orderBy('bill.journal_entry_id')->lockForUpdate()->get(['bill.*']);
        if ($bills->isEmpty()) {
            return $plan;
        }
        $keys = $bills->pluck('bill_key')->all();
        $debited = $this->totals($keys);
        $items = $this->connection->table('supplier_bill_allocation_lines as item')->useWritePdo()
            ->join('supplier_bill_draft_receipts as link', 'link.allocation_key', '=', 'item.allocation_key')
            ->join('supplier_bill_postings as p', 'p.bill_key', '=', 'link.bill_key')
            ->leftJoin('goods_receipt_reversals as cancelled', 'cancelled.receipt_key', '=', 'item.receipt_key')
            ->join('trade_fulfilment_draft_lines as source', static function (JoinClause $join): void {
                $join->on('source.draft_key', '=', 'item.receipt_key')->on('source.order_line_key', '=', 'item.order_line_key');
            })
            ->whereIn('item.receipt_key', $this->connection->table('supplier_bill_draft_receipts')->select('receipt_key')->whereIn('bill_key', $keys))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as undo')->whereColumn('undo.reverses_entry_id', 'p.journal_entry_id'))
            ->orderBy('p.journal_entry_id')->orderBy('item.order_line_key')
            ->get(['p.bill_key', 'cancelled.receipt_key as cancelled_receipt', 'item.receipt_key', 'item.order_line_key', 'item.quantity', 'item.unit_price_bdt', 'source.product_id']);
        $prior = [];
        foreach ($this->connection->table('stock_ledger_entries as returned')->useWritePdo()
            ->join('trade_return_postings as t', fn ($join) => $join->whereRaw('t.return_key::text = returned.source_id'))
            ->join('journal_entries as note', 'note.source_id', '=', 'returned.source_id')
            ->whereIn('t.fulfilment_key', $items->pluck('receipt_key')->unique()->values()->all())
            ->where('returned.source_type', 'purchase_return')->where('note.source_type', self::SOURCE)->where('note.kind', 'posting')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as undo')->whereColumn('undo.reverses_entry_id', 'note.id'))
            ->groupBy('t.fulfilment_key', 'returned.source_line')
            ->selectRaw('t.fulfilment_key, returned.source_line, SUM(returned.quantity) AS quantity')->get() as $row) {
            $prior[$row->fulfilment_key][$row->source_line] = BigDecimal::of($row->quantity);
        }

        $remaining = array_column($return->lines, 'quantity', 'order_line_key');
        $products = array_column($return->lines, 'product_id', 'order_line_key');
        $values = [];
        foreach ($items as $item) {
            $receipt = $item->receipt_key;
            $line = $item->order_line_key;
            $qty = BigDecimal::of($item->quantity);
            $price = SupplierBillUnitPrice::decimal($item->unit_price_bdt);
            $used = BigDecimal::min($qty, $prior[$receipt][$line] ?? '0');
            $prior[$receipt][$line] = ($prior[$receipt][$line] ?? BigDecimal::zero())->minus($used);
            if (isset($item->cancelled_receipt)) {
                $used = $qty;
            }
            $take = BigDecimal::zero();
            if ($receipt === $return->fulfilmentKey && isset($remaining[$line])) {
                if ($products[$line] !== (int) $item->product_id) {
                    throw new DomainException('Returned product differs from the bill.');
                }
                $take = BigDecimal::min($qty->minus($used), $remaining[$line]);
                $remaining[$line] = BigDecimal::of($remaining[$line])->minus($take);
            }
            foreach (['gross' => $qty, 'before' => $used, 'added' => $take] as $name => $quantity) {
                $values[$item->bill_key][$name] = ($values[$item->bill_key][$name] ?? BigDecimal::zero())->plus($quantity->multipliedBy($price));
            }
        }
        foreach ([$remaining, ...array_values($prior)] as $quantities) {
            foreach ($quantities as $amount) {
                if (! BigDecimal::of($amount)->isZero()) {
                    throw new DomainException('Insufficient billed quantity or inconsistent previous returns.');
                }
            }
        }

        $lines = [];
        foreach ($bills as $bill) {
            $value = $values[$bill->bill_key] ?? throw new DomainException('Missing bill allocations.');
            if ($value['added']->isZero()) {
                continue;
            }
            if ((int) $bill->supplier_id !== $return->partyId || (int) $bill->warehouse_id !== $return->warehouseId
                || $bill->posting_date > $return->returnDate || self::share($bill->payable_bdt, $value['before'], $value['gross'])->compareTo($debited[$bill->bill_key] ?? '0') !== 0) {
                throw new DomainException('Supplier bill or previous debit mismatch.');
            }
            $original = $this->connection->table('journal_entry_lines')->useWritePdo()
                ->where('journal_entry_id', $bill->journal_entry_id)->orderBy('line_number')->sharedLock()->get()->all();
            array_push($lines, ...self::allocate($bill, $original, $value['before'], $value['before']->plus($value['added']), $value['gross']));
        }
        $journal = PostedJournalEntry::posting(1, (string) Str::uuid(), self::SOURCE, $return->returnKey, $return->returnDate, $actor, $lines);

        return $plan->withDebitNote($journal, $writer->insert($journal, $now));
    }

    /** The caller holds the bill lock and has excluded other active settlements. */
    public function receiptAdjustment(object $bill, PostedJournalEntry $original, string $receipt, string $date, int $actor): PostedJournalEntry
    {
        $rows = $this->connection->table('supplier_bill_draft_receipts as part')->useWritePdo()
            ->join('supplier_bill_payables as payable', 'payable.bill_key', '=', 'part.bill_key')
            ->leftJoin('supplier_bill_allocation_lines as item', static function (JoinClause $join): void {
                $join->on('item.allocation_key', '=', 'part.allocation_key')->on('item.receipt_key', '=', 'part.receipt_key');
            })
            ->leftJoin('goods_receipt_reversals as cancelled', 'cancelled.receipt_key', '=', 'part.receipt_key')
            ->where('part.bill_key', $bill->bill_key)
            ->groupBy('part.receipt_key', 'cancelled.receipt_key', 'payable.goods_subtotal_bdt')
            ->selectRaw('part.receipt_key, cancelled.receipt_key AS cancelled_receipt, payable.goods_subtotal_bdt,
                CASE WHEN COUNT(*) = COUNT(item.unit_price_bdt) THEN SUM(item.quantity * item.unit_price_bdt) END AS gross')
            ->get();
        $gross = $before = $selected = BigDecimal::zero();
        foreach ($rows as $row) {
            if ($row->gross === null || ! BigDecimal::of($row->gross)->isPositive()) {
                throw new DomainException('Incomplete receipt pricing.');
            }
            $gross = $gross->plus($row->gross);
            if ($row->cancelled_receipt !== null) {
                $before = $before->plus($row->gross);
            } elseif ($row->receipt_key === $receipt) {
                $selected = $selected->plus($row->gross);
            }
        }
        if ($rows->count() < 2 || ! $selected->isPositive()
            || $gross->toScale(2, RoundingMode::HalfUp)->compareTo($rows->first()->goods_subtotal_bdt) !== 0
            || self::share($bill->payable_bdt, $before, $gross)->compareTo($this->totals([$bill->bill_key])[$bill->bill_key] ?? '0') !== 0) {
            throw new DomainException('Shared bill allocations do not reconcile.');
        }
        $lines = self::allocate($bill, array_map(static fn (array $line): object => (object) $line, $original->lines), $before, $before->plus($selected), $gross);

        return PostedJournalEntry::posting(1, (string) Str::uuid(), self::RECEIPT_ADJUSTMENT, $bill->bill_key.':'.$receipt, $date, $actor, $lines);
    }

    private static function share(string $amount, BigDecimal $quantity, BigDecimal $gross): BigDecimal
    {
        return BigDecimal::of($amount)->multipliedBy($quantity)->dividedBy($gross, 2, RoundingMode::HalfUp);
    }

    /** @param list<object> $original
     * @return list<array<string,mixed>>
     */
    public static function allocate(object $bill, array $original, BigDecimal $before, BigDecimal $after, BigDecimal $gross): array
    {
        $inventory = array_shift($original);
        $payable = array_pop($original);
        if (! $inventory || ! $payable || $inventory->side !== 'debit' || (int) $inventory->account_id !== (int) $bill->debit_account_id
            || $payable->side !== 'credit' || (int) $payable->account_id !== (int) $bill->payable_account_id
            || (int) $payable->supplier_id !== (int) $bill->supplier_id || $payable->bill_key !== $bill->bill_key
            || $payable->amount_bdt !== $bill->payable_bdt || $before->isNegative() || $after->compareTo($gross) > 0 || $after->compareTo($before) <= 0) {
            throw new DomainException('Invalid supplier bill allocation.');
        }
        $lines = [];
        $net = BigDecimal::of('0.00');
        $check = BigDecimal::of($inventory->amount_bdt);
        foreach ([$payable, ...$original] as $index => $line) {
            if ($index && (isset($line->supplier_id) || isset($line->customer_id) || (int) $line->account_id === (int) $bill->payable_account_id)) {
                throw new DomainException('Invalid supplier charge account.');
            }
            $share = self::share($line->amount_bdt, $after, $gross)->minus(self::share($line->amount_bdt, $before, $gross));
            $check = $line->side === 'debit' ? $check->plus($line->amount_bdt) : $check->minus($line->amount_bdt);
            if ($index && $share->isZero()) {
                continue;
            }
            $net = $line->side === 'credit' ? $net->plus($share) : $net->minus($share);
            $lines[] = ['account_id' => (int) $line->account_id, 'side' => $line->side === 'credit' ? 'debit' : 'credit',
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount((string) $share),
                ...($index === 0 ? ['supplier_id' => (int) $bill->supplier_id, 'bill_key' => $bill->bill_key] : [])];
        }
        if (! $check->isZero() || ! $net->isPositive()) {
            throw new DomainException('Unbalanced supplier bill.');
        }
        $lines[] = ['account_id' => (int) $inventory->account_id, 'side' => 'credit', 'amount_bdt' => (string) $net];

        return $lines;
    }
}
