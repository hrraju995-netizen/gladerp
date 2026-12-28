<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\LedgerAccountClass;
use App\Models\AccountState;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

/**
 * Controlled Artisan command to idempotently bootstrap the standard Bangladeshi BDT
 * Chart of Accounts structure for Shade ERP without overwriting existing accounts.
 */
final class BootstrapChartOfAccountsCommand extends Command
{
    protected $signature = 'shade:coa:bootstrap {actor_id : Numeric active administrator user ID}';

    protected $description = 'Idempotently bootstrap the default Shade ERP Chart of Accounts hierarchy.';

    /**
     * @var list<array{code: string, name: string, classification: LedgerAccountClass, parent: string}>
     */
    private const STANDARD_ACCOUNTS = [
        ['code' => '1110', 'name' => 'Cash in Hand', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '1120', 'name' => 'Cash at Bank', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '1130', 'name' => 'Accounts Receivable', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '1210', 'name' => 'Inventory Control', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '1410', 'name' => 'Input VAT Recoverable', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '1420', 'name' => 'Advance AIT Receivable', 'classification' => LedgerAccountClass::Assets, 'parent' => '1000'],
        ['code' => '2100', 'name' => 'Accounts Payable', 'classification' => LedgerAccountClass::Liabilities, 'parent' => '2000'],
        ['code' => '2210', 'name' => 'Withheld AIT Payable', 'classification' => LedgerAccountClass::Liabilities, 'parent' => '2000'],
        ['code' => '2310', 'name' => 'Output VAT Payable', 'classification' => LedgerAccountClass::Liabilities, 'parent' => '2000'],
        ['code' => '2320', 'name' => 'AIT Collected Payable', 'classification' => LedgerAccountClass::Liabilities, 'parent' => '2000'],
        ['code' => '3100', 'name' => 'Owners Equity', 'classification' => LedgerAccountClass::Equity, 'parent' => '3000'],
        ['code' => '3200', 'name' => 'Retained Earnings', 'classification' => LedgerAccountClass::Equity, 'parent' => '3000'],
        ['code' => '4100', 'name' => 'Sales Revenue', 'classification' => LedgerAccountClass::Income, 'parent' => '4000'],
        ['code' => '4150', 'name' => 'Delivery Freight Recovery', 'classification' => LedgerAccountClass::Income, 'parent' => '4000'],
        ['code' => '4160', 'name' => 'Other Sales Charges', 'classification' => LedgerAccountClass::Income, 'parent' => '4000'],
        ['code' => '4210', 'name' => 'Purchase Discounts Earned', 'classification' => LedgerAccountClass::Income, 'parent' => '4000'],
        ['code' => '5100', 'name' => 'Cost of Goods Sold', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
        ['code' => '5150', 'name' => 'Sales Discounts Allowed', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
        ['code' => '5205', 'name' => 'Inbound & Delivery Freight Expense', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
        ['code' => '5210', 'name' => 'Other Operating & Purchase Charges', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
        ['code' => '5220', 'name' => 'AIT Surcharge Expense', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
        ['code' => '5300', 'name' => 'Inventory Adjustment & Damage Loss', 'classification' => LedgerAccountClass::Expenses, 'parent' => '5000'],
    ];

    public function handle(Connection $connection): int
    {
        $actorRaw = $this->argument('actor_id');
        $actorId = filter_var($actorRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($actorId)) {
            $this->error('Argument actor_id must be a positive integer.');

            return self::FAILURE;
        }

        try {
            $created = $connection->transaction(function () use ($connection, $actorId): int {
                $actor = $connection->table('users')->useWritePdo()
                    ->where('id', $actorId)
                    ->where('account_state', AccountState::Active->value)
                    ->first(['id']);
                if ($actor === null) {
                    throw new RuntimeException('Active actor account not found.');
                }

                $now = now('UTC');
                $existingByCode = [];
                foreach ($connection->table('ledger_accounts')->useWritePdo()->get(['id', 'code']) as $row) {
                    $existingByCode[strtolower((string) $row->code)] = (int) $row->id;
                }

                $count = 0;
                $groups = [
                    '1000' => ['name' => 'Assets', 'classification' => LedgerAccountClass::Assets],
                    '2000' => ['name' => 'Liabilities', 'classification' => LedgerAccountClass::Liabilities],
                    '3000' => ['name' => 'Equity', 'classification' => LedgerAccountClass::Equity],
                    '4000' => ['name' => 'Income', 'classification' => LedgerAccountClass::Income],
                    '5000' => ['name' => 'Expenses', 'classification' => LedgerAccountClass::Expenses],
                ];

                foreach ($groups as $code => $meta) {
                    if (! isset($existingByCode[$code])) {
                        $existingByCode[$code] = $connection->table('ledger_accounts')->insertGetId([
                            'classification' => $meta['classification']->value,
                            'parent_id' => null,
                            'parent_kind' => 'group',
                            'kind' => 'group',
                            'code' => $code,
                            'name' => $meta['name'],
                            'created_by' => $actorId,
                            'created_at' => $now,
                        ]);
                        $count++;
                    }
                }

                foreach (self::STANDARD_ACCOUNTS as $account) {
                    $key = strtolower($account['code']);
                    if (isset($existingByCode[$key])) {
                        continue;
                    }
                    $parentId = $existingByCode[$account['parent']] ?? null;
                    if (! is_int($parentId) || $parentId < 1) {
                        throw new RuntimeException("Missing group parent {$account['parent']}.");
                    }
                    $existingByCode[$key] = $connection->table('ledger_accounts')->insertGetId([
                        'classification' => $account['classification']->value,
                        'parent_id' => $parentId,
                        'parent_kind' => 'group',
                        'kind' => 'ledger',
                        'code' => $account['code'],
                        'name' => $account['name'],
                        'created_by' => $actorId,
                        'created_at' => $now,
                    ]);
                    $count++;
                }

                return $count;
            }, 1);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Chart of Accounts bootstrap complete (created={$created}).");

        return self::SUCCESS;
    }
}
