<?php

declare(strict_types=1);

namespace App;

use App\Models\AccountState;
use DomainException;
use Illuminate\Database\Connection;

/**
 * Concrete COA mapping policy for itemized Supplier Bills & Sales Invoices with
 * Discounts, VAT, signed AIT (+/-), Freight, and Other Charges.
 */
final class DatabaseCommercialChargePostingPolicy implements CommercialChargePostingAuthorization
{
    /** @var array<string, string> */
    private array $coaCodes;

    /**
     * @param  array<string, string>  $coaCodes
     */
    public function __construct(array $coaCodes = [])
    {
        $this->coaCodes = [
            'accounts_receivable' => '1130',
            'inventory_control' => '1210',
            'input_vat' => '1410',
            'advance_ait_receivable' => '1420',
            'accounts_payable' => '2100',
            'withheld_ait_payable' => '2210',
            'output_vat_payable' => '2310',
            'output_ait_payable' => '2320',
            'sales_revenue' => '4100',
            'freight_recovery' => '4150',
            'other_sales_charges' => '4160',
            'purchase_discount' => '4210',
            'sales_discount' => '5150',
            'freight_expense' => '5205',
            'other_purchase_charges' => '5210',
            'ait_surcharge_expense' => '5220',
            ...$coaCodes,
        ];
    }

    /**
     * @return array<string, int>
     */
    public function resolveItemizedSupplierBillAccounts(
        Connection $connection,
        string $billKey,
        CommercialChargeBreakdown $breakdown,
        int $actorId,
        string $postingDate,
    ): array {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);

        $accounts = [
            'debit_account_id' => $this->resolveByCode($connection, $this->coaCodes['inventory_control'], LedgerAccountClass::Assets),
            'payable_account_id' => $this->resolveByCode($connection, $this->coaCodes['accounts_payable'], LedgerAccountClass::Liabilities),
        ];

        if ($breakdown->discountBdt !== '0.00') {
            $discountId = $this->tryResolveByCode($connection, $this->coaCodes['purchase_discount'], LedgerAccountClass::Income);
            if ($discountId !== null) {
                $accounts['discount_account_id'] = $discountId;
            }
        }
        if ($breakdown->vatTaxBdt !== '0.00') {
            $accounts['vat_tax_account_id'] = $this->resolveByCode($connection, $this->coaCodes['input_vat'], LedgerAccountClass::Assets);
        }
        if ($breakdown->freightTreatment === 'expense_or_income') {
            $accounts['freight_account_id'] = $this->resolveByCode($connection, $this->coaCodes['freight_expense'], LedgerAccountClass::Expenses);
        }
        if ($breakdown->otherChargesBdt !== '0.00') {
            $accounts['other_charges_account_id'] = $this->resolveByCode($connection, $this->coaCodes['other_purchase_charges'], LedgerAccountClass::Expenses);
        }
        if ($breakdown->aitSign === 'add') {
            $accounts['ait_account_id'] = $this->resolveByCode($connection, $this->coaCodes['ait_surcharge_expense'], LedgerAccountClass::Expenses);
        } elseif ($breakdown->aitSign === 'deduct') {
            $accounts['ait_account_id'] = $this->resolveByCode($connection, $this->coaCodes['withheld_ait_payable'], LedgerAccountClass::Liabilities);
        }

        return $accounts;
    }

    /**
     * @return array<string, int>
     */
    public function resolveItemizedSalesInvoiceAccounts(
        Connection $connection,
        string $invoiceKey,
        CommercialChargeBreakdown $breakdown,
        int $actorId,
        string $postingDate,
    ): array {
        $this->assertActiveActorAndOpenPeriod($connection, $actorId, $postingDate);

        $accounts = [
            'receivable_account_id' => $this->resolveByCode($connection, $this->coaCodes['accounts_receivable'], LedgerAccountClass::Assets),
            'credit_account_id' => $this->resolveByCode($connection, $this->coaCodes['sales_revenue'], LedgerAccountClass::Income),
        ];

        if ($breakdown->discountBdt !== '0.00') {
            $discountId = $this->tryResolveByCode($connection, $this->coaCodes['sales_discount']);
            if ($discountId !== null) {
                $accounts['discount_account_id'] = $discountId;
            }
        }
        if ($breakdown->vatTaxBdt !== '0.00') {
            $accounts['vat_tax_account_id'] = $this->resolveByCode($connection, $this->coaCodes['output_vat_payable'], LedgerAccountClass::Liabilities);
        }
        if ($breakdown->freightTreatment === 'expense_or_income') {
            $accounts['freight_account_id'] = $this->resolveByCode($connection, $this->coaCodes['freight_recovery'], LedgerAccountClass::Income);
        }
        if ($breakdown->otherChargesBdt !== '0.00') {
            $accounts['other_charges_account_id'] = $this->resolveByCode($connection, $this->coaCodes['other_sales_charges'], LedgerAccountClass::Income);
        }
        if ($breakdown->aitSign === 'add') {
            $accounts['ait_account_id'] = $this->resolveByCode($connection, $this->coaCodes['output_ait_payable'], LedgerAccountClass::Liabilities);
        } elseif ($breakdown->aitSign === 'deduct') {
            $accounts['ait_account_id'] = $this->resolveByCode($connection, $this->coaCodes['advance_ait_receivable'], LedgerAccountClass::Assets);
        }

        return $accounts;
    }

    private function assertActiveActorAndOpenPeriod(Connection $connection, int $actorId, string $postingDate): void
    {
        if ($actorId < 1) {
            throw new DomainException('Commercial posting actor identity is invalid.');
        }
        $normalizedDate = SupplierPaymentDocument::validateCalendarDate($postingDate);

        $actorActive = $connection->table('users')->useWritePdo()
            ->where('id', $actorId)
            ->where('account_state', AccountState::Active->value)
            ->exists();
        if (! $actorActive) {
            throw new DomainException('Commercial posting actor account is not active.');
        }

        $locks = $connection->table('fiscal_period_locks')->useWritePdo()
            ->where('start_date', '<=', $normalizedDate)
            ->where('end_date', '>=', $normalizedDate)
            ->get(['start_date', 'end_date']);
        FiscalPeriod::assertOpen($normalizedDate, $locks);
    }

    private function resolveByCode(Connection $connection, string $code, LedgerAccountClass $expectedClass): int
    {
        $row = $connection->table('ledger_accounts')->useWritePdo()
            ->where('code', $code)
            ->where('kind', 'ledger')
            ->first(['id', 'classification']);
        if ($row === null || $row->classification !== $expectedClass->value) {
            throw new DomainException("Required Chart of Accounts code {$code} ({$expectedClass->value}) is missing or mismatched.");
        }

        $id = filter_var($row->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($id)) {
            throw new DomainException("Invalid ledger account identity for code {$code}.");
        }

        return $id;
    }

    private function tryResolveByCode(Connection $connection, string $code, ?LedgerAccountClass $expectedClass = null): ?int
    {
        $row = $connection->table('ledger_accounts')->useWritePdo()
            ->where('code', $code)
            ->where('kind', 'ledger')
            ->when($expectedClass !== null, fn ($query) => $query->where('classification', $expectedClass->value))
            ->first(['id']);
        if ($row === null) {
            return null;
        }

        $id = filter_var($row->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($id) ? $id : null;
    }
}
