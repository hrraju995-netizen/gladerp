<?php

declare(strict_types=1);

namespace App;

use DateTimeInterface;
use DomainException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

/** Called under the delivery's existing product, warehouse and document locks. */
final class SalesDeliveryCogs
{
    private const SOURCE = 'sales_delivery_cogs';

    private const RETURN_SOURCE = 'sales_return_cogs';

    public function __construct(private Connection $connection, private StockValuationService $valuation) {}

    public function post(SalesDeliveryPostingPlan $plan, string $deliveryKey, int $warehouseId, int $actor, DateTimeInterface $timestamp): SalesDeliveryPostingPlan
    {
        $date = $timestamp->format('Y-m-d');
        $this->assertOpen($date);
        $method = InventoryCostingMethod::from(config('business.delivery_costing_method'));
        $amount = $this->valuation->deliveryCost($deliveryKey, $warehouseId, $plan->entries, $method);
        [$expense, $asset] = $this->accounts();
        $id = $this->write(self::SOURCE, $deliveryKey, $date, $actor, $timestamp, $expense, $asset, $amount);

        return $plan->withJournal($id, $amount);
    }

    /** @param list<array{order_line_key: string, product_id: int, quantity: string}> $fulfilledLines */
    public function postReturn(TradeReturnPostingPlan $plan, TradeReturnDocument $return, array $fulfilledLines, int $actor, DateTimeInterface $timestamp): TradeReturnPostingPlan
    {
        $this->assertOpen($return->returnDate);
        $original = $this->posting(self::SOURCE, $return->fulfilmentKey);
        if ($original === null || $return->returnDate < $original->posting_date) {
            throw new DomainException('Original delivery COGS journal required.');
        }
        [$expense, $asset] = $this->accounts();
        $lines = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->where('journal_entry_id', $original->id)->orderBy('line_number')->sharedLock()
            ->get(['account_id', 'side', 'amount_bdt']);
        if ($lines->count() !== 2 || (int) $lines[0]->account_id !== $expense || $lines[0]->side !== 'debit'
            || (int) $lines[1]->account_id !== $asset || $lines[1]->side !== 'credit'
            || $lines[0]->amount_bdt !== $original->balanced_total_bdt || $lines[1]->amount_bdt !== $original->balanced_total_bdt) {
            throw new DomainException('Delivery journal accounts or amounts changed.');
        }

        $method = InventoryCostingMethod::from(config('business.delivery_costing_method'));
        $costs = $this->valuation->returnCosts($return, $fulfilledLines, $method, $original->balanced_total_bdt);
        $amount = $costs[$return->returnKey];
        unset($costs[$return->returnKey]);
        foreach ($costs as $key => $cost) {
            if ($this->posting(self::RETURN_SOURCE, $key)?->balanced_total_bdt !== $cost) {
                throw new DomainException('Previous return COGS requires reconciliation.');
            }
        }

        // A separate compensating posting per return supports multiple partial returns.
        $id = $this->write(self::RETURN_SOURCE, $return->returnKey, $return->returnDate, $actor, $timestamp, $asset, $expense, $amount);

        return $plan->withJournal($id, $amount);
    }

    private function assertOpen(string $date): void
    {
        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->sharedLock()->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($date, $locks);
    }

    /** @return array{int, int} */
    private function accounts(): array
    {
        $cogs = config('business.coa.cogs');
        $inventory = config('business.coa.inventory_control');
        $accounts = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('code', [$cogs, $inventory])->where('kind', 'ledger')
            ->orderBy('id')->sharedLock()->get(['id', 'code', 'classification'])->keyBy('code');
        if (($accounts[$cogs]->classification ?? null) !== LedgerAccountClass::Expenses->value
            || ($accounts[$inventory]->classification ?? null) !== LedgerAccountClass::Assets->value) {
            throw new DomainException('COGS and inventory control ledgers are required.');
        }

        return [(int) $accounts[$cogs]->id, (int) $accounts[$inventory]->id];
    }

    private function write(string $source, string $key, string $date, int $actor, DateTimeInterface $timestamp, int $debit, int $credit, string $amount): int
    {
        $journal = PostedJournalEntry::posting(1, (string) Str::uuid(), $source, $key, $date, $actor, [
            ['account_id' => $debit, 'side' => 'debit', 'amount_bdt' => $amount],
            ['account_id' => $credit, 'side' => 'credit', 'amount_bdt' => $amount],
        ]);
        $entryId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $journal->entryKey,
            'kind' => $journal->kind,
            'source_type' => $journal->sourceType,
            'source_id' => $key,
            'posting_date' => $date,
            'balanced_total_bdt' => $journal->balancedTotalBdt,
            'request_hash' => $journal->fingerprint(),
            'posted_by' => $actor,
            'posted_at' => $timestamp->format('Y-m-d H:i:sP'),
        ]);
        $lines = [];
        foreach ($journal->lines as $line) {
            $lines[] = ['journal_entry_id' => $entryId, ...$line];
        }
        if ($entryId < 1 || ! $this->connection->table('journal_entry_lines')->insert($lines)) {
            throw new RuntimeException('COGS journal could not be saved.');
        }

        return $entryId;
    }

    public function replay(SalesDeliveryPostingPlan $plan, string $deliveryKey, int $actor): SalesDeliveryPostingPlan
    {
        return $this->replayPosting($plan, self::SOURCE, $deliveryKey, $actor);
    }

    public function replayReturn(TradeReturnPostingPlan $plan, string $returnKey, int $actor): TradeReturnPostingPlan
    {
        return $this->replayPosting($plan, self::RETURN_SOURCE, $returnKey, $actor);
    }

    private function posting(string $source, string $key): ?object
    {
        $entry = $this->connection->table('journal_entries')->useWritePdo()
            ->where('source_type', $source)->where('source_id', $key)
            ->where('kind', 'posting')->sharedLock()->first(['id', 'posted_by', 'balanced_total_bdt', 'posting_date']);
        if ($entry !== null && $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $entry->id)->first(['id']) !== null) {
            throw new DomainException('Reversed COGS requires reconciliation.');
        }

        return $entry;
    }

    private function replayPosting(SalesDeliveryPostingPlan|TradeReturnPostingPlan $plan, string $source, string $key, int $actor): SalesDeliveryPostingPlan|TradeReturnPostingPlan
    {
        $entry = $this->posting($source, $key);
        if ($entry === null) {
            return $plan;
        }
        if ((int) $entry->posted_by !== $actor) {
            throw new DomainException('COGS actor mismatch.');
        }

        return $plan->withJournal((int) $entry->id, SupplierPaymentDocument::normalizeAmount($entry->balanced_total_bdt));
    }
}
