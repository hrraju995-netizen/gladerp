<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DomainException;

/**
 * Exact-decimal General Ledger, Supplier & Customer Subledger Statements, Trial Balance,
 * Cash/Bank Summary, Cash Flow Classification/Split, Payable & Receivable Aging,
 * Profit & Loss and Balance Sheet derivation from posted journals.
 */
final class GeneralLedgerReport
{
    /** @var list<string> */
    public const EXPLICIT_CASH_FLOW_CATEGORIES = ['operating', 'investing', 'financing'];

    /** @var list<string> */
    public const ALL_CASH_FLOW_CATEGORIES = ['operating', 'investing', 'financing', 'pending'];

    /**
     * Derive a supplier's statement, per-bill outstanding balances and closing payable
     * directly from posted liability lines tagged with that supplier.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     supplier_id: int,
     *     lines: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         source_type: string,
     *         source_id: string,
     *         bill_key: ?string,
     *         account_id: int,
     *         account_code: string,
     *         debit_bdt: string,
     *         credit_bdt: string,
     *         running_payable_bdt: string
     *     }>,
     *     bills: array<string, array{billed_bdt: string, settled_bdt: string, outstanding_bdt: string}>,
     *     total_billed_bdt: string,
     *     total_settled_bdt: string,
     *     closing_payable_bdt: string
     * }
     */
    public static function supplierStatement(int $supplierId, array $accountsById, iterable $entries): array
    {
        if ($supplierId < 1) {
            throw new DomainException('Invalid supplier identity for statement.');
        }

        $ordered = self::sortedEntries($entries);
        $runningPayable = BigDecimal::zero()->toScale(2);
        $totalBilled = BigDecimal::zero()->toScale(2);
        $totalDebited = BigDecimal::of('0.00');
        $totalRefunded = BigDecimal::of('0.00');
        $notes = $noteKeys = $options = $billTargets = $activeSupplierCredits = [];
        $totalSettled = BigDecimal::zero()->toScale(2);
        $billTotals = [];
        $statementLines = [];

        foreach ($ordered as $entry) {
            foreach ($entry->lines as $line) {
                if ($line['supplier_id'] !== $supplierId) {
                    continue;
                }
                $meta = self::requireAccount($accountsById, $line['account_id']);
                if ($meta['classification'] !== LedgerAccountClass::Liabilities) {
                    throw new DomainException('Supplier subledger lines must post to a liability control account.');
                }
                if ($line['bill_key'] === null) {
                    throw new DomainException('First-stage supplier subledger lines require a bill reference.');
                }

                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $billKey = $line['bill_key'];
                if (! isset($billTotals[$billKey])) {
                    $billTotals[$billKey] = [
                        'billed' => BigDecimal::zero()->toScale(2),
                        'debited' => BigDecimal::of('0.00'),
                        'transfer' => BigDecimal::of('0.00'),
                        'refunded' => BigDecimal::of('0.00'),
                        'settled' => BigDecimal::zero()->toScale(2),
                    ];
                }

                if (in_array($entry->sourceType, [SupplierCredit::REFUND, SupplierCredit::APPLICATION], true)) {
                    if ($entry->kind === 'posting') {
                        $activeSupplierCredits[$entry->entryId][$line['side']] = $billKey;
                    } else {
                        unset($activeSupplierCredits[$entry->reversesEntryId]);
                    }
                }
                if ($entry->sourceType === 'supplier_bill') {
                    $delta = $line['side'] === 'credit' ? $amount : $amount->negated();
                    $billTotals[$billKey]['billed'] = $billTotals[$billKey]['billed']->plus($delta)->toScale(2);
                    $totalBilled = $totalBilled->plus($delta)->toScale(2);
                } elseif ($entry->sourceType === SupplierDebitNote::RECEIPT_ADJUSTMENT) {
                    if ($entry->kind !== 'posting' || $line['side'] !== 'debit' || ! str_starts_with($entry->sourceId, $billKey.':')) {
                        throw new DomainException('Invalid receipt adjustment.');
                    }
                    $billTotals[$billKey]['debited'] = $billTotals[$billKey]['debited']->plus($amount);
                    $totalDebited = $totalDebited->plus($amount);
                } elseif ($entry->sourceType === SupplierDebitNote::SOURCE) {
                    $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                    $billTotals[$billKey]['debited'] = $billTotals[$billKey]['debited']->plus($delta);
                    $totalDebited = $totalDebited->plus($delta);
                    if ($entry->kind === 'posting') {
                        $noteKeys[$entry->entryId] = $entry->entryKey;
                    }
                    $note = $noteKeys[$entry->reversesEntryId ?? $entry->entryId] ?? throw new DomainException('Missing supplier debit note.');
                    $notes[$billKey][$note] = ($notes[$billKey][$note] ?? BigDecimal::zero())->plus($delta);
                } elseif ($entry->sourceType === SupplierCredit::APPLICATION) {
                    $delta = $line['side'] === 'credit' ? $amount : $amount->negated();
                    $billTotals[$billKey]['transfer'] = $billTotals[$billKey]['transfer']->plus($delta);
                    if (($entry->kind === 'posting') === ($line['side'] === 'credit')) {
                        $note = explode(':', $entry->sourceId, 2)[0];
                        $notes[$billKey][$note] = ($notes[$billKey][$note] ?? BigDecimal::zero())->minus($delta);
                    }
                } elseif ($entry->sourceType === SupplierCredit::REFUND) {
                    $delta = $line['side'] === 'credit' ? $amount : $amount->negated();
                    $billTotals[$billKey]['refunded'] = $billTotals[$billKey]['refunded']->plus($delta);
                    $totalRefunded = $totalRefunded->plus($delta);
                    $note = explode(':', $entry->sourceId, 2)[0];
                    $notes[$billKey][$note] = ($notes[$billKey][$note] ?? BigDecimal::zero())->minus($delta);
                } elseif ($entry->sourceType === 'supplier_payment') {
                    $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                    $billTotals[$billKey]['settled'] = $billTotals[$billKey]['settled']->plus($delta)->toScale(2);
                    $totalSettled = $totalSettled->plus($delta)->toScale(2);
                } else {
                    throw new DomainException('Unsupported supplier subledger source type.');
                }

                $runningPayable = $line['side'] === 'credit'
                    ? $runningPayable->plus($amount)->toScale(2)
                    : $runningPayable->minus($amount)->toScale(2);

                $statementLines[] = [
                    'entry_id' => $entry->entryId,
                    'entry_key' => $entry->entryKey,
                    'posting_date' => $entry->postingDate,
                    'kind' => $entry->kind,
                    'reverses_entry_id' => $entry->reversesEntryId,
                    'source_type' => $entry->sourceType,
                    'source_id' => $entry->sourceId,
                    'bill_key' => $billKey,
                    'account_id' => $line['account_id'],
                    'account_code' => $meta['code'],
                    'debit_bdt' => $line['side'] === 'debit' ? $line['amount_bdt'] : '0.00',
                    'credit_bdt' => $line['side'] === 'credit' ? $line['amount_bdt'] : '0.00',
                    'running_payable_bdt' => (string) $runningPayable,
                    ...(in_array($entry->sourceType, [SupplierCredit::REFUND, SupplierCredit::APPLICATION], true) ? ['reversal_reason' => $entry->reversalReason] : []),
                ];
            }
        }

        $bills = [];
        foreach ($billTotals as $billKey => $totals) {
            $outstanding = $totals['billed']->minus($totals['settled'])->minus($totals['debited'])->plus($totals['refunded'])->plus($totals['transfer'])->toScale(2);
            if ($outstanding->isPositive()) {
                $billTargets[$billKey] = (string) $outstanding;
            }
            foreach ($notes[$billKey] ?? [] as $note => $unused) {
                if ($unused->isNegative()) {
                    throw new DomainException('Supplier credit exceeds the debit note.');
                }
                if ($unused->isPositive() && $outstanding->isNegative()) {
                    $options[] = ['bill_key' => $billKey, 'debit_note_key' => $note,
                        'available_bdt' => (string) BigDecimal::min($unused, $outstanding->abs())];
                }
            }
            if ($totals['settled']->compareTo($totals['billed']) > 0 || $totals['debited']->isNegative()
                || $totals['debited']->compareTo($totals['billed']) > 0) {
                throw new DomainException('Supplier bill settlements exceed posted bill payable.');
            }
            $bills[$billKey] = [
                'billed_bdt' => (string) $totals['billed'],
                ...($totals['transfer']->isZero() ? [] : ['credit_movement_bdt' => (string) $totals['transfer']]),
                ...($totals['refunded']->isZero() ? [] : ['refunded_bdt' => (string) $totals['refunded']]),
                ...($totals['debited']->isZero() ? [] : ['debited_bdt' => (string) $totals['debited']]),
                'settled_bdt' => (string) $totals['settled'],
                'outstanding_bdt' => (string) $outstanding,
            ];
        }

        return [
            'supplier_id' => $supplierId,
            'lines' => $statementLines,
            'bills' => $bills,
            'total_billed_bdt' => (string) $totalBilled,
            'total_debited_bdt' => (string) $totalDebited,
            'total_refunded_bdt' => (string) $totalRefunded,
            'supplier_credit_options' => $options,
            'active_supplier_credits' => $activeSupplierCredits,
            'supplier_credit_targets' => $billTargets,
            'total_settled_bdt' => (string) $totalSettled,
            'closing_payable_bdt' => (string) $runningPayable,
        ];
    }

    /**
     * Derive a customer's statement, per-invoice outstanding balances and closing receivable
     * directly from posted asset lines tagged with that customer.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     customer_id: int,
     *     lines: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         source_type: string,
     *         source_id: string,
     *         invoice_key: ?string,
     *         account_id: int,
     *         account_code: string,
     *         debit_bdt: string,
     *         credit_bdt: string,
     *         running_receivable_bdt: string
     *     }>,
     *     invoices: array<string, array{invoiced_bdt: string, settled_bdt: string, outstanding_bdt: string}>,
     *     total_invoiced_bdt: string,
     *     total_settled_bdt: string,
     *     closing_receivable_bdt: string
     * }
     */
    public static function customerStatement(int $customerId, array $accountsById, iterable $entries): array
    {
        if ($customerId < 1) {
            throw new DomainException('Invalid customer identity for statement.');
        }

        $ordered = self::sortedEntries($entries);
        $runningReceivable = BigDecimal::zero()->toScale(2);
        $totalCredited = BigDecimal::of('0.00');
        $totalRefunded = BigDecimal::of('0.00');
        $creditNotes = [];
        $noteKeys = [];
        $activeRefunds = [];
        $activeApplications = [];
        $postedInvoices = [];
        $creditTargets = [];
        $totalInvoiced = BigDecimal::zero()->toScale(2);
        $totalSettled = BigDecimal::zero()->toScale(2);
        $invoiceTotals = [];
        $statementLines = [];

        foreach ($ordered as $entry) {
            foreach ($entry->lines as $line) {
                if ($line['customer_id'] !== $customerId) {
                    continue;
                }
                $meta = self::requireAccount($accountsById, $line['account_id']);
                if ($meta['classification'] !== LedgerAccountClass::Assets) {
                    throw new DomainException('Customer subledger lines must post to an asset receivable control account.');
                }
                $isOpeningBalance = $entry->sourceType === 'customer_opening_balance';
                if ($line['invoice_key'] === null && ! $isOpeningBalance) {
                    throw new DomainException('First-stage customer subledger lines require an invoice reference.');
                }

                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $invoiceKey = $line['invoice_key'] ?? $entry->sourceId;
                if (! isset($invoiceTotals[$invoiceKey])) {
                    $invoiceTotals[$invoiceKey] = [
                        'invoiced' => BigDecimal::zero()->toScale(2),
                        'credited' => BigDecimal::of('0.00'),
                        'refunded' => BigDecimal::of('0.00'),
                        'transfer' => BigDecimal::of('0.00'),
                        'settled' => BigDecimal::zero()->toScale(2),
                    ];
                }

                if ($entry->sourceType === 'sales_invoice' || $isOpeningBalance) {
                    if (! $isOpeningBalance) {
                        $postedInvoices[$invoiceKey] = $entry->kind === 'posting';
                    }
                    $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                    $invoiceTotals[$invoiceKey]['invoiced'] = $invoiceTotals[$invoiceKey]['invoiced']->plus($delta)->toScale(2);
                    $totalInvoiced = $totalInvoiced->plus($delta)->toScale(2);
                } elseif ($entry->sourceType === CustomerCreditNote::SOURCE) {
                    $delta = $line['side'] === 'credit' ? $amount : $amount->negated();
                    $invoiceTotals[$invoiceKey]['credited'] = $invoiceTotals[$invoiceKey]['credited']->plus($delta);
                    $totalCredited = $totalCredited->plus($delta);
                    if ($entry->kind === 'posting') {
                        $noteKeys[$entry->entryId] = $entry->entryKey;
                    }
                    $note = $noteKeys[$entry->reversesEntryId ?? $entry->entryId] ?? throw new DomainException('Missing original credit note.');
                    $creditNotes[$invoiceKey][$note] = ($creditNotes[$invoiceKey][$note] ?? BigDecimal::zero())->plus($delta);
                } elseif ($entry->sourceType === CustomerCreditApplication::SOURCE) {
                    if ($entry->kind === 'posting') {
                        $activeApplications[$entry->entryId][$line['side']] = $invoiceKey;
                    } else {
                        unset($activeApplications[$entry->reversesEntryId]);
                    }
                    $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                    $invoiceTotals[$invoiceKey]['transfer'] = $invoiceTotals[$invoiceKey]['transfer']->plus($delta);
                    if (($entry->kind === 'posting') === ($line['side'] === 'debit')) {
                        $note = explode(':', $entry->sourceId, 2)[0];
                        $creditNotes[$invoiceKey][$note] = ($creditNotes[$invoiceKey][$note] ?? BigDecimal::zero())->minus($delta);
                    }
                } elseif ($entry->sourceType === CustomerCreditRefund::SOURCE) {
                    $delta = $line['side'] === 'debit' ? $amount : $amount->negated();
                    $invoiceTotals[$invoiceKey]['refunded'] = $invoiceTotals[$invoiceKey]['refunded']->plus($delta);
                    $totalRefunded = $totalRefunded->plus($delta);
                    $note = explode(':', $entry->sourceId, 2)[0];
                    if ($entry->kind === 'posting') {
                        $activeRefunds[$entry->entryId] = $entry->entryKey;
                    } else {
                        unset($activeRefunds[$entry->reversesEntryId]);
                    }
                    $creditNotes[$invoiceKey][$note] = ($creditNotes[$invoiceKey][$note] ?? BigDecimal::zero())->minus($delta);
                } elseif ($entry->sourceType === 'customer_receipt') {
                    $delta = $line['side'] === 'credit' ? $amount : $amount->negated();
                    $invoiceTotals[$invoiceKey]['settled'] = $invoiceTotals[$invoiceKey]['settled']->plus($delta)->toScale(2);
                    $totalSettled = $totalSettled->plus($delta)->toScale(2);
                } else {
                    throw new DomainException('Unsupported customer subledger source type.');
                }

                $runningReceivable = $line['side'] === 'debit'
                    ? $runningReceivable->plus($amount)->toScale(2)
                    : $runningReceivable->minus($amount)->toScale(2);

                $statementLines[] = [
                    'entry_id' => $entry->entryId,
                    'entry_key' => $entry->entryKey,
                    'posting_date' => $entry->postingDate,
                    'kind' => $entry->kind,
                    'reverses_entry_id' => $entry->reversesEntryId,
                    'source_type' => $entry->sourceType,
                    'source_id' => $entry->sourceId,
                    'invoice_key' => $invoiceKey,
                    'account_id' => $line['account_id'],
                    'account_code' => $meta['code'],
                    'debit_bdt' => $line['side'] === 'debit' ? $line['amount_bdt'] : '0.00',
                    'credit_bdt' => $line['side'] === 'credit' ? $line['amount_bdt'] : '0.00',
                    'running_receivable_bdt' => (string) $runningReceivable,
                    ...(in_array($entry->sourceType, [CustomerCreditRefund::SOURCE, CustomerCreditApplication::SOURCE, CustomerCreditNote::SOURCE], true) ? ['reversal_reason' => $entry->reversalReason] : []),
                ];
            }
        }

        $invoices = [];
        $refundOptions = [];
        foreach ($invoiceTotals as $invoiceKey => $totals) {
            $outstanding = $totals['invoiced']->minus($totals['settled'])->minus($totals['credited'])->plus($totals['refunded'])->plus($totals['transfer'])->toScale(2);
            if (($postedInvoices[$invoiceKey] ?? false) && $outstanding->isPositive()) {
                $creditTargets[$invoiceKey] = (string) $outstanding;
            }
            foreach ($creditNotes[$invoiceKey] ?? [] as $note => $remaining) {
                if ($remaining->isNegative()) {
                    throw new DomainException('Refund exceeds the credit note allocation.');
                }
                if ($remaining->isPositive() && $outstanding->isNegative()) {
                    $refundOptions[] = ['invoice_key' => $invoiceKey, 'credit_note_key' => $note,
                        'available_bdt' => (string) BigDecimal::min($remaining, $outstanding->abs())];
                }
            }
            if ($totals['credited']->isNegative() || $totals['credited']->compareTo($totals['invoiced']) > 0
                || $totals['settled']->compareTo($totals['invoiced']) > 0) {
                throw new DomainException('Customer receipt settlements exceed posted invoice receivable.');
            }
            $invoices[$invoiceKey] = [
                'invoiced_bdt' => (string) $totals['invoiced'],
                ...($totals['transfer']->isZero() ? [] : ['credit_movement_bdt' => (string) $totals['transfer']]),
                ...($totals['refunded']->isZero() ? [] : ['refunded_bdt' => (string) $totals['refunded']]),
                ...($totals['credited']->isZero() ? [] : ['credited_bdt' => (string) $totals['credited']]),
                'settled_bdt' => (string) $totals['settled'],
                'outstanding_bdt' => (string) $outstanding,
            ];
        }

        if ($runningReceivable->plus($totalCredited)->isNegative()) {
            throw new DomainException('Customer closing receivable cannot be negative without an advance workflow.');
        }

        return [
            'customer_id' => $customerId,
            'lines' => $statementLines,
            'invoices' => $invoices,
            'total_invoiced_bdt' => (string) $totalInvoiced,
            'total_credited_bdt' => (string) $totalCredited,
            'total_refunded_bdt' => (string) $totalRefunded,
            'refund_options' => $refundOptions,
            'credit_targets' => $creditTargets,
            'active_refunds' => $activeRefunds,
            'active_applications' => $activeApplications,
            'total_settled_bdt' => (string) $totalSettled,
            'closing_receivable_bdt' => (string) $runningReceivable,
        ];
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     account_id: int,
     *     code: string,
     *     name: string,
     *     classification: string,
     *     lines: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         line_number: int,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         source_type: string,
     *         source_id: string,
     *         bill_key: ?string,
     *         supplier_id: ?int,
     *         invoice_key: ?string,
     *         customer_id: ?int,
     *         debit_bdt: string,
     *         credit_bdt: string,
     *         balance_side: 'debit'|'credit'|'zero',
     *         balance_bdt: string
     *     }>,
     *     debit_movement_bdt: string,
     *     credit_movement_bdt: string,
     *     closing_side: 'debit'|'credit'|'zero',
     *     closing_balance_bdt: string
     * }
     */
    public static function accountStatement(int $accountId, array $accountsById, iterable $entries): array
    {
        $meta = self::requireAccount($accountsById, $accountId);
        $ordered = self::sortedEntries($entries);
        $debitMovement = BigDecimal::zero()->toScale(2);
        $creditMovement = BigDecimal::zero()->toScale(2);
        $netDebit = BigDecimal::zero()->toScale(2);
        $lines = [];

        foreach ($ordered as $entry) {
            foreach ($entry->lines as $line) {
                if ($line['account_id'] !== $accountId) {
                    continue;
                }
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                if ($line['side'] === 'debit') {
                    $debitMovement = $debitMovement->plus($amount)->toScale(2);
                    $netDebit = $netDebit->plus($amount)->toScale(2);
                } else {
                    $creditMovement = $creditMovement->plus($amount)->toScale(2);
                    $netDebit = $netDebit->minus($amount)->toScale(2);
                }

                $lines[] = [
                    'entry_id' => $entry->entryId,
                    'entry_key' => $entry->entryKey,
                    'line_number' => $line['line_number'],
                    'posting_date' => $entry->postingDate,
                    'kind' => $entry->kind,
                    'reverses_entry_id' => $entry->reversesEntryId,
                    'source_type' => $entry->sourceType,
                    'source_id' => $entry->sourceId,
                    'bill_key' => $line['bill_key'],
                    'supplier_id' => $line['supplier_id'],
                    'invoice_key' => $line['invoice_key'],
                    'customer_id' => $line['customer_id'],
                    'debit_bdt' => $line['side'] === 'debit' ? $line['amount_bdt'] : '0.00',
                    'credit_bdt' => $line['side'] === 'credit' ? $line['amount_bdt'] : '0.00',
                    'balance_side' => self::balanceSide($netDebit),
                    'balance_bdt' => (string) $netDebit->abs()->toScale(2),
                ];
            }
        }

        return [
            'account_id' => $accountId,
            'code' => $meta['code'],
            'name' => $meta['name'],
            'classification' => $meta['classification']->value,
            'lines' => $lines,
            'debit_movement_bdt' => (string) $debitMovement,
            'credit_movement_bdt' => (string) $creditMovement,
            'closing_side' => self::balanceSide($netDebit),
            'closing_balance_bdt' => (string) $netDebit->abs()->toScale(2),
        ];
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     rows: list<array{
     *         account_id: int,
     *         code: string,
     *         name: string,
     *         classification: string,
     *         debit_movement_bdt: string,
     *         credit_movement_bdt: string,
     *         debit_balance_bdt: string,
     *         credit_balance_bdt: string
     *     }>,
     *     movement_debit_bdt: string,
     *     movement_credit_bdt: string,
     *     closing_debit_bdt: string,
     *     closing_credit_bdt: string
     * }
     */
    public static function trialBalance(array $accountsById, iterable $entries): array
    {
        $ordered = self::sortedEntries($entries);
        $movements = [];

        foreach ($ordered as $entry) {
            foreach ($entry->lines as $line) {
                $accountId = $line['account_id'];
                $meta = self::requireAccount($accountsById, $accountId);
                if (! isset($movements[$accountId])) {
                    $movements[$accountId] = [
                        'account_id' => $accountId,
                        'code' => $meta['code'],
                        'name' => $meta['name'],
                        'classification' => $meta['classification'],
                        'debit' => BigDecimal::zero()->toScale(2),
                        'credit' => BigDecimal::zero()->toScale(2),
                    ];
                }
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $movements[$accountId][$line['side']] = $movements[$accountId][$line['side']]->plus($amount)->toScale(2);
            }
        }

        usort($movements, static fn (array $left, array $right): int => strcmp($left['code'], $right['code']) ?: ($left['account_id'] <=> $right['account_id']));

        $rows = [];
        $totalMovementDebit = BigDecimal::zero()->toScale(2);
        $totalMovementCredit = BigDecimal::zero()->toScale(2);
        $totalClosingDebit = BigDecimal::zero()->toScale(2);
        $totalClosingCredit = BigDecimal::zero()->toScale(2);

        foreach ($movements as $item) {
            $net = $item['debit']->minus($item['credit'])->toScale(2);
            $debitBalance = $net->isPositive() ? $net : BigDecimal::zero()->toScale(2);
            $creditBalance = $net->isNegative() ? $net->abs()->toScale(2) : BigDecimal::zero()->toScale(2);

            $totalMovementDebit = $totalMovementDebit->plus($item['debit'])->toScale(2);
            $totalMovementCredit = $totalMovementCredit->plus($item['credit'])->toScale(2);
            $totalClosingDebit = $totalClosingDebit->plus($debitBalance)->toScale(2);
            $totalClosingCredit = $totalClosingCredit->plus($creditBalance)->toScale(2);

            $rows[] = [
                'account_id' => $item['account_id'],
                'code' => $item['code'],
                'name' => $item['name'],
                'classification' => $item['classification']->value,
                'debit_movement_bdt' => (string) $item['debit'],
                'credit_movement_bdt' => (string) $item['credit'],
                'debit_balance_bdt' => (string) $debitBalance,
                'credit_balance_bdt' => (string) $creditBalance,
            ];
        }

        if ($totalMovementDebit->compareTo($totalMovementCredit) !== 0
            || $totalClosingDebit->compareTo($totalClosingCredit) !== 0) {
            throw new DomainException('Trial balance debit and credit totals do not reconcile.');
        }

        return [
            'rows' => $rows,
            'movement_debit_bdt' => (string) $totalMovementDebit,
            'movement_credit_bdt' => (string) $totalMovementCredit,
            'closing_debit_bdt' => (string) $totalClosingDebit,
            'closing_credit_bdt' => (string) $totalClosingCredit,
        ];
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     rows: list<array{account_id: int, code: string, name: string, classification: string, income_bdt: string, expense_bdt: string}>,
     *     total_income_bdt: string,
     *     total_expense_bdt: string,
     *     net_earnings_bdt: string
     * }
     */
    public static function profitAndLoss(array $accountsById, iterable $entries): array
    {
        $trial = self::trialBalance($accountsById, $entries);
        $income = BigDecimal::zero()->toScale(2);
        $expense = BigDecimal::zero()->toScale(2);
        $rows = [];

        foreach ($trial['rows'] as $row) {
            if ($row['classification'] === LedgerAccountClass::Income->value) {
                $netIncome = BigDecimal::of($row['credit_balance_bdt'])->minus(BigDecimal::of($row['debit_balance_bdt']))->toScale(2);
                $income = $income->plus($netIncome)->toScale(2);
                $rows[] = [
                    'account_id' => $row['account_id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'classification' => $row['classification'],
                    'income_bdt' => (string) $netIncome,
                    'expense_bdt' => '0.00',
                ];
            } elseif ($row['classification'] === LedgerAccountClass::Expenses->value) {
                $netExpense = BigDecimal::of($row['debit_balance_bdt'])->minus(BigDecimal::of($row['credit_balance_bdt']))->toScale(2);
                $expense = $expense->plus($netExpense)->toScale(2);
                $rows[] = [
                    'account_id' => $row['account_id'],
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'classification' => $row['classification'],
                    'income_bdt' => '0.00',
                    'expense_bdt' => (string) $netExpense,
                ];
            }
        }

        return [
            'rows' => $rows,
            'total_income_bdt' => (string) $income,
            'total_expense_bdt' => (string) $expense,
            'net_earnings_bdt' => (string) $income->minus($expense)->toScale(2),
        ];
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     assets_bdt: string,
     *     liabilities_bdt: string,
     *     equity_accounts_bdt: string,
     *     current_earnings_bdt: string,
     *     total_equity_bdt: string,
     *     financing_total_bdt: string,
     *     difference_bdt: string
     * }
     */
    public static function balanceSheet(array $accountsById, iterable $entries): array
    {
        $entryList = self::sortedEntries($entries);
        $trial = self::trialBalance($accountsById, $entryList);
        $pnl = self::profitAndLoss($accountsById, $entryList);

        $assets = BigDecimal::zero()->toScale(2);
        $liabilities = BigDecimal::zero()->toScale(2);
        $equity = BigDecimal::zero()->toScale(2);

        foreach ($trial['rows'] as $row) {
            $debit = BigDecimal::of($row['debit_balance_bdt'])->toScale(2);
            $credit = BigDecimal::of($row['credit_balance_bdt'])->toScale(2);
            if ($row['classification'] === LedgerAccountClass::Assets->value) {
                $assets = $assets->plus($debit->minus($credit))->toScale(2);
            } elseif ($row['classification'] === LedgerAccountClass::Liabilities->value) {
                $liabilities = $liabilities->plus($credit->minus($debit))->toScale(2);
            } elseif ($row['classification'] === LedgerAccountClass::Equity->value) {
                $equity = $equity->plus($credit->minus($debit))->toScale(2);
            }
        }

        $earnings = BigDecimal::of($pnl['net_earnings_bdt'])->toScale(2);
        $totalEquity = $equity->plus($earnings)->toScale(2);
        $financing = $liabilities->plus($totalEquity)->toScale(2);
        $difference = $assets->minus($financing)->toScale(2);

        return [
            'assets_bdt' => (string) $assets,
            'liabilities_bdt' => (string) $liabilities,
            'equity_accounts_bdt' => (string) $equity,
            'current_earnings_bdt' => (string) $earnings,
            'total_equity_bdt' => (string) $totalEquity,
            'financing_total_bdt' => (string) $financing,
            'difference_bdt' => (string) $difference,
        ];
    }

    /**
     * Reconcile combined net movement across designated Cash & Bank asset accounts
     * so internal cash-to-bank transfers show net change 0.00 on combined liquidity.
     *
     * @param  list<int>  $cashBankAccountIds
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{inflow_bdt: string, outflow_bdt: string, closing_bdt: string}
     */
    public static function cashBankSummary(array $cashBankAccountIds, array $accountsById, iterable $entries): array
    {
        $accountSet = self::validateCashBankAccountIds($cashBankAccountIds, $accountsById);

        $inflow = BigDecimal::zero()->toScale(2);
        $outflow = BigDecimal::zero()->toScale(2);

        foreach (self::sortedEntries($entries) as $entry) {
            $netEntryChange = BigDecimal::zero()->toScale(2);
            foreach ($entry->lines as $line) {
                if (! isset($accountSet[$line['account_id']])) {
                    continue;
                }
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $netEntryChange = $line['side'] === 'debit'
                    ? $netEntryChange->plus($amount)->toScale(2)
                    : $netEntryChange->minus($amount)->toScale(2);
            }
            if ($netEntryChange->isPositive()) {
                $inflow = $inflow->plus($netEntryChange)->toScale(2);
            } elseif ($netEntryChange->isNegative()) {
                $outflow = $outflow->plus($netEntryChange->abs())->toScale(2);
            }
        }

        return [
            'inflow_bdt' => (string) $inflow,
            'outflow_bdt' => (string) $outflow,
            'closing_bdt' => (string) $inflow->minus($outflow)->toScale(2),
        ];
    }

    /**
     * Classify and split net cash/bank movements per posted journal entry across Operating,
     * Investing, Financing and Pending (unclassified remainder), excluding internal transfers
     * and reversing prior splits when a linked reversal entry is posted.
     *
     * @param  list<int>  $cashBankAccountIds
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @param  array<int, array<string, string>>  $allocationsByEntry
     * @return array{
     *     inflow_bdt: string,
     *     outflow_bdt: string,
     *     net_cash_change_bdt: string,
     *     internal_transfer_count: int,
     *     entries: list<array{
     *         entry_id: int,
     *         entry_key: string,
     *         posting_date: string,
     *         kind: string,
     *         reverses_entry_id: ?int,
     *         source_type: string,
     *         source_id: string,
     *         inflow_bdt: string,
     *         outflow_bdt: string,
     *         net_change_bdt: string,
     *         portions: array<string, string>
     *     }>,
     *     categories: array<string, array{entry_count: int, inflow_bdt: string, outflow_bdt: string, net_bdt: string}>
     * }
     */
    public static function cashFlowStatement(
        array $cashBankAccountIds,
        array $accountsById,
        iterable $entries,
        array $allocationsByEntry = [],
    ): array {
        $accountSet = self::validateCashBankAccountIds($cashBankAccountIds, $accountsById);
        $ordered = self::sortedEntries($entries);
        $entriesById = [];
        foreach ($ordered as $entry) {
            $entriesById[$entry->entryId] = $entry;
        }
        foreach ($allocationsByEntry as $entryId => $alloc) {
            if (! is_int($entryId) || ! isset($entriesById[$entryId]) || $entriesById[$entryId]->kind !== 'posting') {
                throw new DomainException('Cash flow allocations must reference existing posted entries.');
            }
        }

        $inflow = BigDecimal::zero()->toScale(2);
        $outflow = BigDecimal::zero()->toScale(2);
        $internalTransferCount = 0;
        $portionsByPostingId = [];
        $entryRows = [];
        $categoryStats = [];
        foreach (self::ALL_CASH_FLOW_CATEGORIES as $category) {
            $categoryStats[$category] = [
                'entry_count' => 0,
                'inflow' => BigDecimal::zero()->toScale(2),
                'outflow' => BigDecimal::zero()->toScale(2),
                'net' => BigDecimal::zero()->toScale(2),
            ];
        }

        foreach ($ordered as $entry) {
            $netEntryChange = BigDecimal::zero()->toScale(2);
            $touchedCashBank = false;
            foreach ($entry->lines as $line) {
                if (! isset($accountSet[$line['account_id']])) {
                    continue;
                }
                $touchedCashBank = true;
                $amount = BigDecimal::of($line['amount_bdt'])->toScale(2);
                $netEntryChange = $line['side'] === 'debit'
                    ? $netEntryChange->plus($amount)->toScale(2)
                    : $netEntryChange->minus($amount)->toScale(2);
            }

            if ($netEntryChange->isZero()) {
                if (isset($allocationsByEntry[$entry->entryId]) && $allocationsByEntry[$entry->entryId] !== []) {
                    throw new DomainException('Zero-net-cash entries cannot carry cash flow allocations.');
                }
                if ($touchedCashBank) {
                    $internalTransferCount++;
                }

                continue;
            }

            if ($entry->kind === 'posting') {
                $magnitude = $netEntryChange->abs()->toScale(2);
                $isOutflow = $netEntryChange->isNegative();
                $rawAlloc = $allocationsByEntry[$entry->entryId] ?? [];
                if (! is_array($rawAlloc)) {
                    throw new DomainException('Invalid cash flow allocation map.');
                }
                $allocatedSum = BigDecimal::zero()->toScale(2);
                $signedPortions = ['operating' => '0.00', 'investing' => '0.00', 'financing' => '0.00', 'pending' => '0.00'];
                foreach ($rawAlloc as $category => $rawAmount) {
                    if (! is_string($category) || ! in_array($category, self::EXPLICIT_CASH_FLOW_CATEGORIES, true)) {
                        throw new DomainException('Unsupported cash flow category.');
                    }
                    $normalized = SupplierPaymentDocument::normalizeAmount($rawAmount);
                    $portion = BigDecimal::of($normalized)->toScale(2);
                    $allocatedSum = $allocatedSum->plus($portion)->toScale(2);
                    if ($allocatedSum->compareTo($magnitude) > 0) {
                        throw new DomainException('Cash flow category split exceeds the entry net cash movement.');
                    }
                    $signed = $isOutflow ? $portion->negated()->toScale(2) : $portion;
                    $signedPortions[$category] = (string) $signed;
                }
                $remainder = $magnitude->minus($allocatedSum)->toScale(2);
                $signedRemainder = $isOutflow ? $remainder->negated()->toScale(2) : $remainder;
                $signedPortions['pending'] = (string) $signedRemainder;
                $portionsByPostingId[$entry->entryId] = $signedPortions;
            } else {
                $originalPortions = $portionsByPostingId[$entry->reversesEntryId] ?? null;
                if ($originalPortions === null) {
                    throw new DomainException('Original posting cash flow portions missing for reversal.');
                }
                $signedPortions = [];
                foreach (self::ALL_CASH_FLOW_CATEGORIES as $category) {
                    $negated = BigDecimal::of($originalPortions[$category])->negated()->toScale(2);
                    $signedPortions[$category] = $negated->isZero() ? '0.00' : (string) $negated;
                }
            }

            if ($netEntryChange->isPositive()) {
                $inflow = $inflow->plus($netEntryChange)->toScale(2);
            } else {
                $outflow = $outflow->plus($netEntryChange->abs())->toScale(2);
            }

            foreach (self::ALL_CASH_FLOW_CATEGORIES as $category) {
                $value = BigDecimal::of($signedPortions[$category])->toScale(2);
                if ($value->isZero()) {
                    continue;
                }
                $categoryStats[$category]['entry_count']++;
                if ($value->isPositive()) {
                    $categoryStats[$category]['inflow'] = $categoryStats[$category]['inflow']->plus($value)->toScale(2);
                } else {
                    $categoryStats[$category]['outflow'] = $categoryStats[$category]['outflow']->plus($value->abs())->toScale(2);
                }
                $categoryStats[$category]['net'] = $categoryStats[$category]['net']->plus($value)->toScale(2);
            }

            $entryRows[] = [
                'entry_id' => $entry->entryId,
                'entry_key' => $entry->entryKey,
                'posting_date' => $entry->postingDate,
                'kind' => $entry->kind,
                'reverses_entry_id' => $entry->reversesEntryId,
                'source_type' => $entry->sourceType,
                'source_id' => $entry->sourceId,
                'inflow_bdt' => $netEntryChange->isPositive() ? (string) $netEntryChange : '0.00',
                'outflow_bdt' => $netEntryChange->isNegative() ? (string) $netEntryChange->abs()->toScale(2) : '0.00',
                'net_change_bdt' => (string) $netEntryChange,
                'portions' => $signedPortions,
            ];
        }

        $categoriesSummary = [];
        foreach (self::ALL_CASH_FLOW_CATEGORIES as $category) {
            $categoriesSummary[$category] = [
                'entry_count' => $categoryStats[$category]['entry_count'],
                'inflow_bdt' => (string) $categoryStats[$category]['inflow'],
                'outflow_bdt' => (string) $categoryStats[$category]['outflow'],
                'net_bdt' => (string) $categoryStats[$category]['net'],
            ];
        }

        return [
            'inflow_bdt' => (string) $inflow,
            'outflow_bdt' => (string) $outflow,
            'net_cash_change_bdt' => (string) $inflow->minus($outflow)->toScale(2),
            'internal_transfer_count' => $internalTransferCount,
            'entries' => $entryRows,
            'categories' => $categoriesSummary,
        ];
    }

    /**
     * Derive per-supplier Accounts Payable aging buckets (0-30, 31-60, 61-90, 91+ days)
     * as of the supplied cutoff date from posted GL entries.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     as_of_date: string,
     *     suppliers: array<int, array{
     *         supplier_id: int,
     *         0_30_bdt: string,
     *         31_60_bdt: string,
     *         61_90_bdt: string,
     *         91_plus_bdt: string,
     *         total_outstanding_bdt: string,
     *         bills: array<string, array{
     *             bill_date: string,
     *             age_days: int,
     *             bucket: string,
     *             billed_bdt: string,
     *             settled_bdt: string,
     *             outstanding_bdt: string
     *         }>
     *     }>,
     *     buckets: array{0_30_bdt: string, 31_60_bdt: string, 61_90_bdt: string, 91_plus_bdt: string},
     *     total_outstanding_bdt: string
     * }
     */
    public static function supplierPayableAging(string $asOfDate, array $accountsById, iterable $entries): array
    {
        $cutoff = SupplierPaymentDocument::validateCalendarDate($asOfDate);
        $allOrdered = self::sortedEntries($entries);
        $originalsById = [];
        foreach ($allOrdered as $entry) {
            $originalsById[$entry->entryId] = $entry;
        }
        foreach ($allOrdered as $entry) {
            if ($entry->kind === 'reversal' && $entry->postingDate < $originalsById[$entry->reversesEntryId]->postingDate) {
                throw new DomainException('Reversal date cannot precede original journal posting date.');
            }
        }

        $included = array_values(array_filter(
            $allOrdered,
            static fn (PostedJournalEntry $entry): bool => $entry->postingDate <= $cutoff,
        ));

        $supplierIds = [];
        $billDates = [];
        foreach ($included as $entry) {
            foreach ($entry->lines as $line) {
                if ($line['supplier_id'] === null) {
                    continue;
                }
                $supplierId = $line['supplier_id'];
                $supplierIds[$supplierId] = true;
                if ($entry->kind === 'posting' && $entry->sourceType === 'supplier_bill' && $line['bill_key'] !== null) {
                    $billDates[$supplierId][$line['bill_key']] = $entry->postingDate;
                }
            }
        }
        ksort($supplierIds, SORT_NUMERIC);

        $grandBuckets = [
            '0_30' => BigDecimal::zero()->toScale(2),
            '31_60' => BigDecimal::zero()->toScale(2),
            '61_90' => BigDecimal::zero()->toScale(2),
            '91_plus' => BigDecimal::zero()->toScale(2),
        ];
        $grandTotal = BigDecimal::zero()->toScale(2);
        $supplierRows = [];

        foreach (array_keys($supplierIds) as $supplierId) {
            $statement = self::supplierStatement($supplierId, $accountsById, $included);
            $buckets = [
                '0_30' => BigDecimal::zero()->toScale(2),
                '31_60' => BigDecimal::zero()->toScale(2),
                '61_90' => BigDecimal::zero()->toScale(2),
                '91_plus' => BigDecimal::zero()->toScale(2),
            ];
            $openBills = [];

            foreach ($statement['bills'] as $billKey => $billSummary) {
                $outstanding = BigDecimal::of($billSummary['outstanding_bdt'])->toScale(2);
                if ($outstanding->isZero()) {
                    continue;
                }
                $billDate = $billDates[$supplierId][$billKey] ?? null;
                if ($billDate === null || $billDate > $cutoff) {
                    throw new DomainException('Missing or future bill posting date for aging.');
                }
                $ageDays = (int) (new DateTimeImmutable($billDate.' 00:00:00 UTC'))
                    ->diff(new DateTimeImmutable($cutoff.' 00:00:00 UTC'))->days;
                $bucket = match (true) {
                    $ageDays <= 30 => '0_30',
                    $ageDays <= 60 => '31_60',
                    $ageDays <= 90 => '61_90',
                    default => '91_plus',
                };
                $buckets[$bucket] = $buckets[$bucket]->plus($outstanding)->toScale(2);
                $grandBuckets[$bucket] = $grandBuckets[$bucket]->plus($outstanding)->toScale(2);
                $grandTotal = $grandTotal->plus($outstanding)->toScale(2);
                $openBills[$billKey] = [
                    'bill_date' => $billDate,
                    'age_days' => $ageDays,
                    'bucket' => $bucket,
                    ...$billSummary,
                ];
            }

            if ($statement['closing_payable_bdt'] !== '0.00' || $openBills !== []) {
                $supplierRows[$supplierId] = [
                    'supplier_id' => $supplierId,
                    '0_30_bdt' => (string) $buckets['0_30'],
                    '31_60_bdt' => (string) $buckets['31_60'],
                    '61_90_bdt' => (string) $buckets['61_90'],
                    '91_plus_bdt' => (string) $buckets['91_plus'],
                    'total_outstanding_bdt' => $statement['closing_payable_bdt'],
                    'bills' => $openBills,
                ];
            }
        }

        return [
            'as_of_date' => $cutoff,
            'suppliers' => $supplierRows,
            'buckets' => [
                '0_30_bdt' => (string) $grandBuckets['0_30'],
                '31_60_bdt' => (string) $grandBuckets['31_60'],
                '61_90_bdt' => (string) $grandBuckets['61_90'],
                '91_plus_bdt' => (string) $grandBuckets['91_plus'],
            ],
            'total_outstanding_bdt' => (string) $grandTotal,
        ];
    }

    /**
     * Derive per-customer Accounts Receivable aging buckets (0-30, 31-60, 61-90, 91+ days)
     * as of the supplied cutoff date from posted GL entries.
     *
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @param  iterable<PostedJournalEntry>  $entries
     * @return array{
     *     as_of_date: string,
     *     customers: array<int, array{
     *         customer_id: int,
     *         0_30_bdt: string,
     *         31_60_bdt: string,
     *         61_90_bdt: string,
     *         91_plus_bdt: string,
     *         total_outstanding_bdt: string,
     *         invoices: array<string, array{
     *             invoice_date: string,
     *             age_days: int,
     *             bucket: string,
     *             invoiced_bdt: string,
     *             settled_bdt: string,
     *             outstanding_bdt: string
     *         }>
     *     }>,
     *     buckets: array{0_30_bdt: string, 31_60_bdt: string, 61_90_bdt: string, 91_plus_bdt: string},
     *     total_outstanding_bdt: string
     * }
     */
    public static function customerReceivableAging(string $asOfDate, array $accountsById, iterable $entries): array
    {
        $cutoff = SupplierPaymentDocument::validateCalendarDate($asOfDate);
        $allOrdered = self::sortedEntries($entries);
        $originalsById = [];
        foreach ($allOrdered as $entry) {
            $originalsById[$entry->entryId] = $entry;
        }
        foreach ($allOrdered as $entry) {
            if ($entry->kind === 'reversal' && $entry->postingDate < $originalsById[$entry->reversesEntryId]->postingDate) {
                throw new DomainException('Reversal date cannot precede original journal posting date.');
            }
        }

        $included = array_values(array_filter(
            $allOrdered,
            static fn (PostedJournalEntry $entry): bool => $entry->postingDate <= $cutoff,
        ));

        $customerIds = [];
        $invoiceDates = [];
        foreach ($included as $entry) {
            foreach ($entry->lines as $line) {
                if ($line['customer_id'] === null) {
                    continue;
                }
                $customerId = $line['customer_id'];
                $customerIds[$customerId] = true;
                if ($entry->kind === 'posting' && $entry->sourceType === 'sales_invoice' && $line['invoice_key'] !== null) {
                    $invoiceDates[$customerId][$line['invoice_key']] = $entry->postingDate;
                }
                if ($entry->kind === 'posting' && $entry->sourceType === 'customer_opening_balance' && $line['invoice_key'] === null) {
                    $invoiceDates[$customerId][$entry->sourceId] = $entry->postingDate;
                }
            }
        }
        ksort($customerIds, SORT_NUMERIC);

        $grandBuckets = [
            '0_30' => BigDecimal::zero()->toScale(2),
            '31_60' => BigDecimal::zero()->toScale(2),
            '61_90' => BigDecimal::zero()->toScale(2),
            '91_plus' => BigDecimal::zero()->toScale(2),
        ];
        $grandTotal = BigDecimal::zero()->toScale(2);
        $customerRows = [];

        foreach (array_keys($customerIds) as $customerId) {
            $statement = self::customerStatement($customerId, $accountsById, $included);
            $buckets = [
                '0_30' => BigDecimal::zero()->toScale(2),
                '31_60' => BigDecimal::zero()->toScale(2),
                '61_90' => BigDecimal::zero()->toScale(2),
                '91_plus' => BigDecimal::zero()->toScale(2),
            ];
            $openInvoices = [];

            foreach ($statement['invoices'] as $invoiceKey => $invoiceSummary) {
                $outstanding = BigDecimal::of($invoiceSummary['outstanding_bdt'])->toScale(2);
                if ($outstanding->isZero()) {
                    continue;
                }
                $invoiceDate = $invoiceDates[$customerId][$invoiceKey] ?? null;
                if ($invoiceDate === null || $invoiceDate > $cutoff) {
                    throw new DomainException('Missing or future invoice posting date for aging.');
                }
                $ageDays = (int) (new DateTimeImmutable($invoiceDate.' 00:00:00 UTC'))
                    ->diff(new DateTimeImmutable($cutoff.' 00:00:00 UTC'))->days;
                $bucket = match (true) {
                    $ageDays <= 30 => '0_30',
                    $ageDays <= 60 => '31_60',
                    $ageDays <= 90 => '61_90',
                    default => '91_plus',
                };
                $buckets[$bucket] = $buckets[$bucket]->plus($outstanding)->toScale(2);
                $grandBuckets[$bucket] = $grandBuckets[$bucket]->plus($outstanding)->toScale(2);
                $grandTotal = $grandTotal->plus($outstanding)->toScale(2);
                $openInvoices[$invoiceKey] = [
                    'invoice_date' => $invoiceDate,
                    'age_days' => $ageDays,
                    'bucket' => $bucket,
                    ...$invoiceSummary,
                ];
            }

            if ($statement['closing_receivable_bdt'] !== '0.00' || $openInvoices !== []) {
                $customerRows[$customerId] = [
                    'customer_id' => $customerId,
                    '0_30_bdt' => (string) $buckets['0_30'],
                    '31_60_bdt' => (string) $buckets['31_60'],
                    '61_90_bdt' => (string) $buckets['61_90'],
                    '91_plus_bdt' => (string) $buckets['91_plus'],
                    'total_outstanding_bdt' => $statement['closing_receivable_bdt'],
                    'invoices' => $openInvoices,
                ];
            }
        }

        return [
            'as_of_date' => $cutoff,
            'customers' => $customerRows,
            'buckets' => [
                '0_30_bdt' => (string) $grandBuckets['0_30'],
                '31_60_bdt' => (string) $grandBuckets['31_60'],
                '61_90_bdt' => (string) $grandBuckets['61_90'],
                '91_plus_bdt' => (string) $grandBuckets['91_plus'],
            ],
            'total_outstanding_bdt' => (string) $grandTotal,
        ];
    }

    /**
     * @param  list<int>  $cashBankAccountIds
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @return array<int, true>
     */
    private static function validateCashBankAccountIds(array $cashBankAccountIds, array $accountsById): array
    {
        if ($cashBankAccountIds === [] || ! array_is_list($cashBankAccountIds)) {
            throw new DomainException('Provide at least one cash or bank ledger account ID.');
        }
        $accountSet = [];
        foreach ($cashBankAccountIds as $id) {
            if (! is_int($id) || $id < 1 || isset($accountSet[$id])) {
                throw new DomainException('Invalid or duplicate cash/bank ledger account ID.');
            }
            $meta = self::requireAccount($accountsById, $id);
            if ($meta['classification'] !== LedgerAccountClass::Assets) {
                throw new DomainException('Cash and bank accounts must belong to the assets classification.');
            }
            $accountSet[$id] = true;
        }

        return $accountSet;
    }

    /**
     * @param  iterable<PostedJournalEntry>  $entries
     * @return list<PostedJournalEntry>
     */
    private static function sortedEntries(iterable $entries): array
    {
        $list = [];
        $seenIds = [];
        $reversedOriginals = [];

        foreach ($entries as $entry) {
            if (! $entry instanceof PostedJournalEntry) {
                throw new DomainException('All ledger entries must be PostedJournalEntry instances.');
            }
            if (isset($seenIds[$entry->entryId])) {
                throw new DomainException('Duplicate journal entry ID in ledger set.');
            }
            $seenIds[$entry->entryId] = $entry;
            $list[] = $entry;
        }

        usort($list, static fn (PostedJournalEntry $left, PostedJournalEntry $right): int => $left->entryId <=> $right->entryId);

        foreach ($list as $entry) {
            if ($entry->kind === 'reversal') {
                $originalId = $entry->reversesEntryId;
                if ($originalId === null || ! isset($seenIds[$originalId])) {
                    throw new DomainException('Reversal journal entry references an unknown original entry.');
                }
                if (isset($reversedOriginals[$originalId])) {
                    throw new DomainException('A journal entry cannot be reversed more than once.');
                }
                $original = $seenIds[$originalId];
                if ($original->kind !== 'posting'
                    || $original->sourceType !== $entry->sourceType
                    || $original->sourceId !== $entry->sourceId
                    || $original->balancedTotalBdt !== $entry->balancedTotalBdt) {
                    throw new DomainException('Reversal entry metadata does not match original posting.');
                }
                $reversedOriginals[$originalId] = $entry->entryId;
            }
        }

        return $list;
    }

    /**
     * @param  array<int, array{code: string, name: string, classification: LedgerAccountClass|string}>  $accountsById
     * @return array{code: string, name: string, classification: LedgerAccountClass}
     */
    private static function requireAccount(array $accountsById, int $accountId): array
    {
        $meta = $accountsById[$accountId] ?? null;
        if (! is_array($meta) || ! is_string($meta['code'] ?? null) || ! is_string($meta['name'] ?? null)) {
            throw new DomainException('Unknown ledger account in report.');
        }
        $class = $meta['classification'] ?? null;
        if (is_string($class)) {
            $class = LedgerAccountClass::tryFrom($class);
        }
        if (! $class instanceof LedgerAccountClass) {
            throw new DomainException('Invalid ledger account classification.');
        }

        return ['code' => $meta['code'], 'name' => $meta['name'], 'classification' => $class];
    }

    private static function balanceSide(BigDecimal $netDebit): string
    {
        if ($netDebit->isPositive()) {
            return 'debit';
        }
        if ($netDebit->isNegative()) {
            return 'credit';
        }

        return 'zero';
    }
}
