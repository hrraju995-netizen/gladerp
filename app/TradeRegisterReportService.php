<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Unrouted warehouse-scoped Purchase Register & Sales Register report and CSV export
 * service. Viewing and exporting enforce separate explicit permissions.
 */
final class TradeRegisterReportService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function purchaseRegister(
        Request $request,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        ?int $supplierId = null,
    ): array {
        return $this->loadRegister(
            $request,
            TradeOrderKind::Purchase,
            'purchase.reports.view',
            $warehouseId,
            $fromDate,
            $toDate,
            $supplierId,
        );
    }

    /**
     * @return array{filename: string, csv: string}
     */
    public function exportPurchaseRegisterCsv(
        Request $request,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        ?int $supplierId = null,
    ): array {
        $report = $this->loadRegister(
            $request,
            TradeOrderKind::Purchase,
            'purchase.reports.export',
            $warehouseId,
            $fromDate,
            $toDate,
            $supplierId,
        );

        return $this->formatCsvExport('purchase', $report);
    }

    /**
     * @return array<string, mixed>
     */
    public function salesRegister(
        Request $request,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        ?int $customerId = null,
    ): array {
        return $this->loadRegister(
            $request,
            TradeOrderKind::Sales,
            'sales.reports.view',
            $warehouseId,
            $fromDate,
            $toDate,
            $customerId,
        );
    }

    /**
     * @return array{filename: string, csv: string}
     */
    public function exportSalesRegisterCsv(
        Request $request,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        ?int $customerId = null,
    ): array {
        $report = $this->loadRegister(
            $request,
            TradeOrderKind::Sales,
            'sales.reports.export',
            $warehouseId,
            $fromDate,
            $toDate,
            $customerId,
        );

        return $this->formatCsvExport('sales', $report);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadRegister(
        Request $request,
        TradeOrderKind $kind,
        string $ability,
        int $warehouseId,
        string $fromDate,
        string $toDate,
        ?int $partyId,
    ): array {
        if ($warehouseId < 1 || ($partyId !== null && $partyId < 1)) {
            throw new DomainException('Invalid warehouse or party identity.');
        }
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Register start date cannot follow end date.');
        }

        $isPurchase = $kind === TradeOrderKind::Purchase;
        $docTable = $isPurchase ? 'supplier_bill_postings' : 'sales_invoice_postings';
        $settlementTable = $isPurchase ? 'supplier_payment_postings' : 'customer_receipt_postings';
        $partyTable = $isPurchase ? 'suppliers' : 'customers';
        $docKeyCol = $isPurchase ? 'bill_key' : 'invoice_key';
        $partyCol = $isPurchase ? 'supplier_id' : 'customer_id';
        $amountCol = $isPurchase ? 'payable_bdt' : 'receivable_bdt';
        $settlementKeyCol = $isPurchase ? 'payment_key' : 'receipt_key';

        return $this->inTransaction(
            $request,
            $ability,
            'Trade register report could not be verified.',
            function (int $actor) use (
                $kind,
                $warehouseId,
                $from,
                $to,
                $partyId,
                $docTable,
                $settlementTable,
                $partyTable,
                $docKeyCol,
                $partyCol,
                $amountCol,
                $settlementKeyCol,
            ): array {
                $assignment = $this->connection->table('warehouse_assignments')->useWritePdo()
                    ->where('user_id', $actor)->where('warehouse_id', $warehouseId)->sharedLock()->first(['warehouse_id']);
                $warehouse = $this->connection->table('warehouses')->useWritePdo()
                    ->where('id', $warehouseId)->first(['id', 'code', 'name']);
                if ($assignment === null || $warehouse === null) {
                    throw new DomainException('Warehouse access denied.');
                }

                $postedDocs = $this->connection->table($docTable)->useWritePdo()
                    ->where('warehouse_id', $warehouseId)
                    ->where('posting_date', '>=', $from)
                    ->where('posting_date', '<=', $to)
                    ->when($partyId !== null, fn ($query) => $query->where($partyCol, $partyId))
                    ->orderBy('posting_date')
                    ->orderBy('journal_entry_id')
                    ->get([$docKeyCol, $partyCol, 'warehouse_id', 'journal_entry_id', $amountCol, 'posting_date']);

                $docKeys = [];
                $partyIds = [];
                $journalIds = [];
                foreach ($postedDocs as $doc) {
                    $docKeys[] = $doc->{$docKeyCol};
                    $partyIds[$this->identity($doc->{$partyCol})] = true;
                    $journalIds[] = $this->identity($doc->journal_entry_id);
                }

                if ($kind === TradeOrderKind::Purchase && $docKeys !== []) {
                    $debits = (new SupplierDebitNote($this->connection))->totals($docKeys, $to);
                    $supplierCredit = new SupplierCredit($this->connection);
                    $refunds = $supplierCredit->refunds($docKeys, $to);
                    $movements = $supplierCredit->movements($docKeys, $to);
                    foreach ($postedDocs as $doc) {
                        $doc->debited_bdt = $debits[$doc->bill_key] ?? '0.00';
                        $doc->credit_movement_bdt = $movements[$doc->bill_key] ?? '0.00';
                        $doc->refunded_bdt = $refunds[$doc->bill_key] ?? '0.00';
                    }
                }
                if ($kind === TradeOrderKind::Sales && $docKeys !== []) {
                    $credits = (new CustomerCreditNote($this->connection))->totals($docKeys, $to);
                    $movements = (new CustomerCreditApplication($this->connection))->movements($docKeys, $to);
                    $refunds = (new CustomerCreditRefund($this->connection))->totals($docKeys, $to);
                    foreach ($postedDocs as $doc) {
                        $doc->credit_movement_bdt = $movements[$doc->invoice_key] ?? '0.00';
                        $doc->refunded_bdt = $refunds[$doc->invoice_key] ?? '0.00';
                        $doc->credited_bdt = $credits[$doc->invoice_key] ?? '0.00';
                    }
                }

                $postedSettlements = $docKeys === []
                    ? collect()
                    : $this->connection->table($settlementTable)->useWritePdo()
                        ->where('warehouse_id', $warehouseId)
                        ->whereIn($docKeyCol, $docKeys)
                        ->where('posting_date', '<=', $to)
                        ->orderBy('posting_date')
                        ->orderBy('journal_entry_id')
                        ->get([
                            $settlementKeyCol,
                            $docKeyCol,
                            $partyCol,
                            'warehouse_id',
                            'journal_entry_id',
                            'amount_bdt',
                            'posting_date',
                        ]);

                foreach ($postedSettlements as $settlement) {
                    $journalIds[] = $this->identity($settlement->journal_entry_id);
                }

                $reversedJournalIds = $journalIds === []
                    ? []
                    : $this->connection->table('journal_entries')->useWritePdo()
                        ->whereIn('reverses_entry_id', array_values(array_unique($journalIds)))
                        ->when($kind === TradeOrderKind::Purchase, fn ($query) => $query->where('posting_date', '<=', $to))
                        ->pluck('reverses_entry_id')
                        ->map(fn (mixed $id): int => $this->identity($id))
                        ->all();

                $partiesById = [];
                if ($partyIds !== []) {
                    foreach ($this->connection->table($partyTable)->useWritePdo()
                        ->whereIn('id', array_keys($partyIds))
                        ->get(['id', 'code', 'name']) as $row) {
                        $partiesById[$this->identity($row->id)] = [
                            'code' => $row->code,
                            'name' => $row->name,
                        ];
                    }
                }

                $report = $kind === TradeOrderKind::Purchase
                    ? TradeRegisterReport::purchaseRegister(
                        $warehouseId,
                        $from,
                        $to,
                        $partiesById,
                        $postedDocs,
                        $postedSettlements,
                        $reversedJournalIds,
                        $partyId,
                    )
                    : TradeRegisterReport::salesRegister(
                        $warehouseId,
                        $from,
                        $to,
                        $partiesById,
                        $postedDocs,
                        $postedSettlements,
                        $reversedJournalIds,
                        $partyId,
                    );

                return [
                    'warehouse' => $warehouse,
                    ...$report,
                ];
            },
        );
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{filename: string, csv: string}
     */
    private function formatCsvExport(string $kind, array $report): array
    {
        $headers = [
            'Document Key',
            'Posting Date',
            'Journal Entry ID',
            $kind === 'purchase' ? 'Supplier Code' : 'Customer Code',
            $kind === 'purchase' ? 'Supplier Name' : 'Customer Name',
            'Posted Amount (BDT)',
            ...($kind === 'sales' ? ['Credit Notes (BDT)', 'Refunds (BDT)', 'Credit transfer (out + / in - BDT)'] : ['Debit Notes (BDT)', 'Refunds received (BDT)', 'Credit transfer (out + / in - BDT)']),
            'Effective Amount (BDT)',
            'Settled (BDT)',
            'Outstanding (BDT)',
            'Status',
        ];

        $rows = [];
        foreach ($report['documents'] as $doc) {
            $rows[] = [
                $doc['document_key'],
                $doc['posting_date'],
                $doc['journal_entry_id'],
                $doc['party_code'],
                $doc['party_name'],
                $doc['posted_amount_bdt'],
                ...($kind === 'sales' ? [$doc['credited_bdt'], $doc['refunded_bdt'], $doc['credit_movement_bdt']] : [$doc['debited_bdt'], $doc['refunded_bdt'], $doc['credit_movement_bdt']]),
                $doc['effective_amount_bdt'],
                $doc['settled_bdt'],
                $doc['outstanding_bdt'],
                $doc['status'],
            ];
        }

        $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $report['warehouse']->code) ?: 'warehouse';
        $filename = sprintf(
            '%s-register-%s-%s-to-%s.csv',
            $kind,
            $safeCode,
            $report['from_date'],
            $report['to_date'],
        );

        return [
            'filename' => $filename,
            'csv' => TradeRegisterReport::toSafeCsv($headers, $rows),
        ];
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(Request $request, string $ability, string $failureMessage, Closure $operation): mixed
    {
        $actor = $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Trade register report requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Trade register report requires READ COMMITTED isolation.');
                }
                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Trade register access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (! $user instanceof User || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()) {
            throw new DomainException('Authenticated trade register actor required.');
        }
        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);
        if (($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)) {
            throw new DomainException('Trade register requires current MFA verification.');
        }

        return $actor;
    }

    private function identity(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            throw new DomainException('Invalid trade register record identity.');
        }

        return $id;
    }
}
