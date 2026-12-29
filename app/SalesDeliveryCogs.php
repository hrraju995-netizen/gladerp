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

    public function __construct(private Connection $connection, private StockValuationService $valuation) {}

    public function post(SalesDeliveryPostingPlan $plan, string $deliveryKey, int $warehouseId, int $actor, DateTimeInterface $timestamp): SalesDeliveryPostingPlan
    {
        $date = $timestamp->format('Y-m-d');
        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)
            ->sharedLock()->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($date, $locks);

        $method = InventoryCostingMethod::from(config('business.delivery_costing_method'));
        $amount = $this->valuation->deliveryCost($deliveryKey, $warehouseId, $plan->entries, $method);
        $cogs = config('business.coa.cogs');
        $inventory = config('business.coa.inventory_control');
        $accounts = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereIn('code', [$cogs, $inventory])->where('kind', 'ledger')
            ->orderBy('id')->sharedLock()->get(['id', 'code', 'classification'])->keyBy('code');
        if (($accounts[$cogs]->classification ?? null) !== LedgerAccountClass::Expenses->value
            || ($accounts[$inventory]->classification ?? null) !== LedgerAccountClass::Assets->value) {
            throw new DomainException('COGS and inventory control ledgers are required.');
        }

        $journal = PostedJournalEntry::posting(1, (string) Str::uuid(), self::SOURCE, $deliveryKey, $date, $actor, [
            ['account_id' => (int) $accounts[$cogs]->id, 'side' => 'debit', 'amount_bdt' => $amount],
            ['account_id' => (int) $accounts[$inventory]->id, 'side' => 'credit', 'amount_bdt' => $amount],
        ]);
        $entryId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $journal->entryKey,
            'kind' => $journal->kind,
            'source_type' => $journal->sourceType,
            'source_id' => $deliveryKey,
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

        return $plan->withJournal($entryId, $amount);
    }

    public function replay(SalesDeliveryPostingPlan $plan, string $deliveryKey, int $actor): SalesDeliveryPostingPlan
    {
        $entry = $this->connection->table('journal_entries')->useWritePdo()
            ->where('source_type', self::SOURCE)->where('source_id', $deliveryKey)
            ->where('kind', 'posting')->sharedLock()->first(['id', 'posted_by', 'balanced_total_bdt']);
        if ($entry === null) {
            // Deliveries recorded before automatic costing remain stock-only on retry.
            return $plan;
        }
        if ((int) $entry->posted_by !== $actor || $this->connection->table('journal_entries')->useWritePdo()
            ->where('reverses_entry_id', $entry->id)->first(['id']) !== null) {
            throw new DomainException('Delivery COGS requires reconciliation.');
        }

        return $plan->withJournal((int) $entry->id, SupplierPaymentDocument::normalizeAmount($entry->balanced_total_bdt));
    }
}
