<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DomainException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Validates, previews, exports, and transactionally imports full ERP customer profiles
 * and opening receivable/advance balances (.xlsx / .xls / .csv / .tsv).
 */
final class CustomerExcelImportService
{
    public const MAX_IMPORT_ROWS = 5000;

    /** @var list<string> */
    public const ERP_FIELDS = [
        'code',
        'name',
        'company_name',
        'contact_person',
        'phone',
        'alt_phone',
        'email',
        'customer_group',
        'tax_id',
        'district',
        'area',
        'address',
        'shipping_address',
        'credit_limit_bdt',
        'credit_days',
        'salesperson',
        'opening_due_bdt',
        'opening_advance_bdt',
        'opening_date',
        'is_active',
        'notes',
    ];

    /** @var list<string> */
    private const CUSTOMER_COLUMNS = [
        'id',
        'code',
        'name',
        'company_name',
        'contact_person',
        'phone',
        'alt_phone',
        'email',
        'customer_group',
        'tax_id',
        'district',
        'area',
        'address',
        'shipping_address',
        'credit_limit_bdt',
        'credit_days',
        'salesperson',
        'opening_advance_bdt',
        'is_active',
        'notes',
        'version',
    ];

    private const ALLOWED_OFFSET_ACCOUNTS = ['3100', '3200'];

    public function __construct(
        private Connection $connection,
        private Gate $gate,
    ) {}

    public function sampleCsv(): string
    {
        return "\xEF\xBB\xBF".TradeRegisterReport::toSafeCsv($this->sampleHeaders(), $this->sampleRows());
    }

    public function sampleXlsx(): string
    {
        return SpreadsheetReader::writeXlsx($this->sampleHeaders(), $this->sampleRows());
    }

    /**
     * Export all existing customers with full ERP profile fields and live GL receivable balance.
     *
     * @return array{content: string, mime: string, filename: string}
     */
    public function exportCustomers(string $format = 'csv'): array
    {
        $this->gate->authorize('catalog.customers.view');

        $customers = $this->connection->table('customers')->useWritePdo()
            ->orderBy('id')
            ->get(self::CUSTOMER_COLUMNS);

        $receivableByCustomer = [];
        $openingDatesByCustomer = [];
        $balanceRows = $this->connection->table('journal_entry_lines as jel')->useWritePdo()
            ->join('ledger_accounts as la', 'la.id', '=', 'jel.account_id')
            ->where('la.classification', 'assets')
            ->whereNotNull('jel.customer_id')
            ->groupBy('jel.customer_id')
            ->selectRaw("jel.customer_id, SUM(CASE WHEN jel.side = 'debit' THEN jel.amount_bdt ELSE -jel.amount_bdt END)::numeric(18,2)::text AS balance_bdt")
            ->get();

        foreach ($balanceRows as $row) {
            $receivableByCustomer[(int) $row->customer_id] = $this->formatDecimal((string) $row->balance_bdt) ?? '0.00';
        }

        $openingDateRows = $this->connection->table('journal_entries as je')->useWritePdo()
            ->join('journal_entry_lines as jel', 'jel.journal_entry_id', '=', 'je.id')
            ->where('je.source_type', 'customer_opening_balance')
            ->where('je.kind', 'posting')
            ->whereNotNull('jel.customer_id')
            ->groupBy('jel.customer_id')
            ->selectRaw('jel.customer_id, MAX(je.posting_date) AS opening_date')
            ->get();

        foreach ($openingDateRows as $row) {
            $openingDatesByCustomer[(int) $row->customer_id] = (string) $row->opening_date;
        }

        $headers = [...$this->sampleHeaders(), 'current_receivable_bdt'];
        $rows = [];
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            $liveReceivable = $receivableByCustomer[$id] ?? '0.00';
            $rows[] = [
                (string) $customer->code,
                (string) $customer->name,
                (string) ($customer->company_name ?? ''),
                (string) ($customer->contact_person ?? ''),
                (string) ($customer->phone ?? ''),
                (string) ($customer->alt_phone ?? ''),
                (string) ($customer->email ?? ''),
                (string) ($customer->customer_group ?? ''),
                (string) ($customer->tax_id ?? ''),
                (string) ($customer->district ?? ''),
                (string) ($customer->area ?? ''),
                (string) ($customer->address ?? ''),
                (string) ($customer->shipping_address ?? ''),
                $customer->credit_limit_bdt !== null ? ($this->formatDecimal((string) $customer->credit_limit_bdt) ?? '') : '',
                $customer->credit_days !== null ? (string) $customer->credit_days : '',
                (string) ($customer->salesperson ?? ''),
                $liveReceivable,
                $this->formatDecimal((string) ($customer->opening_advance_bdt ?? '0.00')) ?? '0.00',
                $openingDatesByCustomer[$id] ?? '',
                (bool) $customer->is_active ? 'active' : 'inactive',
                (string) ($customer->notes ?? ''),
                $liveReceivable,
            ];
        }

        $stamp = now('Asia/Dhaka')->format('Y-m-d');
        if (strtolower($format) === 'xlsx') {
            return [
                'content' => SpreadsheetReader::writeXlsx($headers, $rows),
                'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'filename' => "glad-erp-customers-{$stamp}.xlsx",
            ];
        }

        return [
            'content' => "\xEF\xBB\xBF".TradeRegisterReport::toSafeCsv($headers, $rows),
            'mime' => 'text/csv; charset=UTF-8',
            'filename' => "glad-erp-customers-{$stamp}.csv",
        ];
    }

    /**
     * @param  array<string, int|string|null>  $mappingOverrides
     * @return array<string, mixed>
     */
    public function preview(
        string $filePath,
        string $extension,
        array $mappingOverrides,
        string $defaultOpeningDate,
        bool $autoGenerateCodes = true,
    ): array {
        $parsed = $this->analyze($filePath, $extension, $mappingOverrides, $defaultOpeningDate, $autoGenerateCodes);

        $previewRows = [];
        $errorRows = [];
        foreach ($parsed['rows'] as $row) {
            if ($row['error'] !== null) {
                $errorRows[] = [
                    'row_number' => $row['row_number'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'error' => $row['error'],
                ];
            }
            if (count($previewRows) < 100) {
                $previewRows[] = $row;
            }
        }

        $autoMatchedCount = 0;
        foreach ($parsed['mapping'] as $idx) {
            if ($idx !== null) {
                $autoMatchedCount++;
            }
        }

        return [
            'headers' => $parsed['headers'],
            'mapping' => $parsed['mapping'],
            'auto_matched_columns_count' => $autoMatchedCount,
            'total_rows' => $parsed['total_rows'],
            'valid_count' => $parsed['valid_count'],
            'error_count' => $parsed['error_count'],
            'new_customers_count' => $parsed['new_customers_count'],
            'existing_customers_count' => $parsed['existing_customers_count'],
            'opening_balances_to_post_count' => $parsed['opening_balances_to_post_count'],
            'existing_opening_skipped_count' => $parsed['existing_opening_skipped_count'],
            'total_opening_due_bdt' => $parsed['total_opening_due_bdt'],
            'total_opening_advance_bdt' => $parsed['total_opening_advance_bdt'],
            'preview_rows' => $previewRows,
            'error_rows' => array_slice($errorRows, 0, 100),
        ];
    }

    /**
     * @param  array<string, int|string|null>  $mappingOverrides
     * @return array<string, mixed>
     */
    public function import(
        Request $request,
        string $filePath,
        string $extension,
        array $mappingOverrides,
        string $defaultOpeningDate,
        string $offsetAccountCode = '3100',
        bool $autoGenerateCodes = true,
        bool $updateExistingContacts = false,
        bool $skipInvalid = false,
    ): array {
        $this->gate->authorize('catalog.customers.create');
        $actor = $this->actor($request);

        if (! in_array($offsetAccountCode, self::ALLOWED_OFFSET_ACCOUNTS, true)) {
            throw new DomainException('Offset account must be 3100 (Owners Equity) or 3200 (Retained Earnings).');
        }

        $analyzed = $this->analyze($filePath, $extension, $mappingOverrides, $defaultOpeningDate, $autoGenerateCodes);
        if ($analyzed['error_count'] > 0 && ! $skipInvalid) {
            $firstErrors = [];
            foreach ($analyzed['rows'] as $row) {
                if ($row['error'] !== null) {
                    $firstErrors[] = "Row {$row['row_number']}: {$row['error']}";
                    if (count($firstErrors) >= 3) {
                        break;
                    }
                }
            }
            throw new DomainException('Import halted due to validation errors: '.implode(' | ', $firstErrors));
        }

        $validRows = array_values(array_filter(
            $analyzed['rows'],
            static fn (array $row): bool => $row['error'] === null,
        ));
        if ($validRows === []) {
            throw new DomainException('No valid customer rows available to import.');
        }

        $hasPositiveOpening = false;
        foreach ($validRows as $row) {
            if ($row['opening_due_bdt'] !== '0.00') {
                $hasPositiveOpening = true;
                break;
            }
        }
        if ($hasPositiveOpening) {
            $this->gate->authorize('accounting.opening-balances.post');
        }

        if ($this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Customer Excel import requires a top-level transaction.');
        }

        $advanceMapped = $analyzed['mapping']['opening_advance_bdt'] !== null || $analyzed['mapping']['opening_due_bdt'] !== null;
        $statusMapped = $analyzed['mapping']['is_active'] !== null;

        try {
            return $this->connection->transaction(function () use (
                $validRows,
                $analyzed,
                $actor,
                $offsetAccountCode,
                $hasPositiveOpening,
                $updateExistingContacts,
                $advanceMapped,
                $statusMapped,
            ): array {
                $receivableAccountId = null;
                $offsetAccountId = null;
                if ($hasPositiveOpening) {
                    $arCode = (string) config('business.coa.accounts_receivable', '1130');
                    $receivableAccountId = $this->resolveLeafAccountId($arCode, LedgerAccountClass::Assets);
                    $offsetAccountId = $this->resolveLeafAccountId($offsetAccountCode, LedgerAccountClass::Equity);

                    $dates = array_values(array_unique(array_column($validRows, 'opening_date')));
                    foreach ($dates as $date) {
                        $locks = $this->connection->table('fiscal_period_locks')->useWritePdo()
                            ->where('start_date', '<=', $date)
                            ->where('end_date', '>=', $date)
                            ->sharedLock()
                            ->get(['start_date', 'end_date']);
                        FiscalPeriod::assertOpen($date, $locks);
                    }
                }

                $createdCustomers = 0;
                $updatedCustomers = 0;
                $skippedExisting = 0;
                $postedOpeningEntries = 0;
                $skippedExistingOpenings = 0;
                $totalPostedOpening = BigDecimal::zero()->toScale(2);
                $totalOpeningAdvance = BigDecimal::zero()->toScale(2);
                $importedCustomers = [];
                $now = now('UTC');

                foreach ($validRows as $row) {
                    $lowerCode = mb_strtolower($row['code'], 'UTF-8');
                    $existing = $this->connection->table('customers')->useWritePdo()
                        ->whereRaw('lower(code) = ?', [$lowerCode])
                        ->lockForUpdate()
                        ->first(self::CUSTOMER_COLUMNS);

                    $profileValues = $this->profileValuesFromRow($row);

                    if ($existing === null) {
                        $customerId = $this->connection->table('customers')->insertGetId([
                            'code' => $row['code'],
                            ...$profileValues,
                            'version' => 1,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        if (! is_int($customerId) || $customerId < 1) {
                            throw new RuntimeException('Failed to create imported customer.');
                        }

                        $after = [
                            'id' => $customerId,
                            'code' => $row['code'],
                            ...$profileValues,
                            'version' => 1,
                        ];
                        $this->recordCustomerAudit($actor, 'created', null, $after, $now);
                        $createdCustomers++;
                        $finalCode = $row['code'];
                        $finalProfile = $profileValues;
                    } else {
                        $customerId = (int) $existing->id;
                        $finalCode = (string) $existing->code;
                        $before = $this->snapshotFromExisting($existing);
                        $finalProfile = array_intersect_key($before, $profileValues);

                        if ($updateExistingContacts) {
                            $merged = $this->mergeExistingProfile($before, $row, $advanceMapped, $statusMapped);
                            $hasChanges = false;
                            foreach ($merged as $col => $val) {
                                if (($before[$col] ?? null) !== $val) {
                                    $hasChanges = true;
                                    break;
                                }
                            }

                            if ($hasChanges) {
                                $nextVersion = (int) $existing->version + 1;
                                $this->connection->table('customers')
                                    ->where('id', $customerId)
                                    ->where('version', (int) $existing->version)
                                    ->update([
                                        ...$merged,
                                        'version' => $nextVersion,
                                        'updated_at' => $now,
                                    ]);
                                $after = [
                                    'id' => $customerId,
                                    'code' => $finalCode,
                                    ...$merged,
                                    'version' => $nextVersion,
                                ];
                                $this->recordCustomerAudit($actor, 'updated', $before, $after, $now);
                                $updatedCustomers++;
                                $finalProfile = $merged;
                            } else {
                                $skippedExisting++;
                            }
                        } else {
                            $skippedExisting++;
                        }
                    }

                    $postedAmountForCustomer = '0.00';
                    if ($row['opening_due_bdt'] !== '0.00' && $receivableAccountId !== null && $offsetAccountId !== null) {
                        $sourceId = 'cust-open-'.$customerId;
                        $alreadyPosted = $this->connection->table('journal_entries')->useWritePdo()
                            ->where('source_type', 'customer_opening_balance')
                            ->where('source_id', $sourceId)
                            ->where('kind', 'posting')
                            ->lockForUpdate()
                            ->exists();

                        if ($alreadyPosted) {
                            $skippedExistingOpenings++;
                        } else {
                            $entryKey = self::uuidV4();
                            $rawLines = [
                                [
                                    'account_id' => $receivableAccountId,
                                    'side' => 'debit',
                                    'amount_bdt' => $row['opening_due_bdt'],
                                    'customer_id' => $customerId,
                                    'invoice_key' => null,
                                ],
                                [
                                    'account_id' => $offsetAccountId,
                                    'side' => 'credit',
                                    'amount_bdt' => $row['opening_due_bdt'],
                                    'customer_id' => null,
                                    'invoice_key' => null,
                                ],
                            ];
                            $validated = PostedJournalEntry::posting(
                                1,
                                $entryKey,
                                'customer_opening_balance',
                                $sourceId,
                                $row['opening_date'],
                                $actor,
                                $rawLines,
                            );

                            $entryId = $this->connection->table('journal_entries')->insertGetId([
                                'entry_key' => $validated->entryKey,
                                'kind' => $validated->kind,
                                'reverses_entry_id' => null,
                                'reversal_reason' => null,
                                'source_type' => $validated->sourceType,
                                'source_id' => $validated->sourceId,
                                'posting_date' => $validated->postingDate,
                                'balanced_total_bdt' => $validated->balancedTotalBdt,
                                'request_hash' => $validated->fingerprint(),
                                'posted_by' => $actor,
                                'posted_at' => $now,
                            ]);
                            if (! is_int($entryId) || $entryId < 1) {
                                throw new RuntimeException('Failed to insert opening balance journal entry.');
                            }

                            $lineRows = [];
                            foreach ($validated->lines as $line) {
                                $lineRows[] = [
                                    'journal_entry_id' => $entryId,
                                    'line_number' => $line['line_number'],
                                    'account_id' => $line['account_id'],
                                    'side' => $line['side'],
                                    'amount_bdt' => $line['amount_bdt'],
                                    'supplier_id' => null,
                                    'bill_key' => null,
                                    'customer_id' => $line['customer_id'],
                                    'invoice_key' => null,
                                ];
                            }
                            if (! $this->connection->table('journal_entry_lines')->insert($lineRows)) {
                                throw new RuntimeException('Failed to insert opening balance journal lines.');
                            }

                            $postedOpeningEntries++;
                            $postedAmountForCustomer = $row['opening_due_bdt'];
                            $totalPostedOpening = $totalPostedOpening->plus(BigDecimal::of($row['opening_due_bdt']))->toScale(2);
                        }
                    }

                    if ($row['opening_advance_bdt'] !== '0.00') {
                        $totalOpeningAdvance = $totalOpeningAdvance->plus(BigDecimal::of($row['opening_advance_bdt']))->toScale(2);
                    }

                    if (count($importedCustomers) < 100) {
                        $importedCustomers[] = [
                            'id' => (string) $customerId,
                            'code' => $finalCode,
                            'name' => $finalProfile['name'],
                            'company_name' => $finalProfile['company_name'],
                            'contact_person' => $finalProfile['contact_person'],
                            'phone' => $finalProfile['phone'],
                            'alt_phone' => $finalProfile['alt_phone'],
                            'email' => $finalProfile['email'],
                            'customer_group' => $finalProfile['customer_group'],
                            'tax_id' => $finalProfile['tax_id'],
                            'district' => $finalProfile['district'],
                            'area' => $finalProfile['area'],
                            'credit_limit_bdt' => $finalProfile['credit_limit_bdt'],
                            'credit_days' => $finalProfile['credit_days'],
                            'salesperson' => $finalProfile['salesperson'],
                            'opening_due_bdt' => $postedAmountForCustomer,
                            'opening_advance_bdt' => $finalProfile['opening_advance_bdt'],
                            'is_active' => $finalProfile['is_active'],
                            'directory_url' => route('catalog.customers.workspace', [], false),
                            'statement_url' => route('accounting.customers.statement', ['customer' => $customerId], false),
                        ];
                    }
                }

                return [
                    'created_customers' => $createdCustomers,
                    'updated_customers' => $updatedCustomers,
                    'skipped_existing' => $skippedExisting,
                    'posted_opening_entries' => $postedOpeningEntries,
                    'skipped_existing_openings' => $skippedExistingOpenings,
                    'skipped_invalid_rows' => $analyzed['error_count'],
                    'total_opening_due_bdt' => (string) $totalPostedOpening,
                    'total_opening_advance_bdt' => (string) $totalOpeningAdvance,
                    'imported_customers' => $importedCustomers,
                ];
            }, 1);
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException('Customer Excel import could not be completed.');
        }
    }

    /**
     * @return list<string>
     */
    private function sampleHeaders(): array
    {
        return self::ERP_FIELDS;
    }

    /**
     * @return list<list<string>>
     */
    private function sampleRows(): array
    {
        $today = now('Asia/Dhaka')->format('Y-m-d');

        return [
            [
                'CUST-0001',
                'রহমান ট্রেডার্স (Rahman Traders)',
                'Rahman Traders Ltd.',
                'মোঃ আরিফুর রহমান',
                '01711-000111',
                '01911-000112',
                'arif@rahmantraders.bd',
                'Dealer',
                'BIN-001234567-0101',
                'Dhaka',
                'Chawkbazar',
                'House 12, Chawkbazar Road, Dhaka',
                'Depot 3, Keraniganj, Dhaka',
                '500000.00',
                '30',
                'Kamrul Hasan (SR-01)',
                '25000.00',
                '0.00',
                $today,
                'active',
                'Legacy ERP VIP Dealer — monthly billing',
            ],
            [
                'CUST-0002',
                'নূর এন্টারপ্রাইজ (Noor Enterprise)',
                'Noor Distribution Co.',
                'কামাল হোসেন',
                '01812-000222',
                '',
                'accounts@noorenterprise.bd',
                'Wholesale',
                'TIN-456789123456',
                'Chattogram',
                'Agrabad',
                'Plot 45, Agrabad C/A, Chattogram',
                'Plot 45, Agrabad C/A, Chattogram',
                '250000.00',
                '15',
                'Tanvir Ahmed (SR-02)',
                '12500.50',
                '0.00',
                $today,
                'active',
                'Prefers bank transfer',
            ],
            [
                'CUST-0003',
                'আল-মদিনা স্টোর',
                'Al-Madina General Store',
                'মাওলানা ইউসুফ',
                '01913-000333',
                '01613-000334',
                '',
                'Retailer',
                '',
                'Bogura',
                'Sadar',
                'Boro Gola, Bogura Sadar',
                '',
                '50000.00',
                '7',
                'Kamrul Hasan (SR-01)',
                '0.00',
                '5000.00',
                $today,
                'active',
                'Customer had 5,000 BDT advance in old ERP',
            ],
        ];
    }

    /**
     * @param  array<string, int|string|null>  $mappingOverrides
     * @return array<string, mixed>
     */
    private function analyze(
        string $filePath,
        string $extension,
        array $mappingOverrides,
        string $defaultOpeningDate,
        bool $autoGenerateCodes,
    ): array {
        $normalizedDefaultDate = SupplierPaymentDocument::validateCalendarDate($defaultOpeningDate);
        $sheet = SpreadsheetReader::read($filePath, $extension, self::MAX_IMPORT_ROWS);
        $headers = $sheet['headers'];
        $headerCount = count($headers);

        $mapping = SpreadsheetReader::detectCustomerErpColumnMapping($headers);
        foreach (self::ERP_FIELDS as $field) {
            if (! array_key_exists($field, $mappingOverrides)) {
                continue;
            }
            $rawIdx = $mappingOverrides[$field];
            if ($rawIdx === null || $rawIdx === '' || $rawIdx === '-1' || $rawIdx === -1) {
                $mapping[$field] = null;

                continue;
            }
            $idx = filter_var($rawIdx, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $headerCount - 1]]);
            if (is_int($idx)) {
                $mapping[$field] = $idx;
            }
        }

        if ($mapping['name'] === null && $mapping['company_name'] === null) {
            throw new DomainException('Select the column containing Customer Name (or Company Name) before previewing.');
        }

        $existingByLowerCode = [];
        foreach ($this->connection->table('customers')->useWritePdo()->get(['id', 'code']) as $customer) {
            $existingByLowerCode[mb_strtolower((string) $customer->code, 'UTF-8')] = (int) $customer->id;
        }

        $existingOpeningSourceIds = [];
        foreach ($this->connection->table('journal_entries')->useWritePdo()
            ->where('source_type', 'customer_opening_balance')
            ->where('kind', 'posting')
            ->pluck('source_id') as $srcId) {
            if (is_string($srcId)) {
                $existingOpeningSourceIds[$srcId] = true;
            }
        }

        $seenFileCodes = [];
        $nextAutoNumber = 1;
        $rows = [];
        $validCount = 0;
        $errorCount = 0;
        $newCount = 0;
        $existingCount = 0;
        $openingsToPost = 0;
        $existingOpeningSkipped = 0;
        $totalOpeningDue = BigDecimal::zero()->toScale(2);
        $totalOpeningAdvance = BigDecimal::zero()->toScale(2);

        foreach ($sheet['rows'] as $offset => $cells) {
            $rowNumber = $offset + 2;
            $raw = [];
            foreach (self::ERP_FIELDS as $field) {
                $raw[$field] = $this->cell($cells, $mapping[$field]);
            }

            $rowError = null;

            $companyName = $this->optionalSingleLine($raw['company_name'], 255, 'Company name', $rowError);
            $name = trim($raw['name']);
            if ($name === '' && $companyName !== null) {
                $name = $companyName;
            }
            if ($rowError === null && ($name === '' || preg_match('/[\x00-\x1f\x7f]/', $name) === 1 || mb_strlen($name, 'UTF-8') > 255)) {
                $rowError = 'Customer name is required (1–255 single-line characters).';
            }

            $code = trim($raw['code']);
            if ($rowError === null && $code === '') {
                if ($autoGenerateCodes) {
                    do {
                        $candidate = sprintf('CUST-%04d', $nextAutoNumber);
                        $nextAutoNumber++;
                        $lowerCandidate = strtolower($candidate);
                    } while (isset($existingByLowerCode[$lowerCandidate]) || isset($seenFileCodes[$lowerCandidate]));
                    $code = $candidate;
                } else {
                    $rowError = 'Customer code is missing.';
                }
            }

            if ($rowError === null) {
                if (preg_match('/[\x00-\x1f\x7f]/', $code) === 1 || mb_strlen($code, 'UTF-8') > 255) {
                    $rowError = 'Customer code must be 1–255 single-line characters.';
                } else {
                    $lowerCode = mb_strtolower($code, 'UTF-8');
                    if (isset($seenFileCodes[$lowerCode])) {
                        $rowError = "Duplicate customer code '{$code}' in spreadsheet (first seen on row {$seenFileCodes[$lowerCode]}).";
                    } else {
                        $seenFileCodes[$lowerCode] = $rowNumber;
                    }
                }
            }

            $contactPerson = $this->optionalSingleLine($raw['contact_person'], 255, 'Contact person', $rowError);
            $phone = $this->optionalSingleLine($raw['phone'], 64, 'Phone number', $rowError);
            $altPhone = $this->optionalSingleLine($raw['alt_phone'], 64, 'Alternate phone', $rowError);

            $email = $this->optionalSingleLine($raw['email'], 255, 'Email address', $rowError);
            if ($rowError === null && $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $rowError = "Invalid email address '{$email}'.";
            }

            $customerGroup = $this->optionalSingleLine($raw['customer_group'], 100, 'Customer group', $rowError);
            $taxId = $this->optionalSingleLine($raw['tax_id'], 100, 'BIN/TIN/Tax ID', $rowError);
            $district = $this->optionalSingleLine($raw['district'], 120, 'District/City', $rowError);
            $area = $this->optionalSingleLine($raw['area'], 160, 'Area/Zone', $rowError);
            $salesperson = $this->optionalSingleLine($raw['salesperson'], 160, 'Salesperson', $rowError);

            $address = $this->optionalMultiLine($raw['address'], 2000, 'Address', $rowError);
            $shippingAddress = $this->optionalMultiLine($raw['shipping_address'], 2000, 'Shipping address', $rowError);
            $notes = $this->optionalMultiLine($raw['notes'], 2000, 'Notes', $rowError);

            $creditLimit = null;
            if ($rowError === null && trim($raw['credit_limit_bdt']) !== '') {
                $parsedLimit = $this->parseNonNegativeBdt($raw['credit_limit_bdt']);
                if ($parsedLimit === null) {
                    $rowError = "Invalid credit limit '{$raw['credit_limit_bdt']}'.";
                } else {
                    $creditLimit = $parsedLimit;
                }
            }

            $creditDays = null;
            if ($rowError === null && trim($raw['credit_days']) !== '') {
                $parsedDays = $this->parseCreditDays($raw['credit_days']);
                if ($parsedDays === null) {
                    $rowError = "Invalid credit days '{$raw['credit_days']}' (expected 0–3650).";
                } else {
                    $creditDays = $parsedDays;
                }
            }

            $openingDue = '0.00';
            $openingAdvance = '0.00';
            if ($rowError === null && trim($raw['opening_due_bdt']) !== '') {
                $parsedBalance = $this->parseSignedBdtBalance($raw['opening_due_bdt']);
                if ($parsedBalance === null) {
                    $rowError = "Invalid opening balance '{$raw['opening_due_bdt']}'.";
                } else {
                    $openingDue = $parsedBalance['due'];
                    $openingAdvance = $parsedBalance['advance'];
                }
            }
            if ($rowError === null && trim($raw['opening_advance_bdt']) !== '') {
                $parsedAdv = $this->parseNonNegativeBdt($raw['opening_advance_bdt']);
                if ($parsedAdv === null) {
                    $rowError = "Invalid opening advance amount '{$raw['opening_advance_bdt']}'.";
                } else {
                    $openingAdvance = (string) BigDecimal::of($openingAdvance)->plus(BigDecimal::of($parsedAdv))->toScale(2);
                }
            }

            if ($rowError === null && $openingDue !== '0.00' && $openingAdvance !== '0.00') {
                $dueDec = BigDecimal::of($openingDue)->toScale(2);
                $advDec = BigDecimal::of($openingAdvance)->toScale(2);
                if ($dueDec->isGreaterThan($advDec)) {
                    $openingDue = (string) $dueDec->minus($advDec)->toScale(2);
                    $openingAdvance = '0.00';
                } elseif ($advDec->isGreaterThan($dueDec)) {
                    $openingAdvance = (string) $advDec->minus($dueDec)->toScale(2);
                    $openingDue = '0.00';
                } else {
                    $openingDue = '0.00';
                    $openingAdvance = '0.00';
                }
            }

            $openingDate = $normalizedDefaultDate;
            if ($rowError === null && trim($raw['opening_date']) !== '') {
                $parsedDate = $this->parseFlexibleDate($raw['opening_date']);
                if ($parsedDate === null) {
                    $rowError = "Invalid opening date '{$raw['opening_date']}' (expected YYYY-MM-DD or DD-MM-YYYY).";
                } else {
                    $openingDate = $parsedDate;
                }
            }

            $isActive = true;
            if ($rowError === null && trim($raw['is_active']) !== '') {
                $parsedActive = $this->parseActiveFlag($raw['is_active']);
                if ($parsedActive === null) {
                    $rowError = "Invalid status '{$raw['is_active']}' (expected active/inactive).";
                } else {
                    $isActive = $parsedActive;
                }
            }

            $status = 'error';
            if ($rowError === null) {
                $validCount++;
                $lowerCode = mb_strtolower($code, 'UTF-8');
                $existingId = $existingByLowerCode[$lowerCode] ?? null;
                if ($existingId !== null) {
                    $existingCount++;
                    $status = 'existing';
                    if ($openingDue !== '0.00') {
                        if (isset($existingOpeningSourceIds['cust-open-'.$existingId])) {
                            $existingOpeningSkipped++;
                        } else {
                            $openingsToPost++;
                            $totalOpeningDue = $totalOpeningDue->plus(BigDecimal::of($openingDue))->toScale(2);
                        }
                    }
                } else {
                    $newCount++;
                    $status = 'new';
                    if ($openingDue !== '0.00') {
                        $openingsToPost++;
                        $totalOpeningDue = $totalOpeningDue->plus(BigDecimal::of($openingDue))->toScale(2);
                    }
                }
                if ($openingAdvance !== '0.00') {
                    $totalOpeningAdvance = $totalOpeningAdvance->plus(BigDecimal::of($openingAdvance))->toScale(2);
                }
            } else {
                $errorCount++;
            }

            $rows[] = [
                'row_number' => $rowNumber,
                'code' => $code,
                'name' => $name,
                'company_name' => $companyName,
                'contact_person' => $contactPerson,
                'phone' => $phone,
                'alt_phone' => $altPhone,
                'email' => $email,
                'customer_group' => $customerGroup,
                'tax_id' => $taxId,
                'district' => $district,
                'area' => $area,
                'address' => $address,
                'shipping_address' => $shippingAddress,
                'credit_limit_bdt' => $creditLimit,
                'credit_days' => $creditDays,
                'salesperson' => $salesperson,
                'opening_due_bdt' => $openingDue,
                'opening_advance_bdt' => $openingAdvance,
                'opening_date' => $openingDate,
                'is_active' => $isActive,
                'notes' => $notes,
                'status' => $status,
                'error' => $rowError,
            ];
        }

        return [
            'headers' => $headers,
            'mapping' => $mapping,
            'total_rows' => count($rows),
            'valid_count' => $validCount,
            'error_count' => $errorCount,
            'new_customers_count' => $newCount,
            'existing_customers_count' => $existingCount,
            'opening_balances_to_post_count' => $openingsToPost,
            'existing_opening_skipped_count' => $existingOpeningSkipped,
            'total_opening_due_bdt' => (string) $totalOpeningDue,
            'total_opening_advance_bdt' => (string) $totalOpeningAdvance,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function profileValuesFromRow(array $row): array
    {
        return [
            'name' => $row['name'],
            'company_name' => $row['company_name'],
            'contact_person' => $row['contact_person'],
            'phone' => $row['phone'],
            'alt_phone' => $row['alt_phone'],
            'email' => $row['email'],
            'customer_group' => $row['customer_group'],
            'tax_id' => $row['tax_id'],
            'district' => $row['district'],
            'area' => $row['area'],
            'address' => $row['address'],
            'shipping_address' => $row['shipping_address'],
            'credit_limit_bdt' => $row['credit_limit_bdt'],
            'credit_days' => $row['credit_days'],
            'salesperson' => $row['salesperson'],
            'opening_advance_bdt' => $row['opening_advance_bdt'],
            'is_active' => $row['is_active'],
            'notes' => $row['notes'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshotFromExisting(object $existing): array
    {
        return [
            'id' => (int) $existing->id,
            'code' => (string) $existing->code,
            'name' => (string) $existing->name,
            'company_name' => $existing->company_name ?? null,
            'contact_person' => $existing->contact_person ?? null,
            'phone' => $existing->phone ?? null,
            'alt_phone' => $existing->alt_phone ?? null,
            'email' => $existing->email ?? null,
            'customer_group' => $existing->customer_group ?? null,
            'tax_id' => $existing->tax_id ?? null,
            'district' => $existing->district ?? null,
            'area' => $existing->area ?? null,
            'address' => $existing->address ?? null,
            'shipping_address' => $existing->shipping_address ?? null,
            'credit_limit_bdt' => $existing->credit_limit_bdt !== null ? $this->formatDecimal((string) $existing->credit_limit_bdt) : null,
            'credit_days' => $existing->credit_days !== null ? (int) $existing->credit_days : null,
            'salesperson' => $existing->salesperson ?? null,
            'opening_advance_bdt' => $this->formatDecimal((string) ($existing->opening_advance_bdt ?? '0.00')) ?? '0.00',
            'is_active' => (bool) $existing->is_active,
            'notes' => $existing->notes ?? null,
            'version' => (int) $existing->version,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mergeExistingProfile(array $before, array $row, bool $advanceMapped, bool $statusMapped): array
    {
        $nullableFields = [
            'company_name',
            'contact_person',
            'phone',
            'alt_phone',
            'email',
            'customer_group',
            'tax_id',
            'district',
            'area',
            'address',
            'shipping_address',
            'credit_limit_bdt',
            'credit_days',
            'salesperson',
            'notes',
        ];

        $merged = ['name' => $row['name']];
        foreach ($nullableFields as $field) {
            $merged[$field] = $row[$field] ?? $before[$field] ?? null;
        }

        $merged['opening_advance_bdt'] = ($advanceMapped && ($row['opening_advance_bdt'] !== '0.00' || ($before['opening_advance_bdt'] ?? '0.00') === '0.00'))
            ? $row['opening_advance_bdt']
            : ($before['opening_advance_bdt'] ?? '0.00');

        $merged['is_active'] = $statusMapped ? (bool) $row['is_active'] : (bool) $before['is_active'];

        return $merged;
    }

    private function optionalSingleLine(string $raw, int $maxLength, string $label, ?string &$rowError): ?string
    {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }
        if ($rowError === null && (preg_match('/[\x00-\x1f\x7f]/', $value) === 1 || mb_strlen($value, 'UTF-8') > $maxLength)) {
            $rowError = "{$label} must be at most {$maxLength} single-line characters.";
        }

        return $value;
    }

    private function optionalMultiLine(string $raw, int $maxLength, string $label, ?string &$rowError): ?string
    {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }
        if ($rowError === null && mb_strlen($value, 'UTF-8') > $maxLength) {
            $rowError = "{$label} must be at most {$maxLength} characters.";
        }

        return $value;
    }

    /**
     * @param  list<string>  $cells
     */
    private function cell(array $cells, ?int $index): string
    {
        if ($index === null) {
            return '';
        }

        return $cells[$index] ?? '';
    }

    private function normalizeBengaliDigits(string $text): string
    {
        return str_replace(
            ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $text,
        );
    }

    /**
     * Parse ERP balance values including Dr (receivable due), Cr/negative/parenthesized (advance).
     *
     * @return array{due: string, advance: string}|null
     */
    private function parseSignedBdtBalance(string $raw): ?array
    {
        $cleaned = trim($this->normalizeBengaliDigits($raw));
        if ($cleaned === '' || $cleaned === '-' || $cleaned === '—') {
            return ['due' => '0.00', 'advance' => '0.00'];
        }

        $isCredit = false;
        if (preg_match('/^\((.+)\)$/', $cleaned, $parenMatch) === 1) {
            $isCredit = true;
            $cleaned = trim($parenMatch[1]);
        }

        if (preg_match('/\b(cr|credit)\.?$/iu', $cleaned) === 1 || str_ends_with($cleaned, 'ক্রেডিট') || str_ends_with($cleaned, 'অগ্রিম')) {
            $isCredit = true;
            $cleaned = trim((string) preg_replace('/(?:\b(?:cr|credit)\.?|ক্রেডিট|অগ্রিম)$/iu', '', $cleaned));
        } elseif (preg_match('/\b(dr|debit)\.?$/iu', $cleaned) === 1 || str_ends_with($cleaned, 'ডেবিট') || str_ends_with($cleaned, 'বকেয়া')) {
            $cleaned = trim((string) preg_replace('/(?:\b(?:dr|debit)\.?|ডেবিট|বকেয়া)$/iu', '', $cleaned));
        }

        $cleaned = str_ireplace(['BDT', 'Tk.', 'Tk', '৳', ',', ' '], '', $cleaned);
        if (str_starts_with($cleaned, '-')) {
            $isCredit = true;
            $cleaned = substr($cleaned, 1);
        } elseif (str_starts_with($cleaned, '+')) {
            $cleaned = substr($cleaned, 1);
        }

        $amount = $this->formatDecimal($cleaned);
        if ($amount === null) {
            return null;
        }
        if ($amount === '0.00') {
            return ['due' => '0.00', 'advance' => '0.00'];
        }

        return $isCredit
            ? ['due' => '0.00', 'advance' => $amount]
            : ['due' => $amount, 'advance' => '0.00'];
    }

    private function parseNonNegativeBdt(string $raw): ?string
    {
        $cleaned = trim($this->normalizeBengaliDigits($raw));
        $cleaned = str_ireplace(['BDT', 'Tk.', 'Tk', '৳', ',', ' '], '', $cleaned);
        if ($cleaned === '' || $cleaned === '-') {
            return '0.00';
        }

        return $this->formatDecimal($cleaned);
    }

    private function formatDecimal(string $cleaned): ?string
    {
        if (preg_match('/\A[0-9]+(?:\.[0-9]{1,2})?\z/', $cleaned) !== 1) {
            return null;
        }

        try {
            $decimal = BigDecimal::of($cleaned)->toScale(2);
            if ($decimal->isNegative()) {
                return null;
            }
            if ($decimal->isZero()) {
                return '0.00';
            }

            return SupplierPaymentDocument::normalizeAmount((string) $decimal);
        } catch (Throwable) {
            return null;
        }
    }

    private function parseCreditDays(string $raw): ?int
    {
        $cleaned = mb_strtolower(trim($this->normalizeBengaliDigits($raw)), 'UTF-8');
        $cleaned = (string) preg_replace('/\b(net|days?|d)\b|দিন/u', '', $cleaned);
        $cleaned = trim($cleaned);
        if ($cleaned === '') {
            return null;
        }
        if (preg_match('/\A[0-9]+\z/', $cleaned) !== 1) {
            return null;
        }
        $days = (int) $cleaned;
        if ($days < 0 || $days > 3650) {
            return null;
        }

        return $days;
    }

    private function parseActiveFlag(string $raw): ?bool
    {
        $normalized = mb_strtolower(trim($raw), 'UTF-8');
        if (in_array($normalized, ['1', 'true', 'yes', 'y', 'active', 'enabled', 'open', 'সক্রিয়', 'চালু'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'n', 'inactive', 'disabled', 'closed', 'blocked', 'নিষ্ক্রিয়', 'বন্ধ'], true)) {
            return false;
        }

        return null;
    }

    private function parseFlexibleDate(string $raw): ?string
    {
        $value = trim($this->normalizeBengaliDigits($raw));
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1) {
            try {
                return SupplierPaymentDocument::validateCalendarDate($value);
            } catch (Throwable) {
                return null;
            }
        }

        foreach (['d-m-Y', 'd/m/Y', 'Y/m/d', 'd.m.Y', 'j-n-Y', 'j/n/Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($parsed !== false) {
                $check = $parsed->format($format);
                if ($check === $value) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        return null;
    }

    private function resolveLeafAccountId(string $code, LedgerAccountClass $expectedClass): int
    {
        $row = $this->connection->table('ledger_accounts')->useWritePdo()
            ->whereRaw('lower(code) = ?', [strtolower($code)])
            ->where('kind', 'ledger')
            ->sharedLock()
            ->first(['id', 'classification']);

        if ($row === null || LedgerAccountClass::tryFrom((string) $row->classification) !== $expectedClass) {
            throw new DomainException("Required Chart of Accounts ledger ({$code}) is missing or misclassified.");
        }

        return (int) $row->id;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    private function recordCustomerAudit(int $actor, string $action, ?array $before, array $after, mixed $occurredAt): void
    {
        if (! $this->connection->table('customers_audit_events')->insert([
            'record_id' => $after['id'],
            'actor_id' => $actor,
            'action' => $action,
            'after_version' => $after['version'],
            'before_values' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_values' => json_encode($after, JSON_THROW_ON_ERROR),
            'occurred_at' => $occurredAt,
        ])) {
            throw new RuntimeException('Customer audit insertion failed.');
        }
    }

    private function actor(Request $request): int
    {
        $user = $request->user('web');
        $actor = $user instanceof User ? filter_var($user->getKey(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (! is_int($actor)) {
            throw new DomainException('Authenticated actor required.');
        }

        return $actor;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
