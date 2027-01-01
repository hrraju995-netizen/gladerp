<?php

namespace Tests\Unit;

use App\FinancialPostingAuthorization;
use App\GoodsReceiptReversal;
use App\Http\TradeOrderController;
use App\Models\User;
use App\OrderApprovalState;
use App\PostedJournalEntry;
use App\StockMovementKind;
use App\StockPostingAuthorization;
use App\StockPostingRequest;
use App\TradeFulfilmentDraft;
use App\TradeFulfilmentDraftService;
use App\TradeFulfilmentVersionConflict;
use App\TradeOrderDocument;
use App\TradeOrderInput;
use App\TradeOrderKind;
use App\TradeOrderService;
use App\VerifiedMfaSession;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use Illuminate\Database\Query\Processors\Processor;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Mocked connection only: never establishes PDO, starts a real transaction or executes SQL. */
class TradeOrderPersistenceBoundaryTest extends TestCase
{
    private const ORDER = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const LINE = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const SECOND_LINE = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    private const BILL = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private const SECOND_RECEIPT = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

    public function test_replacement_choices_are_scoped_to_one_owned_approved_unposted_bill(): void
    {
        foreach (['only', 'shared', 'empty', 'posted', 'other', 'multiple', 'draft', 'missing'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'choices_'.$case);
            $result = $service->receiptReplacements($request, self::ORDER, self::LINE);
            $this->assertSame(self::LINE, $result['receipt_key']);
            $this->assertSame(in_array($case, ['only', 'shared', 'empty'], true), $result['eligible']);
            $this->assertSame(in_array($case, ['only', 'empty'], true), $result['required']);
            $this->assertSame(in_array($case, ['only', 'shared'], true) ? [self::SECOND_LINE] : [], array_column($result['options'], 'allocation_key'));
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_replacement_preview_keeps_other_receipts_and_rounds_only_the_bill_total(): void
    {
        foreach (['only' => ['100.01', '120.00', '19.99'], 'shared' => ['130.01', '150.01', '20.00']] as $case => $expected) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'choices_'.$case);
            $result = $service->receiptReplacements($request, self::ORDER, self::LINE);
            $original = $result['original'];
            $choice = $result['options'][0];
            $this->assertSame($expected, [$original['goods_total_bdt'], $choice->goods_total_bdt, $choice->change_bdt]);
            $this->assertSame(['100', '0.005'], array_column($original['items'], 'amount_bdt'));
            $this->assertSame('Paper', $original['items'][0]['name']);
            $this->assertSame(['code' => 'P2', 'name' => 'Ink', 'unit' => 'bottle', 'quantity' => '3',
                'unit_price_bdt' => '40.00', 'amount_bdt' => '120'], $choice->items[0]);
            $this->assertSame([], $trace->writes);
        }
        [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'choices_changed');
        $this->expectException(RuntimeException::class);
        $service->receiptReplacements($request, self::ORDER, self::LINE);
    }

    public function test_replacement_payable_uses_verified_charges_and_keeps_missing_payables_unknown(): void
    {
        foreach (['only' => [null, null], 'deduct' => ['100.01', '120.00'], 'add' => ['104.01', '124.00']] as $mode => $expected) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'choices_'.$mode);
            $result = $service->receiptReplacements($request, self::ORDER, self::LINE);
            $charges = $result['original']['charges'];
            $this->assertSame($expected, [$charges['payable_bdt'] ?? null, $result['options'][0]->projected_payable_bdt]);
            if ($charges !== null) {
                $this->assertSame($mode, $charges['ait_sign']);
                $this->assertSame('5.00', $charges['vat_tax_bdt']);
                $this->assertArrayNotHasKey('approved_bill_hash', $charges);
            }
            $this->assertSame([], $trace->writes);
        }
        foreach (['stale', 'wrong_total', 'wrong_goods'] as $mode) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'choices_'.$mode);
            try {
                $service->receiptReplacements($request, self::ORDER, self::LINE);
                $this->fail('Expected an inconsistent payable to be rejected.');
            } catch (RuntimeException $error) {
                $this->assertSame('Receipt replacements are unavailable.', $error->getMessage());
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_bill_selection_prices_only_reviewed_allocations_and_withholds_partial_subtotals(): void
    {
        foreach (['browse', 'review', 'two_halves', 'half_paisa', 'below_half', 'unpriced', 'unavailable'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'bill_selection_'.$case);
            $selected = $case === 'browse' ? [] : [self::LINE, self::SECOND_LINE];
            $selection = $service->billSelection($request, self::ORDER, $selected);
            $this->assertSame($selected !== [], $selection['review']);
            $this->assertSame(! in_array($case, ['browse', 'unavailable'], true), $selection['valid']);
            [$exact, $rounded] = match ($case) {
                'review' => ['10.005000000001', '10.01'],
                'two_halves' => ['20.01', '20.01'],
                'half_paisa' => ['10.005', '10.01'],
                'below_half' => ['10.004999999999', '10.00'],
                default => [null, null],
            };
            $this->assertSame($exact, $selection['unrounded_subtotal_bdt']);
            $this->assertSame($rounded, $selection['goods_subtotal_bdt']);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_saved_bill_directory_pages_headers_scoped_to_actor_warehouse_and_order(): void
    {
        foreach ([1, 2] as $page) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'bill_directory_'.$page);
            $listing = $service->listOwnSupplierBillDrafts($request, self::ORDER, $page);
            $this->assertSame($page, $listing['page']);
            $this->assertSame($page === 1, $listing['has_more']);
            $this->assertCount($page === 1 ? 25 : 0, $listing['rows']);
            if ($page === 1) {
                $this->assertSame('0026', $listing['rows'][0]->invoice_number);
                $this->assertSame('2026-01-01', $listing['rows'][0]->invoice_date);
                $this->assertNull($listing['rows'][1]->invoice_number);
                $this->assertNull($listing['rows'][1]->invoice_date);
                $this->assertSame(['approved', 'submitted', 'draft'], $listing['rows']->pluck('state')->unique()->values()->all());
            }
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_invoice_reference_create_replay_and_conflicts_keep_the_original_identity(): void
    {
        foreach (['new' => 201, 'retry' => 200, 'different_date' => 409, 'other_bill' => 409, 'inaccessible' => 404] as $case => $status) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'invoice_ref_'.$case);
            $result = $service->recordSupplierInvoice($request, self::ORDER, self::BILL, ' 0017 ', '2026-12-08');
            $this->assertSame($status, $result['status']);
            $this->assertCount($case === 'inaccessible' ? 0 : 1, $trace->writes);
            if ($case !== 'inaccessible') {
                $this->assertStringContainsString('on conflict do nothing', $trace->writes[0]);
                $this->assertContains('0017', $trace->invoiceBindings);
            }
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_corrected_charges_are_bound_to_review_and_activated_only_on_independent_approval(): void
    {
        $fields = ['bill_key' => self::BILL, 'goods_subtotal_bdt' => '9007199254740993.01', 'discount_bdt' => '10.00',
            'vat_tax_bdt' => '5.00', 'ait_sign' => 'deduct', 'ait_bdt' => '2.00', 'freight_bdt' => '4.00',
            'freight_treatment' => 'expense_or_income', 'other_charges_bdt' => '1.00', 'printed_total_basis' => 'gross_document',
            'printed_total_bdt' => '9007199254740993.01'];
        foreach (['swap_save', 'swap_changed'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_undo_shared_draft_review_'.$case);
            try {
                $service->reverseGoodsReceipt($request, self::ORDER, self::LINE, self::SECOND_LINE, 'Incorrect receipt', self::ORDER, $fields);
                $this->assertSame('swap_save', $case);
                $stored = $trace->reset[6];
                $this->assertSame($trace->draftAudit[self::BILL]['correction']['charges'], json_decode($stored, true));
                $this->assertContains('purchase.bills.determine_charges', $trace->abilities);
                $this->assertStringNotContainsString('insert into "supplier_bill_payables"', implode(' ', $trace->writes));
            } catch (RuntimeException $e) {
                $this->assertSame('swap_changed', $case, $trace->failure ?? $e->getMessage());
                $this->assertSame(['threw'], $trace->transactions);
            }
        }
        foreach (['preview', 'submit', 'changed', 'approve', 'failed'] as $case) {
            $action = in_array($case, ['preview', 'submit'], true) ? 'submit' : 'approve';
            $mode = $action === 'submit' ? 'bill_lookup_found' : 'bill_lookup_independent';
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode, activation: in_array($case, ['approve', 'failed'], true));
            $trace->failActivation = $case === 'failed';
            $trace->correction = $case === 'changed' ? str_replace('"deduct"', '"add"', $stored) : $stored;
            if ($case === 'changed') {
                $trace->correction = str_replace('"printed_total_bdt":"9007199254740993.01"', '"printed_total_bdt":"9007199254740995.01"', $trace->correction);
            }
            $trace->submittedHash = $hash ?? null;
            try {
                $result = $service->reviewSupplierBill($request, self::ORDER, self::BILL, $action, $hash ?? null);
                $this->assertNotSame('failed', $case);
                $this->assertSame($case === 'changed' ? 409 : 200, $result['status']);
                $this->assertCount(match ($case) {
                    'approve' => 2, 'submit' => 1, default => 0
                }, $trace->writes);
                if ($case === 'preview') {
                    $hash = $result['hash'];
                }
                if ($case === 'approve') {
                    $this->assertContains($hash, $trace->activated);
                    $this->assertContains('9007199254740991.01', $trace->activated);
                    $this->assertSame('9007199254740991.01', $result['corrected_payable']);
                }
            } catch (RuntimeException $e) {
                $this->assertSame('failed', $case, $trace->failure ?? $e->getMessage());
                $this->assertSame(['threw'], $trace->transactions);
            }
        }
    }

    public function test_bill_submission_requires_the_reviewed_contents_and_an_independent_approver(): void
    {
        [$previewService, $previewRequest, $previewTrace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'bill_lookup_found');
        $preview = $previewService->reviewSupplierBill($previewRequest, self::ORDER, self::BILL, 'submit');
        $this->assertSame(200, $preview['status']);
        $this->assertSame([], $previewTrace->writes);
        foreach ([
            ['bill_lookup_found', 'submit', $preview['hash'], 200],
            ['bill_lookup_found', 'submit', str_repeat('0', 64), 409],
            ['bill_lookup_unpriced_first', 'submit', $preview['hash'], 409],
            ['bill_lookup_self', 'approve', $preview['hash'], 403],
            ['bill_lookup_found', 'approve', $preview['hash'], 404],
            ['bill_lookup_independent', 'approve', str_repeat('a', 64), 409],
            ['bill_lookup_independent', 'approve', $preview['hash'], 200],
        ] as [$mode, $action, $hash, $status]) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            $trace->submittedHash = $preview['hash'];
            $result = $service->reviewSupplierBill($request, self::ORDER, self::BILL, $action, $hash);
            $this->assertSame($status, $result['status']);
            $this->assertCount($status === 200 ? 1 : 0, $trace->writes);
            if ($status === 200) {
                $this->assertSame($action === 'submit' ? 'submitted' : 'approved', $result['state']);
            }
            $this->assertSame(array_fill(0, 2, 'purchase.fulfilments.'.$action.'_bill'), $trace->abilities);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_saved_bill_lookup_requires_visible_header_anchor_and_complete_receipt_links(): void
    {
        foreach (['found', 'unpriced_first', 'unpriced_last', 'absent', 'outside_order', 'partial', 'missing_items'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'bill_lookup_'.$case);
            try {
                $saved = $service->findOwnSupplierBillDraft($request, self::ORDER, self::BILL);
                $this->assertNotContains($case, ['partial', 'missing_items']);
                if (in_array($case, ['found', 'unpriced_first', 'unpriced_last'], true)) {
                    $this->assertSame(self::BILL, $saved['header']->bill_key);
                    $this->assertSame($case === 'found' ? '0017' : null, $saved['invoice']?->invoice_number);
                    $this->assertSame([self::ORDER, self::SECOND_RECEIPT], $saved['items']->pluck('receipt_key')->all());
                    $this->assertSame([$case === 'unpriced_first' ? null : '1.000000', $case === 'unpriced_last' ? null : '0.000001'],
                        $saved['items']->pluck('unit_price_bdt')->all());
                    $this->assertSame([self::LINE, self::SECOND_LINE], $saved['rows']->pluck('allocation_key')->all());
                    $this->assertSame([$case === 'unpriced_first' ? null : '9007199254740993.005',
                        $case === 'unpriced_last' ? null : '0.005000000001'], $saved['rows']->pluck('unrounded_amount_bdt')->all());
                    $this->assertSame($case === 'found' ? '9007199254740993.010000000001' : null, $saved['unrounded_subtotal_bdt']);
                    $this->assertSame($case === 'found' ? '9007199254740993.01' : null, $saved['goods_subtotal_bdt']);
                    $this->assertNull($saved['payable']);
                } else {
                    $this->assertNull($saved);
                }
            } catch (RuntimeException $error) {
                $this->assertContains($case, ['partial', 'missing_items']);
                $this->assertSame('Saved supplier bill draft is unavailable.', $error->getMessage());
            }
            $this->assertCount($case === 'absent' ? 0 : 1, array_filter($trace->reads,
                static fn (array $read): bool => str_contains($read['sql'], 'join "supplier_bill_draft_receipts"')));
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_approved_bills_do_not_infer_payable_and_determination_persists_only_confirmed_exact_matches(): void
    {
        [$approvedLookupService, $approvedLookupRequest, $approvedLookupTrace] = $this->fulfilmentFixture(
            TradeOrderKind::Purchase,
            'bill_payable_existing_approved',
        );
        $previouslyApproved = $approvedLookupService->findOwnSupplierBillDraft($approvedLookupRequest, self::ORDER, self::BILL);
        $this->assertSame('approved', $previouslyApproved['header']->state);
        $this->assertSame('1000.004', $previouslyApproved['unrounded_subtotal_bdt']);
        $this->assertSame('1000.00', $previouslyApproved['goods_subtotal_bdt']);
        $this->assertNull($previouslyApproved['payable']);
        $this->assertSame([], $approvedLookupTrace->writes);
        $this->assertSame([], $approvedLookupTrace->unexpected);

        $noCharges = [
            'discount' => 'none',
            'vat_tax' => 'none',
            'ait' => 'none',
            'freight' => 'none',
            'other_charges' => 'none',
        ];

        foreach ([
            'exact' => ['1000.00', $noCharges, 201, 1, '1000.00', '0.00'],
            'replay' => ['1000.00', $noCharges, 200, 0, '1000.00', '0.00'],
            'mismatch' => ['1000.01', $noCharges, 409, 0, null, '0.01'],
            'unknown_charges' => ['1000.00', [...$noCharges, 'ait' => 'unknown'], 409, 0, null, '0.00'],
            'deferred_charges' => ['1000.00', [...$noCharges, 'freight' => 'present'], 409, 0, null, '0.00'],
            'unapproved' => ['1000.00', $noCharges, 409, 0, null, null],
            'stale_hash' => ['1000.00', $noCharges, 409, 0, null, null],
        ] as $case => [$printedTotal, $charges, $expectedStatus, $expectedWrites, $expectedPayable, $expectedDifference]) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'bill_payable_'.$case);
            $result = $service->determineSupplierBillPayable($request, self::ORDER, self::BILL, $printedTotal, $charges);
            $this->assertSame($expectedStatus, $result['status'], $case);
            $this->assertCount($expectedWrites, $trace->writes, $case);
            $this->assertSame(['purchase.fulfilments.determine_bill_payable', 'purchase.fulfilments.determine_bill_payable'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if ($expectedWrites === 1) {
                $this->assertStringContainsString('insert into "supplier_bill_payables"', $trace->writes[0]);
                $this->assertStringContainsString('on conflict do nothing', $trace->writes[0]);
                $this->assertContains('1000.00', $trace->payableBindings);
            }
            if (isset($result['payable_evaluation'])) {
                $this->assertSame($expectedPayable, $result['payable_evaluation']->payableBdt, $case);
                $this->assertSame($expectedDifference, $result['payable_evaluation']->differenceBdt, $case);
            }
            if (in_array($case, ['exact', 'replay'], true)) {
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame('1000.00', $result['saved']['payable']->payable_bdt);
            }
        }
    }

    public function test_bill_assembly_creates_once_and_keeps_failed_writes_inside_the_transaction(): void
    {
        foreach (['create', 'replay', 'selection_conflict', 'missing', 'same_receipt', 'link_failure'] as $scenario) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'assemble_'.$scenario);
            $result = null;
            try {
                $result = $service->assembleSupplierBillDraft($request, self::ORDER, self::BILL, [self::SECOND_LINE, self::LINE]);
            } catch (RuntimeException $error) {
                $this->assertSame('Supplier bill draft was not confirmed. Reconcile using its original key.', $error->getMessage());
            }
            $success = in_array($scenario, ['create', 'replay'], true);
            $this->assertSame($success ? ['bill_key' => self::BILL, 'allocation_keys' => [self::LINE, self::SECOND_LINE],
                'replayed' => $scenario === 'replay'] : null, $result);
            $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions);
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            if (in_array($scenario, ['create', 'link_failure'], true)) {
                $this->assertCount(2, $trace->writes);
                $this->assertStringContainsString('insert into "supplier_bill_drafts"', $trace->writes[0]);
                $this->assertStringContainsString('insert into "supplier_bill_draft_receipts"', $trace->writes[1]);
                $this->assertSame([self::LINE, self::BILL, self::ORDER, self::SECOND_LINE, self::BILL, self::SECOND_RECEIPT], $trace->linkBindings);
            } else {
                $this->assertSame([], $trace->writes);
            }
        }
    }

    public function test_goods_receipt_reversal_is_atomic_and_refuses_dependent_transactions(): void
    {
        foreach (['fresh', 'unbilled', 'replay', 'conflict', 'shared_unpriced', 'shared_mismatch', 'shared_draft_approved', 'shared_draft_other', 'shared_missing', 'shared_settled', 'settled', 'returned', 'later', 'short', 'tampered', 'closed', 'journal_failure', 'audit_failure', 'bad_stock', 'already_reversed'] as $case) {
            [$service,$request,$trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_undo_'.$case);
            try {
                $result = $service->reverseGoodsReceipt($request, self::ORDER, self::LINE, self::SECOND_LINE, 'Incorrect receipt');
                $this->assertContains($case, ['fresh', 'replay', 'unbilled', 'already_reversed']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertSame(in_array($case, ['fresh', 'replay'], true) ? [self::BILL => 112] : [], $result['journal_ids']);
                $this->assertCount(match ($case) {
                    'fresh' => 4,'replay' => 0,default => 2
                }, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame(GoodsReceiptReversal::STOCK, $trace->ledgerRows[0]['source_type']);
                    $this->assertSame('issue', $trace->ledgerRows[0]['kind']);
                    $this->assertSame('3.000000', $trace->ledgerRows[0]['on_hand_after']);
                }
                if ($case === 'fresh') {
                    $this->assertSame([12, '150.00', 'credit', 210, '150.00', self::BILL, 'debit', 5], $trace->billCorrection);
                }
            } catch (RuntimeException $e) {
                $this->assertNotContains($case, ['fresh', 'unbilled', 'replay', 'already_reversed'], $case.($trace->failure ?? ''));
                $this->assertCount(match ($case) {
                    'journal_failure' => 3,'audit_failure' => 4,default => 0
                }, $trace->writes, $case);
            }
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['accounting.journals.reverse', 'purchase.fulfilments.post', 'purchase.fulfilments.post', 'accounting.journals.reverse'], $trace->abilities);
        }
    }

    public function test_approved_bill_correction_invalidates_review_and_payable_without_posting(): void
    {
        foreach (['reset', 'priced', 'mismatch', 'journal', 'only', 'swap', 'unavailable', 'forbidden'] as $case) {
            [$service,$request,$trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_undo_shared_draft_review_'.$case);
            $replacement = in_array($case, ['swap', 'unavailable'], true) ? self::ORDER : null;
            try {
                $result = $service->reverseGoodsReceipt($request, self::ORDER, self::LINE, self::SECOND_LINE, 'Incorrect receipt', $replacement);
                $this->assertContains($case, ['reset', 'priced', 'swap']);
                $this->assertSame([], $result['journal_ids']);
                $this->assertSame([self::BILL], $result['detached_bill_keys']);
                $this->assertSame([self::BILL => $replacement ? self::ORDER : self::SECOND_LINE], $result['review_orders']);
                $this->assertContains('purchase.fulfilments.return_bill', $trace->abilities);
                $this->assertSame(['draft', null, null, null, null, null], array_slice($trace->reset, 0, 6));
                $this->assertContains('approved', $trace->reset);
                $audit = $trace->draftAudit[self::BILL];
                $this->assertSame(13, $audit['approved_by']);
                $this->assertSame('approved', $audit['state']);
                $this->assertSame($replacement, $audit['replacement_allocation_key']);
                $this->assertCount($case === 'reset' ? 4 : 5, $trace->writes);
                if ($case === 'priced') {
                    $this->assertSame([self::BILL, str_repeat('a', 64)], $trace->invalidated);
                    $this->assertSame('150.00', $audit['prior_payable']['payable_bdt']);
                }
                if ($case === 'swap') {
                    $this->assertSame([self::BILL, self::SECOND_RECEIPT, self::ORDER], $trace->replacement);
                }
            } catch (RuntimeException $error) {
                $this->assertContains($case, ['mismatch', 'journal', 'only', 'unavailable', 'forbidden'], $trace->failure ?? $case);
                $this->assertSame(['threw'], $trace->transactions);
                $this->assertSame([], $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_unposted_shared_bill_detaches_only_the_incorrect_receipt_and_resets_submission(): void
    {
        foreach (['open', 'submitted', 'payable', 'denied', 'stale', 'failed', 'replay'] as $case) {
            [$service,$request,$trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_undo_shared_draft_'.$case);
            try {
                $result = $service->reverseGoodsReceipt($request, self::ORDER, self::LINE, self::SECOND_LINE, 'Incorrect receipt');
                $this->assertContains($case, ['open', 'submitted', 'replay']);
                $this->assertSame([], $result['journal_ids']);
                $this->assertSame([self::BILL], $result['detached_bill_keys']);
                $this->assertSame($case === 'replay', $result['replayed']);
                $this->assertCount(match ($case) {
                    'open' => 3,'submitted' => 4,default => 0
                }, $trace->writes);
                if ($case !== 'replay') {
                    $this->assertSame([self::BILL, self::LINE, self::SECOND_LINE], $trace->detached);
                    $this->assertSame(self::SECOND_LINE, $trace->draftAudit[self::BILL]['allocation_key']);
                    $this->assertSame($case === 'submitted' ? 'submitted' : 'draft', $trace->draftAudit[self::BILL]['state']);
                    $this->assertCount(1, $trace->ledgerRows);
                    $this->assertContains('purchase.fulfilments.allocate_bill', $trace->abilities);
                }
                if ($case === 'submitted') {
                    $this->assertContains('purchase.fulfilments.submit_bill', $trace->abilities);
                    $this->assertSame(['draft', null, null, null], array_slice($trace->reset, 0, 4));
                    $this->assertSame(str_repeat('a', 64), $trace->draftAudit[self::BILL]['submitted_hash']);
                }
            } catch (RuntimeException $error) {
                $this->assertContains($case, ['payable', 'denied', 'stale', 'failed'], $trace->failure ?? $case);
                $this->assertSame(['threw'], $trace->transactions);
                $this->assertCount(match ($case) {
                    'stale' => 1,'failed' => 3,default => 0
                }, $trace->writes);
            }
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_shared_bill_reversal_only_debits_the_selected_receipt_and_preserves_later_receipts(): void
    {
        foreach (['shared', 'shared_last', 'shared_replay'] as $case) {
            [$service,$request,$trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_undo_'.$case);
            try {
                $result = $service->reverseGoodsReceipt($request, self::ORDER, self::LINE, self::SECOND_LINE, 'Incorrect receipt');
            } catch (RuntimeException $error) {
                $this->fail($trace->failure ?? $error->getMessage());
            }
            $this->assertSame([self::BILL => 112], $result['journal_ids']);
            if ($case === 'shared_replay') {
                $this->assertTrue($result['replayed']);
                $this->assertSame([], $trace->writes);

                continue;
            }
            $this->assertFalse($result['replayed']);
            $this->assertCount(4, $trace->writes);
            $this->assertSame([210, '50.00', 'debit', 12, '50.00', null, 'credit', null], $trace->billCorrection);
            $this->assertSame([self::BILL, 5], $trace->adjustmentScope);
            $this->assertSame('5.000000', $trace->ledgerRows[0]['on_hand_after']);
            $this->assertSame(self::LINE, $trace->ledgerRows[0]['source_id']);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_goods_receipt_batch_checks_capacity_replay_and_all_writes_in_one_callback(): void
    {
        foreach (['post_fresh', 'post_new_product', 'post_replay', 'post_partial_replay', 'post_excess', 'post_second_line_failure', 'post_audit_failure',
            'post_changed_quantity', 'post_changed_product', 'post_changed_warehouse', 'post_changed_actor', 'post_changed_kind'] as $mode) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            $plan = null;
            try {
                $plan = $service->postGoodsReceipt($request, self::ORDER, self::LINE, 3);
            } catch (RuntimeException $exception) {
                $this->assertSame('Goods Receipt posting was not confirmed. Reconcile the original receipt.', $exception->getMessage());
            }
            $success = in_array($mode, ['post_fresh', 'post_new_product', 'post_replay'], true);
            $this->assertSame($success, $plan !== null, $mode);
            $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions);
            $this->assertSame([], $trace->unexpected);
            if (str_starts_with($mode, 'post_changed_')) {
                $this->assertSame([], array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'SUM(quantity)::text AS total')));
            }
            $this->assertSame(['purchase.fulfilments.post', 'purchase.fulfilments.post'], $trace->abilities);
            $this->assertSame([self::LINE, self::SECOND_LINE], $trace->authorizedLines);
            $this->assertCount(match ($mode) {
                'post_fresh', 'post_new_product', 'post_audit_failure' => 3,
                'post_second_line_failure' => 2,
                default => 0,
            }, $trace->writes);
            $balanceReads = array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'AS balance'));
            $this->assertCount($trace->writes === [] ? 0 : 1, $balanceReads, $mode);
            if ($trace->writes !== []) {
                foreach ($trace->ledgerRows as $index => $row) {
                    $this->assertSame([self::LINE, self::SECOND_LINE][$index], $row['source_line']);
                    $this->assertSame('1.000000', $row['quantity']);
                    $newProduct = $mode === 'post_new_product' && $index === 1;
                    $this->assertSame($newProduct ? 8 : 7, $row['product_id']);
                    $this->assertSame($newProduct ? '0.000000' : ['10.000000', '11.000000'][$index], $row['on_hand_before']);
                    $this->assertSame($newProduct ? '1.000000' : ['11.000000', '12.000000'][$index], $row['on_hand_after']);
                }
                $this->assertCount(2, $trace->ledgerRows);
                if (count($trace->writes) === 3) {
                    $this->assertStringContainsString('insert into "goods_receipt_postings"', $trace->writes[2]);
                }
            }
            if ($success) {
                $this->assertSame($mode === 'post_replay', $plan->replayed);
                $this->assertCount($plan->replayed ? 0 : 2, $plan->entries);
                $this->assertSame([self::LINE => '1.000000', self::SECOND_LINE => '2.000000'], $plan->remainingByOrderLine);
            }
        }
    }

    public function test_posting_access_is_rechecked_before_any_receipt_ledger_or_audit_io(): void
    {
        foreach (['post_revoked_gate', 'post_revoked_mfa', 'post_unassigned', 'post_deny_first_line', 'post_deny_second_line'] as $mode) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            try {
                $service->postGoodsReceipt($request, self::ORDER, self::LINE, 3);
                $this->fail('A denied receipt returned a posting plan.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Goods Receipt posting was not confirmed. Reconcile the original receipt.', $exception->getMessage());
            }
            $this->assertSame(['purchase.fulfilments.post', 'purchase.fulfilments.post'], $trace->abilities);
            $this->assertSame(match ($mode) {
                'post_deny_second_line' => [self::LINE],
                default => [],
            }, $trace->authorizedLines, $mode);
            $this->assertSame([$mode], $trace->denials);
            $this->assertSame(['threw'], $trace->transactions);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([], $trace->writes);
            foreach ($trace->reads as $read) {
                $this->assertStringNotContainsString('stock_ledger_entries', $read['sql'], $mode);
                $this->assertStringNotContainsString('goods_receipt_postings', $read['sql'], $mode);
            }
        }
    }

    public function test_fulfilment_create_denies_unapproved_actions_and_missing_mfa_before_database_access(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['permission', 'mfa', 'view_permission', 'view_mfa', 'edit_permission', 'edit_mfa'] as $mode) {
                $connection = $this->createMock(Connection::class);
                $connection->expects($this->never())->method('getPdo');
                $connection->expects($this->never())->method('getReadPdo');
                $connection->expects($this->never())->method('table');
                $connection->expects($this->never())->method('transaction');
                $request = $this->request(false);
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
                $view = str_starts_with($mode, 'view_');
                $edit = str_starts_with($mode, 'edit_');
                $authorization = $gate->expects($this->once())->method('authorize')->with($kind->value.'.fulfilments.'.($view ? 'view' : ($edit ? 'edit' : 'create')));
                if (str_ends_with($mode, 'permission')) {
                    $authorization->willThrowException(new AuthorizationException('Synthetic denial.'));
                }
                try {
                    $service = new TradeFulfilmentDraftService($connection, $gate);
                    if ($view) {
                        $service->load($request, $kind, self::ORDER, self::LINE);
                    } elseif ($edit) {
                        $service->revise($request, $kind, self::ORDER, self::LINE, 1, []);
                    } else {
                        $service->create($request, $kind, self::ORDER, 3, self::ORDER, []);
                    }
                    $this->fail('Fulfilment create bypassed its access boundary.');
                } catch (AuthorizationException|DomainException $exception) {
                    $this->assertSame(str_ends_with($mode, 'permission') ? 'Synthetic denial.' : 'Fulfilment access requires current MFA verification.', $exception->getMessage());
                }
            }
        }
    }

    public function test_fulfilment_access_revocation_inside_transaction_prevents_document_reads_and_writes(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['create', 'load', 'edit', 'browse'] as $operation) {
                $mode = $operation === 'create' ? 'revoked_mfa' : $operation.'_revoked_mfa';
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $mode);
                try {
                    match ($operation) {
                        'create' => $service->create($request, $kind, self::ORDER, 3, self::LINE, [['order_line_key' => self::LINE, 'quantity' => '1']]),
                        'load' => $service->load($request, $kind, self::ORDER, self::LINE),
                        'edit' => $service->revise($request, $kind, self::ORDER, self::LINE, 1, [['order_line_key' => self::LINE, 'quantity' => '2']]),
                        'browse' => $service->browse($request, $kind, self::ORDER),
                    };
                    $this->fail('Revoked MFA reached fulfilment work.');
                } catch (RuntimeException $exception) {
                    $this->assertNull($exception->getPrevious());
                }
                $this->assertSame(['threw'], $trace->transactions);
                $this->assertSame([], $trace->writes);
                $this->assertSame([], $trace->unexpected);
                $this->assertCount(3, $trace->reads);
                foreach ($trace->reads as $read) {
                    $this->assertStringContainsString('from "users"', $read['sql']);
                }
                $this->assertFalse($request->session()->has(VerifiedMfaSession::KEY));
            }
        }
    }

    public function test_fulfilment_create_and_replay_reject_conflicts_and_inconsistent_rows(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['created', 'replay', 'conflict', 'stale_order', 'unassigned', 'inactive_warehouse', 'draft_order',
                'missing_line', 'wrong_quantity', 'missing_audit', 'wrong_audit', 'audit_failure', 'revised'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->create($request, $kind, self::ORDER, 3, self::LINE,
                        [['order_line_key' => self::LINE, 'quantity' => '1']]);
                } catch (RuntimeException $exception) {
                    $error = $exception;
                }
                $success = in_array($mode, ['created', 'replay'], true);
                $this->assertSame($success, $error === null, $mode);
                $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions, $mode);
                $this->assertSame([$kind->value.'.fulfilments.create', $kind->value.'.fulfilments.create'], $trace->abilities, $mode);
                $this->assertSame([], $trace->unexpected, $mode);
                if ($success) {
                    $this->assertSame(['draft_key' => self::LINE, 'replayed' => $mode === 'replay'], $result);
                } else {
                    $this->assertNull($result, $mode);
                    $this->assertSame('Fulfilment draft operation was not confirmed. Reconcile using the original draft key.', $error->getMessage());
                }
                $this->assertCount(match ($mode) {
                    'created', 'audit_failure' => 3,
                    'stale_order', 'unassigned', 'inactive_warehouse', 'draft_order' => 0,
                    default => 1,
                }, $trace->writes, $mode);
                if ($mode === 'created') {
                    $this->assertStringContainsString('insert into "trade_fulfilment_drafts"', $trace->writes[0]);
                    $this->assertStringContainsString('insert into "trade_fulfilment_draft_lines"', $trace->writes[1]);
                    $this->assertStringContainsString('insert into "trade_fulfilment_draft_events"', $trace->writes[2]);
                }
            }
        }
    }

    public function test_fulfilment_load_checks_permission_scope_order_and_stored_lines(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['load_valid', 'load_unassigned', 'load_stale_order', 'load_missing_line', 'load_wrong_quantity'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->load($request, $kind, self::ORDER, self::LINE);
                } catch (RuntimeException $exception) {
                    $error = $exception;
                }
                $this->assertSame($mode === 'load_valid', $error === null, $mode);
                $this->assertSame([$mode === 'load_valid' ? 'returned' : 'threw'], $trace->transactions, $mode);
                $this->assertSame([$kind->value.'.fulfilments.view', $kind->value.'.fulfilments.view'], $trace->abilities);
                $this->assertSame([], $trace->writes);
                $this->assertSame([], $trace->unexpected);
                if ($mode === 'load_valid') {
                    $this->assertSame(self::LINE, $result->request->requestKey);
                    $this->assertSame(self::ORDER, $result->request->orderKey);
                    $this->assertSame('1.000000', $result->request->lines[0]['quantity']);
                } else {
                    $this->assertNull($result);
                    $this->assertSame('Fulfilment draft is unavailable.', $error->getMessage());
                }
            }
        }
    }

    public function test_fulfilment_edit_checks_version_scope_and_audit_before_reporting_success(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['edit_valid', 'edit_noop', 'edit_stale', 'edit_unassigned', 'edit_inactive_warehouse', 'edit_stale_order',
                'edit_missing_line', 'edit_update_conflict', 'edit_delete_conflict', 'edit_audit_failure'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->revise($request, $kind, self::ORDER, self::LINE, $mode === 'edit_stale' ? 99 : 1,
                        [['order_line_key' => self::LINE, 'quantity' => $mode === 'edit_noop' ? '1' : '2']]);
                } catch (RuntimeException $exception) {
                    $error = $exception;
                }
                $success = in_array($mode, ['edit_valid', 'edit_noop'], true);
                $this->assertSame($success, $error === null, $mode);
                $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions, $mode);
                $this->assertSame([$kind->value.'.fulfilments.edit', $kind->value.'.fulfilments.edit'], $trace->abilities, $mode);
                $this->assertSame([], $trace->unexpected, $mode);
                $this->assertCount(match ($mode) {
                    'edit_valid', 'edit_audit_failure' => 4,
                    'edit_delete_conflict' => 2,
                    'edit_update_conflict' => 1,
                    default => 0,
                }, $trace->writes, $mode);
                if ($success) {
                    $this->assertSame($mode === 'edit_noop' ? 1 : 2, $result->version);
                    $this->assertSame($mode === 'edit_noop' ? '1.000000' : '2.000000', $result->request->lines[0]['quantity']);
                } elseif ($mode === 'edit_stale') {
                    $this->assertInstanceOf(TradeFulfilmentVersionConflict::class, $error);
                    $this->assertNull($result);
                } else {
                    $this->assertNull($result);
                    $this->assertSame('Fulfilment draft operation was not confirmed. Reconcile using the original draft key.', $error->getMessage());
                }
            }
        }
    }

    public function test_fulfilment_browse_limits_rows_to_the_current_order_and_assigned_warehouse(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['browse_valid', 'browse_stale_order', 'browse_unassigned', 'browse_unknown_state'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->browse($request, $kind, self::ORDER, 2);
                } catch (RuntimeException $exception) {
                    $error = $exception;
                }
                $this->assertSame([], $trace->writes);
                $this->assertSame([], $trace->unexpected);
                $this->assertSame([$kind->value.'.fulfilments.view', $kind->value.'.fulfilments.view'], $trace->abilities);
                if ($mode === 'browse_unassigned') {
                    $this->assertNull($result);
                    $this->assertNotNull($error);
                    $this->assertSame([], array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_fulfilment_drafts"')));

                    continue;
                }
                if ($mode === 'browse_unknown_state') {
                    $this->assertNull($result);
                    $this->assertSame('Fulfilment draft list is unavailable.', $error?->getMessage());

                    continue;
                }
                $this->assertNull($error);
                $this->assertSame(2, $result['page']);
                $this->assertTrue($result['has_more']);
                $this->assertCount(25, $result['data']);
                $this->assertSame(['draft_key', 'state', 'version', 'order_version', 'requires_review'], array_keys($result['data'][0]));
                $this->assertSame(['approved', 'submitted', 'draft'], array_column(array_slice($result['data'], 0, 3), 'state'));
                $this->assertSame($mode === 'browse_stale_order', $result['data'][0]['requires_review']);
                $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_fulfilment_drafts"')));
                $this->assertCount(1, $queries);
                $this->assertSame([self::ORDER, $kind->value, 2], $queries[0]['bindings']);
                $this->assertStringContainsString('order by "created_at" desc, "draft_key" desc limit 26 offset 25', $queries[0]['sql']);
            }
        }
    }

    public function test_fulfilment_status_filter_scopes_the_paginated_database_query(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            [$service, $request, $trace] = $this->fulfilmentFixture($kind, 'browse_submitted_only');
            $result = $service->browse($request, $kind, self::ORDER, 2, OrderApprovalState::Submitted);
            $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_fulfilment_drafts"')));
            $this->assertCount(1, $queries);
            $this->assertSame([self::ORDER, $kind->value, 2, 'submitted'], $queries[0]['bindings']);
            $this->assertStringContainsString('and "state" = ? order by', $queries[0]['sql']);
            $this->assertStringContainsString('limit 26 offset 25', $queries[0]['sql']);
            $this->assertSame(array_fill(0, 25, 'submitted'), array_column($result['data'], 'state'));
            $this->assertTrue($result['has_more']);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_posted_receipt_search_matches_the_order_receipt_and_revision_before_pagination(): void
    {
        [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'browse_posted_only');
        $result = $service->browse($request, TradeOrderKind::Purchase, self::ORDER, 2, OrderApprovalState::Approved, true);
        $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_fulfilment_drafts"')));
        $this->assertCount(1, $queries);
        $this->assertSame([self::ORDER, 'purchase', 2, 'approved'], $queries[0]['bindings']);
        foreach (['and exists (select "receipt_key" from "goods_receipt_postings"',
            '"receipt_key" = "trade_fulfilment_drafts"."draft_key"',
            '"goods_receipt_postings"."order_key" = "trade_fulfilment_drafts"."order_key"',
            '"receipt_version" = "trade_fulfilment_drafts"."version"', 'limit 26 offset 25'] as $clause) {
            $this->assertStringContainsString($clause, $queries[0]['sql']);
        }
        $this->assertSame(array_fill(0, 25, 'approved'), array_column($result['data'], 'state'));
        $this->assertTrue($result['has_more']);
        $this->assertSame([], $trace->writes);
        $this->assertSame([], $trace->unexpected);
    }

    public function test_create_and_load_require_their_specific_permission_before_any_database_access(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['create', 'view', 'browse', 'edit', 'submit', 'approve', 'return'] as $action) {
                $connection = $this->createMock(Connection::class);
                $connection->expects($this->never())->method('getPdo');
                $connection->expects($this->never())->method('table');
                $connection->expects($this->never())->method('transaction');
                $request = $this->request(false);
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->once())->method('forUser')->with($request->user('web'))->willReturnSelf();
                $gate->expects($this->once())->method('authorize')->with($kind->value.'.orders.'.($action === 'browse' ? 'view' : $action))
                    ->willThrowException(new AuthorizationException('Synthetic denial.'));
                $service = new TradeOrderService($connection, $gate);
                try {
                    if ($action === 'create') {
                        $service->create($request, $kind, self::ORDER, 5, 2, $this->lines());
                    } elseif ($action === 'browse') {
                        $service->browse($request, $kind);
                    } elseif ($action === 'edit') {
                        $service->revise($request, $kind, self::ORDER, 1, 5, 2, $this->lines());
                    } elseif ($action === 'submit') {
                        $service->submit($request, $kind, self::ORDER, 1);
                    } elseif ($action === 'approve') {
                        $service->approve($request, $kind, self::ORDER, 2);
                    } elseif ($action === 'return') {
                        $service->returnToDraft($request, $kind, self::ORDER, 2);
                    } else {
                        $service->load($request, $kind, self::ORDER);
                    }
                    $this->fail('Unapproved order permission accepted.');
                } catch (AuthorizationException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_missing_mfa_evidence_denies_before_queries_or_transactions(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('table');
        $connection->expects($this->never())->method('transaction');
        $gate = $this->createMock(Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->expects($this->once())->method('authorize')->with('purchase.orders.view');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order access requires current MFA verification.');
        (new TradeOrderService($connection, $gate))->load($this->request(false), TradeOrderKind::Purchase, self::ORDER);
    }

    public function test_load_checks_current_actor_assignment_primary_queries_and_restored_contents(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach ([true, false] as $assigned) {
                $draft = TradeOrderDocument::draft($kind, self::ORDER, 9, 5, $this->lines(), 2);
                $connection = $this->createMock(Connection::class);
                $connection->expects($this->never())->method('getPdo');
                $connection->expects($this->never())->method('getReadPdo');
                $connection->expects($this->never())->method('insert');
                $connection->expects($this->never())->method('affectingStatement');
                $connection->method('getDriverName')->willReturn('pgsql');
                $connection->method('transactionLevel')->willReturn(0);
                $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)
                    ->willReturnCallback(static fn (callable $operation): mixed => $operation());
                $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
                    ->willReturn((object) ['transaction_isolation' => 'read committed']);
                $connection->method('table')->willReturnCallback(static function (string $table) use ($connection): Builder {
                    return (new Builder($connection, new PostgresGrammar($connection), new Processor))->from($table);
                });
                $seen = [];
                $assertionFailures = [];
                $connection->method('select')->willReturnCallback(function (string $sql, array $bindings, bool $readPdo) use ($draft, $kind, $assigned, &$seen, &$assertionFailures): array {
                    try {
                        $this->assertFalse($readPdo);
                        if (str_contains($sql, 'from "users"')) {
                            if (str_contains($sql, 'for share')) {
                                $seen[] = 'active';
                                $this->assertSame([9, 'active'], $bindings);

                                return [(object) ['id' => 9]];
                            }
                            $seen[] = 'mfa';
                            $this->assertSame([9], $bindings);

                            return [(object) $this->account()];
                        }
                        if (str_contains($sql, 'from "trade_order_documents"')) {
                            $seen[] = 'header';
                            $this->assertSame([self::ORDER, $kind->value], $bindings);
                            $this->assertStringContainsString('for update', $sql);

                            return [(object) [
                                'order_key' => self::ORDER, 'kind' => $kind->value, 'warehouse_id' => 2,
                                'supplier_id' => $kind === TradeOrderKind::Purchase ? 5 : null,
                                'customer_id' => $kind === TradeOrderKind::Sales ? 5 : null,
                                ...$draft->workflow->snapshot(),
                            ]];
                        }
                        if (str_contains($sql, 'from "warehouse_assignments"')) {
                            $seen[] = 'assignment';
                            $this->assertSame([9, 2], $bindings);
                            $this->assertStringContainsString('"user_id" = ? and "warehouse_id" = ?', $sql);
                            $this->assertStringContainsString('for share', $sql);

                            return $assigned ? [(object) ['warehouse_id' => 2]] : [];
                        }
                        if (str_contains($sql, 'from "warehouses"')) {
                            $seen[] = 'warehouse';
                            $this->assertSame([2], $bindings);
                            $this->assertStringContainsString('for share', $sql);

                            return [(object) ['is_active' => false]];
                        }
                        if (str_contains($sql, 'from "trade_order_lines"')) {
                            $seen[] = 'lines';
                            $this->assertTrue($assigned);
                            $this->assertSame([self::ORDER], $bindings);
                            $this->assertStringContainsString('order by "position" asc limit 1001', $sql);

                            return [(object) [...$draft->lines[0], 'position' => 1]];
                        }
                        $this->fail('Unexpected synthetic query.');
                    } catch (AssertionFailedError $failure) {
                        $assertionFailures[] = $failure->getMessage();
                        throw $failure;
                    }
                });
                $request = $this->request(true);
                $gate = $this->createMock(Gate::class);
                $gate->expects($this->exactly(2))->method('forUser')->with($request->user('web'))->willReturnSelf();
                $gate->expects($this->exactly(2))->method('authorize')->with($kind->value.'.orders.view');
                $result = null;
                $error = null;
                try {
                    $result = (new TradeOrderService($connection, $gate))->load($request, $kind, self::ORDER);
                } catch (DomainException|RuntimeException $exception) {
                    $error = $exception;
                }
                $expected = ['mfa', 'active', 'mfa', 'header', 'assignment', 'warehouse'];
                $this->assertSame([], $assertionFailures);
                if ($assigned) {
                    $this->assertNull($error);
                    $this->assertSame($draft->snapshot(), $result?->snapshot());
                    $this->assertSame([], $result?->workflow->events);
                    $expected[] = 'lines';
                } else {
                    $this->assertNotNull($error);
                    $this->assertNull($result);
                    $this->assertInstanceOf(DomainException::class, $error);
                    $this->assertSame('Order warehouse access denied.', $error->getMessage());
                }
                $this->assertSame($expected, $seen);
            }
        }
    }

    public function test_create_replay_conflict_and_audit_failure_use_one_transaction(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['created', 'replay', 'conflict', 'audit_failure'] as $mode) {
                $draft = TradeOrderDocument::draft($kind, self::ORDER, 9, 5, $this->lines(), 2);
                [$service, $request, $trace] = $this->fixture($draft, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->create($request, $kind, self::ORDER, 5, 2, $this->lines());
                } catch (DomainException|RuntimeException $exception) {
                    $error = $exception;
                }
                $success = in_array($mode, ['created', 'replay'], true);
                $this->assertSame($success, $error === null);
                $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions);
                $this->assertSame(['create', 'create', ...($mode === 'replay' ? ['view'] : [])], $trace->abilities);
                $this->assertCount(in_array($mode, ['created', 'audit_failure'], true) ? 3 : 1, $trace->writes);
                $header = $trace->writes[0];
                $this->assertStringContainsString('insert into "trade_order_documents"', $header['sql']);
                $this->assertStringContainsString('on conflict do nothing', $header['sql']);
                $this->assertContains(hash('sha256', '9:'.$draft->workflow->contentHash), $header['bindings']);
                if ($success) {
                    $this->assertSame($mode === 'replay', $result['replayed']);
                    $this->assertSame($draft->snapshot(), $result['document']->snapshot());
                } else {
                    $this->assertNull($result);
                    $this->assertStringNotContainsString('synthetic detail', $error->getMessage());
                }
                if (count($trace->writes) === 3) {
                    $this->assertStringContainsString('insert into "trade_order_lines"', $trace->writes[1]['sql']);
                    $this->assertStringContainsString('insert into "trade_order_events"', $trace->writes[2]['sql']);
                    $this->assertContains(json_encode($draft->snapshot(), JSON_THROW_ON_ERROR), $trace->writes[2]['bindings']);
                }
                $this->assertSame([], $trace->unexpected);
            }
        }
    }

    public function test_transitions_check_versions_independent_approval_and_both_warehouse_scopes(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['edit', 'submit', 'approve', 'noop', 'stale', 'self_approval', 'warehouse_denied', 'update_conflict', 'audit_failure'] as $mode) {
                $draft = TradeOrderDocument::draft($kind, self::ORDER, $mode === 'self_approval' ? 9 : 1, 5, $this->lines(), 2);
                $before = in_array($mode, ['approve', 'self_approval'], true) ? $draft->submit(2, 1) : $draft;
                [$service, $request, $trace] = $this->fixture($before, $mode);
                $error = null;
                $result = null;
                try {
                    $result = match ($mode) {
                        'approve', 'self_approval' => $service->approve($request, $kind, self::ORDER, 2),
                        'submit', 'stale', 'update_conflict', 'audit_failure' => $service->submit($request, $kind, self::ORDER, $mode === 'stale' ? 99 : 1),
                        default => $service->revise($request, $kind, self::ORDER, 1, 5, $mode === 'noop' ? 2 : 3,
                            [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => $mode === 'noop' ? '3' : '4']]),
                    };
                } catch (DomainException|RuntimeException $exception) {
                    $error = $exception;
                }
                $success = in_array($mode, ['edit', 'submit', 'approve', 'noop'], true);
                $this->assertSame($success, $error === null, $mode);
                $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions);
                $expectedWrites = match ($mode) {
                    'edit' => 4,
                    'submit', 'approve', 'audit_failure' => 2,
                    'update_conflict' => 1,
                    default => 0,
                };
                $this->assertCount($expectedWrites, $trace->writes, $mode);
                $action = match ($mode) {
                    'approve', 'self_approval' => 'approve',
                    'submit', 'stale', 'update_conflict', 'audit_failure' => 'submit',
                    default => 'edit',
                };
                $this->assertSame([$action, $action], $trace->abilities);
                $this->assertSame([], $trace->unexpected);
                if ($success) {
                    $this->assertSame($mode === 'noop' ? $before->snapshot() : match ($mode) {
                        'edit' => $before->revise(9, 1, 5, [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => '4']], 3)->snapshot(),
                        'submit' => $before->submit(9, 1)->snapshot(),
                        'approve' => $before->approve(9, 2)->snapshot(),
                    }, $result->snapshot());
                }
                if ($expectedWrites > 0) {
                    $update = $trace->writes[0];
                    $this->assertStringContainsString('where "order_key" = ? and "kind" = ? and "version" = ?', $update['sql']);
                    $this->assertSame([self::ORDER, $kind->value, $before->workflow->version], array_slice($update['bindings'], -3));
                    $this->assertStringNotContainsString('creation_hash', $update['sql']);
                    $this->assertStringNotContainsString('"order_key" = ?,', $update['sql']);
                }
                if (in_array($mode, ['edit', 'warehouse_denied'], true)) {
                    $this->assertSame([2, 3], $trace->warehouses);
                }
                if ($mode === 'edit') {
                    $this->assertStringContainsString('delete from "trade_order_lines" where "order_key" = ?', $trace->writes[1]['sql']);
                    $this->assertSame([self::ORDER], $trace->writes[1]['bindings']);
                    $this->assertStringContainsString('insert into "trade_order_lines"', $trace->writes[2]['sql']);
                }
                if ($success && $mode !== 'noop') {
                    $audit = $trace->writes[array_key_last($trace->writes)];
                    $this->assertStringContainsString('insert into "trade_order_events"', $audit['sql']);
                    $this->assertContains(json_encode($before->snapshot(), JSON_THROW_ON_ERROR), $audit['bindings']);
                    $this->assertContains(json_encode($result->snapshot(), JSON_THROW_ON_ERROR), $audit['bindings']);
                }
            }
        }
    }

    public function test_browse_limits_results_and_compiles_actor_assignment_scope_for_both_kinds(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $draft = TradeOrderDocument::draft($kind, self::ORDER, 9, 5, $this->lines(), 2);
            [$service, $request, $trace] = $this->fixture($draft, 'browse');
            $result = $service->browse($request, $kind, 2, 'approved', 2, 5, self::ORDER);
            $this->assertSame(2, $result['page']);
            $this->assertTrue($result['has_more']);
            $this->assertCount(25, $result['data']);
            $this->assertSame(['order_key', 'warehouse_id', 'party_id', 'state', 'version'], array_keys($result['data'][0]));
            $this->assertSame('9007199254740993', $result['data'][0]['party_id']);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame(['view', 'view'], $trace->abilities);
            $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_order_documents"')));
            $this->assertCount(1, $queries);
            $this->assertSame([$kind->value, 9, 'approved', 2, 5, self::ORDER], $queries[0]['bindings']);
            foreach (['exists (', '"warehouse_assignments"."warehouse_id" = "trade_order_documents"."warehouse_id"',
                '"warehouse_assignments"."user_id" = ?', 'order by "created_at" desc, "order_key" desc limit 26 offset 25'] as $fragment) {
                $this->assertStringContainsString($fragment, $queries[0]['sql']);
            }
            $this->assertStringContainsString($kind === TradeOrderKind::Purchase ? '"supplier_id"' : '"customer_id"', $queries[0]['sql']);
            $this->assertStringNotContainsString('content_hash', $queries[0]['sql']);
            $this->assertStringNotContainsString('creation_hash', $queries[0]['sql']);
        }
    }

    public function test_return_without_mfa_cannot_resolve_queries_or_begin_a_transaction(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            $connection = $this->createMock(Connection::class);
            $connection->expects($this->never())->method('getPdo');
            $connection->expects($this->never())->method('getReadPdo');
            $connection->expects($this->never())->method('table');
            $connection->expects($this->never())->method('transaction');
            $gate = $this->createMock(Gate::class);
            $gate->method('forUser')->willReturnSelf();
            $gate->expects($this->once())->method('authorize')->with($kind->value.'.orders.return');
            try {
                (new TradeOrderService($connection, $gate))->returnToDraft($this->request(false), $kind, self::ORDER, 2);
                $this->fail('Return without MFA accepted.');
            } catch (DomainException $exception) {
                $this->assertSame('Order access requires current MFA verification.', $exception->getMessage());
            }
        }
    }

    public function test_return_requires_a_current_submission_and_records_an_audited_version_without_line_writes(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['return', 'stale', 'draft', 'approved', 'update_conflict', 'audit_failure', 'return_scope_denied'] as $mode) {
                $draft = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 2);
                $before = match ($mode) {
                    'draft' => $draft,
                    'approved' => $draft->submit(2, 1)->approve(3, 2),
                    default => $draft->submit(2, 1),
                };
                [$service, $request, $trace] = $this->fixture($before, $mode);
                $result = null;
                $error = null;
                try {
                    $result = $service->returnToDraft($request, $kind, self::ORDER,
                        $mode === 'stale' ? 99 : $before->workflow->version);
                } catch (DomainException|RuntimeException $exception) {
                    $error = $exception;
                }

                $this->assertSame(['return', 'return'], $trace->abilities, $mode);
                $this->assertSame([], $trace->unexpected, $mode);
                $this->assertSame([$mode === 'return' ? 'returned' : 'threw'], $trace->transactions, $mode);
                $this->assertCount(match ($mode) {
                    'return', 'audit_failure' => 2,
                    'update_conflict' => 1,
                    default => 0,
                }, $trace->writes, $mode);
                if ($mode !== 'return') {
                    $this->assertNull($result, $mode);
                    $this->assertNotNull($error, $mode);
                    $this->assertInstanceOf(in_array($mode, ['update_conflict', 'audit_failure'], true)
                        ? RuntimeException::class : DomainException::class, $error, $mode);

                    continue;
                }

                $this->assertNull($error);
                $this->assertNotNull($result);
                $this->assertSame('draft', $result->workflow->state->value);
                $this->assertSame(3, $result->workflow->version);
                $this->assertNull($result->workflow->submittedBy);
                $this->assertNull($result->workflow->approvedBy);
                $this->assertNull($result->workflow->approvedContentHash);
                $this->assertSame($before->workflow->creatorId, $result->workflow->creatorId);
                $this->assertSame($before->workflow->lastEditorId, $result->workflow->lastEditorId);
                $this->assertSame($before->workflow->contentHash, $result->workflow->contentHash);
                $this->assertSame($before->lines, $result->lines);
                $this->assertSame([2, 2], $trace->warehouses);
                $headerReads = array_values(array_filter($trace->reads,
                    static fn (array $read): bool => str_contains($read['sql'], 'from "trade_order_documents"')));
                $this->assertCount(1, $headerReads);
                $this->assertStringContainsString('for update', $headerReads[0]['sql']);
                $this->assertSame([self::ORDER, $kind->value], $headerReads[0]['bindings']);
                $this->assertStringContainsString('update "trade_order_documents"', $trace->writes[0]['sql']);
                $this->assertSame([self::ORDER, $kind->value, 2], array_slice($trace->writes[0]['bindings'], -3));
                $this->assertStringContainsString('insert into "trade_order_events"', $trace->writes[1]['sql']);
                $this->assertContains('returned', $trace->writes[1]['bindings']);
                $this->assertContains(json_encode($before->snapshot(), JSON_THROW_ON_ERROR), $trace->writes[1]['bindings']);
                $this->assertContains(json_encode($result->snapshot(), JSON_THROW_ON_ERROR), $trace->writes[1]['bindings']);
                try {
                    $result->approve(4, 3);
                    $this->fail('Returned order approved without resubmission.');
                } catch (DomainException $exception) {
                    $this->assertSame('Order state or version changed.', $exception->getMessage());
                }
                $approved = $result->submit(2, 3)->approve(4, 4);
                $this->assertSame('approved', $approved->workflow->state->value);
                $this->assertSame(5, $approved->workflow->version);
            }
        }
    }

    public function test_return_allows_inactive_references_but_resubmission_still_rejects_them(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['inactive_warehouse', 'inactive_party', 'inactive_product'] as $mode) {
                $submitted = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 2)->submit(2, 1);
                [$service, $request, $trace] = $this->fixture($submitted, $mode);
                $returned = $service->returnToDraft($request, $kind, self::ORDER, 2);
                $this->assertSame('draft', $returned->workflow->state->value);
                $this->assertSame($submitted->lines, $returned->lines);
                $this->assertSame([2, 2], $trace->warehouses);
                $this->assertSame(['return', 'return'], $trace->abilities);
                $this->assertSame(['returned'], $trace->transactions);
                $this->assertCount(2, $trace->writes);
                $this->assertSame([], $trace->unexpected);
                foreach ($trace->reads as $read) {
                    $this->assertDoesNotMatchRegularExpression('/from "(?:products|suppliers|customers)"/', $read['sql']);
                }

                [$service, $request, $trace] = $this->fixture($returned, $mode);
                try {
                    $service->submit($request, $kind, self::ORDER, 3);
                    $this->fail('Inactive reference accepted for resubmission.');
                } catch (DomainException $exception) {
                    $this->assertSame(match ($mode) {
                        'inactive_warehouse' => 'Order warehouse access denied.',
                        'inactive_party' => 'Order party unavailable.',
                        default => 'Order product unavailable.',
                    }, $exception->getMessage());
                }
                $this->assertSame([], $trace->writes);
                $this->assertSame([], $trace->unexpected);
                $this->assertSame(['submit', 'submit'], $trace->abilities);
                $this->assertSame(['threw'], $trace->transactions);
            }
        }
    }

    public function test_transaction_cleanup_and_commit_failures_are_not_reported_as_domain_rejections(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['rollback_failure', 'incomplete_cleanup', 'commit_failure'] as $mode) {
                $submitted = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 2)->submit(2, 1);
                [$service, $request, $trace] = $this->fixture($submitted, $mode);
                try {
                    $service->returnToDraft($request, $kind, self::ORDER, $mode === 'commit_failure' ? 2 : 99);
                    $this->fail('Uncertain transaction outcome accepted.');
                } catch (RuntimeException $exception) {
                    $this->assertSame('Order operation was not confirmed. Reconcile using the original order key before retrying.', $exception->getMessage());
                }
                $this->assertSame(['return', 'return'], $trace->abilities);
                $this->assertCount($mode === 'commit_failure' ? 2 : 0, $trace->writes);
                $this->assertSame(['threw'], $trace->transactions);
                $this->assertSame([], $trace->unexpected);
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_return_controller_maps_real_service_outcomes_to_sanitized_http_responses(): void
    {
        $container = new Container;
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        $container->instance('validator', new Factory(new Translator(new ArrayLoader, 'en')));

        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['return', 'stale', 'audit_failure', 'rollback_failure', 'incomplete_cleanup', 'commit_failure'] as $mode) {
                $submitted = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 2)->submit(2, 1);
                [$service, $request, $trace] = $this->fixture($submitted, $mode);
                $request->setMethod('POST');
                $request->request->replace(['expected_version' => in_array($mode, ['stale', 'rollback_failure', 'incomplete_cleanup'], true) ? 99 : 2]);
                $container->instance(TradeOrderService::class, $service);
                $httpGate = $this->createMock(Gate::class);
                $httpGate->expects($this->once())->method('authorize')->with($kind->value.'.orders.return');
                $container->instance(Gate::class, $httpGate);
                Facade::clearResolvedInstance(Gate::class);

                $response = (new TradeOrderController)->returnToDraft($request, $kind->value, self::ORDER);
                $this->assertSame(match ($mode) {
                    'return' => 200,
                    'stale' => 409,
                    default => 503,
                }, $response->getStatusCode(), $mode);
                $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
                $body = $response->getData(true);
                if ($mode === 'return') {
                    $this->assertSame(['data' => TradeOrderInput::present($submitted->returnToDraft(9, 2)), 'replayed' => false], $body);
                } else {
                    $this->assertSame(['message' => $mode === 'stale'
                        ? 'Order state or input is invalid. Reload before continuing.'
                        : 'Order operation not confirmed. Reconcile before retrying.'], $body);
                }
                $this->assertSame(['return', 'return'], $trace->abilities);
                $this->assertSame([], $trace->unexpected);
                $this->assertCount(in_array($mode, ['return', 'audit_failure', 'commit_failure'], true) ? 2 : 0, $trace->writes);
            }
        }
    }

    public function test_fulfilment_submission_checks_scope_and_writes_only_document_and_audit(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['valid', 'stale_order', 'unassigned', 'revoked_mfa', 'audit_failure'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, 'edit_'.$mode);
                try {
                    $after = $service->review($request, $kind, self::ORDER, self::LINE, 1, 'submit', null);
                    $this->assertSame('valid', $mode);
                    $this->assertSame('submitted', $after->state->value);
                    $this->assertSame(2, $after->version);
                } catch (RuntimeException) {
                    $this->assertNotSame('valid', $mode);
                }
                $this->assertSame([$kind->value.'.fulfilments.submit', $kind->value.'.fulfilments.submit'], $trace->abilities);
                if (in_array($mode, ['valid', 'audit_failure'], true)) {
                    $this->assertCount(2, $trace->writes);
                    $this->assertStringContainsString('update "trade_fulfilment_drafts"', $trace->writes[0]);
                    $this->assertStringContainsString('insert into "trade_fulfilment_draft_events"', $trace->writes[1]);
                } else {
                    $this->assertSame([], $trace->writes);
                }
                $this->assertSame([$mode === 'valid' ? 'returned' : 'threw'], $trace->transactions);
                $this->assertSame([], $trace->unexpected);
            }
        }
    }

    public function test_draft_details_read_only_the_latest_return_for_the_loaded_revision(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            [$service, $request, $trace] = $this->fulfilmentFixture($kind, 'load_after_return');
            $details = $service->loadDetails($request, $kind, self::ORDER, self::LINE);
            $this->assertSame(4, $details['document']->version);
            $this->assertSame(['version' => 3, 'reason' => 'Correct the quantity.'], $details['last_return']);
            $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "trade_fulfilment_draft_events"')));
            $this->assertCount(1, $queries);
            $this->assertSame([self::LINE, 'return', 3, 4], $queries[0]['bindings']);
            $this->assertStringContainsString('order by "after_version" desc limit 1', $queries[0]['sql']);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_supplier_bill_allocation_counts_prior_bills_and_retries_without_another_write(): void
    {
        foreach (['new', 'replay', 'legacy', 'missing_price', 'price_conflict', 'over', 'conflict', 'line_failure'] as $scenario) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_alloc_'.$scenario);
            $result = null;
            $line = ['order_line_key' => self::LINE, 'quantity' => '0.6'];
            if (! in_array($scenario, ['legacy', 'missing_price'], true)) {
                $line['unit_price_bdt'] = '12.34';
            }
            try {
                $result = $service->allocateSupplierBill($request, self::ORDER, self::LINE, 3, self::SECOND_LINE, [$line]);
            } catch (RuntimeException $error) {
                $this->assertSame('Bill allocation was not confirmed. Reconcile using the original allocation key.', $error->getMessage());
            }
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $success = in_array($scenario, ['new', 'replay', 'legacy'], true);
            $this->assertSame([$success ? 'returned' : 'threw'], $trace->transactions);
            $this->assertCount(in_array($scenario, ['new', 'line_failure'], true) ? 2 : 0, $trace->writes);
            if ($success) {
                if ($scenario === 'new') {
                    $this->assertSame('12.340000', $trace->billLine['unit_price_bdt']);
                }
                $this->assertSame(['allocation_key' => self::SECOND_LINE, 'replayed' => $scenario !== 'new',
                    'remaining_by_line' => [self::LINE => '0.000000']], $result);
            } else {
                $this->assertNull($result);
            }
        }
    }

    public function test_saved_allocation_list_is_scoped_and_keeps_the_extra_pagination_row_off_screen(): void
    {
        foreach ([[1, false], [2, false], [1, true], [2, true]] as [$page, $missingPriceOnly]) {
            $mode = 'receipt_list_'.($missingPriceOnly ? 'unpriced_' : '').$page;
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            $listing = $service->listOwnBillAllocations($request, self::ORDER, self::LINE, $page, $missingPriceOnly);
            $this->assertSame($page, $listing['page']);
            $this->assertSame($page === 1, $listing['has_more']);
            $this->assertCount($page === 1 ? 25 : 1, $listing['data']);
            $this->assertSame(sprintf('00000000-0000-4000-8000-%012d', $page === 1 ? 26 : 1), $listing['data'][0]->allocation_key);
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_delivery_balances_require_matching_final_records_and_issue_ledger_rows(): void
    {
        foreach (['partial', 'empty', 'reversed', 'orphan', 'missing_marker', 'missing_issue', 'altered_quantity'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Sales, 'delivery_balance_'.$case);
            try {
                $result = $service->salesDeliveryBalances($request, self::ORDER);
                $this->assertContains($case, ['partial', 'empty', 'reversed']);
                if ($case === 'reversed') {
                    $this->assertSame(77, $result['deliveries'][self::LINE]);
                }
                $this->assertSame(['ordered' => '3.000000', 'delivered' => $case === 'partial' ? '1.000000' : '0.000000',
                    'remaining' => $case === 'partial' ? '2.000000' : '3.000000'], $result['balances'][self::LINE]);
            } catch (RuntimeException $error) {
                $this->assertNotContains($case, ['partial', 'empty', 'reversed']);
                $this->assertSame('Delivery balances could not be verified.', $error->getMessage());
            }
            $this->assertSame(['sales.orders.view', 'sales.fulfilments.view', 'sales.fulfilments.view', 'sales.orders.view'], $trace->abilities);
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_delivery_comparison_checks_the_selected_revision_before_reading_posting_history(): void
    {
        foreach (['match', 'revised', 'submitted'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Sales, 'delivery_balance_pin_'.$case);
            try {
                $result = $service->salesDeliveryBalances($request, self::ORDER, self::LINE, 1);
                $this->assertSame('match', $case);
                $this->assertSame(1, $result['comparison']['version']);
                $this->assertSame('1.000000', $result['comparison']['lines'][self::LINE]['requested']);
            } catch (TradeFulfilmentVersionConflict $conflict) {
                $this->assertNotSame('match', $case);
                $this->assertStringContainsString('reload', $conflict->getMessage());
            }
            $historyReads = array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'stock_ledger_entries') || str_contains($read['sql'], 'sales_delivery_postings'));
            $this->assertSame($case === 'match', $historyReads !== []);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_delivery_stock_comparison_groups_product_lines_and_requires_balance_permission(): void
    {
        foreach (['allowed', 'empty', 'denied'] as $case) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Sales, 'delivery_balance_pin_stock_'.$case);
            $result = $service->salesDeliveryBalances($request, self::ORDER, self::LINE, 1);
            $expected = $case === 'denied' ? null : [['product_id' => '7', 'requested' => '2.000000',
                'on_hand' => $case === 'empty' ? '0.000000' : '1.500000',
                'shortage' => $case === 'empty' ? '2.000000' : '0.500000']];
            $this->assertSame($expected, $result['stock']);
            $this->assertCount($case === 'denied' ? 0 : 1, array_filter($trace->reads,
                static fn (array $read): bool => str_contains($read['sql'], 'AS balance')));
            $this->assertSame([], $trace->unexpected);
            $this->assertSame([], $trace->writes);
        }
    }

    public function test_saved_bill_lookup_reads_lines_only_after_matching_the_actor_and_posted_receipt(): void
    {
        foreach (['receipt_lookup_found', 'receipt_lookup_priced', 'receipt_lookup_small', 'receipt_lookup_missing', 'receipt_absent'] as $mode) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            $saved = $service->findOwnBillAllocation($request, self::ORDER, self::LINE, self::SECOND_LINE);
            $found = in_array($mode, ['receipt_lookup_found', 'receipt_lookup_priced', 'receipt_lookup_small'], true);
            if ($found) {
                $this->assertSame(self::SECOND_LINE, $saved['allocation_key']);
                $this->assertSame('2026-01-01 12:00:00+06', $saved['recorded_at']);
                [$quantity, $price, $amount] = match ($mode) {
                    'receipt_lookup_priced' => ['0.600000', '12.340000', '7.404'],
                    'receipt_lookup_small' => ['0.600001', '0.000001', '0.000000600001'],
                    default => ['0.600000', null, null],
                };
                $this->assertSame([['order_line_key' => self::LINE, 'quantity' => $quantity, 'product_id' => '7',
                    'unit_price_bdt' => $price, 'unrounded_amount_bdt' => $amount]], $saved['lines']);
                $this->assertSame($amount, $saved['unrounded_subtotal_bdt']);
            } else {
                $this->assertNull($saved);
            }
            $this->assertCount($found ? 1 : 0, array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "supplier_bill_allocation_lines"')));
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_saved_bill_subtotal_requires_every_line_price_and_retains_fractional_precision(): void
    {
        foreach (['complete', 'missing_first', 'missing_last'] as $scenario) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, 'receipt_lookup_subtotal_'.$scenario);
            $saved = $service->findOwnBillAllocation($request, self::ORDER, self::LINE, self::SECOND_LINE);
            $this->assertSame([$scenario === 'missing_first' ? null : '7.404', $scenario === 'missing_last' ? null : '0.000000600001'],
                array_column($saved['lines'], 'unrounded_amount_bdt'));
            $this->assertSame($scenario === 'complete' ? '7.404000600001' : null, $saved['unrounded_subtotal_bdt']);
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
        }
    }

    public function test_supplier_bill_availability_reads_only_quantities_backed_by_a_matching_posting(): void
    {
        foreach (['receipt_alloc_new', 'receipt_alloc_replay', 'receipt_absent', 'receipt_mismatch'] as $mode) {
            [$service, $request, $trace] = $this->fulfilmentFixture(TradeOrderKind::Purchase, $mode);
            $available = null;
            try {
                $available = $service->supplierBillAvailability($request, self::ORDER, self::LINE);
            } catch (RuntimeException $error) {
                $this->assertSame('Supplier bill availability is unavailable.', $error->getMessage());
            }
            $posted = str_starts_with($mode, 'receipt_alloc_');
            $this->assertSame([$posted ? 'returned' : 'threw'], $trace->transactions);
            $this->assertSame(['purchase.fulfilments.allocate_bill', 'purchase.fulfilments.allocate_bill'], $trace->abilities);
            $this->assertCount($posted ? 1 : 0, array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "supplier_bill_allocation_lines"')));
            $this->assertSame([], $trace->writes);
            $this->assertSame([], $trace->unexpected);
            if ($posted) {
                $partial = $mode === 'receipt_alloc_new';
                $this->assertSame(['receipt_key' => self::LINE, 'receipt_version' => 3, 'order_key' => self::ORDER,
                    'supplier_id' => '5', 'warehouse_id' => '2', 'lines' => [['order_line_key' => self::LINE,
                        'product_id' => '7', 'received' => '1.000000', 'allocated' => $partial ? '0.400000' : '1.000000',
                        'available' => $partial ? '0.600000' : '0.000000']]], $available);
            } else {
                $this->assertNull($available);
            }
        }
    }

    public function test_only_approved_purchase_details_show_a_matching_receipt_posting_record(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['receipt_recorded', 'receipt_absent', 'receipt_mismatch', 'receipt_reversed'] as $mode) {
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, 'load_'.$mode);
                $details = null;
                try {
                    $details = $service->loadDetails($request, $kind, self::ORDER, self::LINE);
                } catch (RuntimeException $exception) {
                    $this->assertSame('Fulfilment draft is unavailable.', $exception->getMessage());
                }
                $queries = array_values(array_filter($trace->reads, static fn (array $read): bool => str_contains($read['sql'], 'from "goods_receipt_postings"')));
                if ($kind === TradeOrderKind::Purchase) {
                    $this->assertCount(1, $queries);
                    $this->assertSame([self::LINE], $queries[0]['bindings']);
                    if ($mode === 'receipt_mismatch') {
                        $this->assertNull($details);
                    } else {
                        $this->assertSame($mode === 'receipt_recorded', $details['posting_recorded']);
                        $this->assertSame($mode === 'receipt_reversed' ? 'Incorrect receipt' : null, $details['receipt_reversal']);
                    }
                } else {
                    $this->assertSame([], $queries);
                    $this->assertNotNull($details);
                    $this->assertNull($details['posting_recorded']);
                }
                $this->assertSame([], $trace->writes);
                $this->assertSame([], $trace->unexpected);
            }
        }
    }

    public function test_return_records_actor_reason_and_both_document_versions(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            [$service, $request, $trace] = $this->fulfilmentFixture($kind, 'submitted');
            $reason = 'Correct the second line quantity.';
            $after = $service->review($request, $kind, self::ORDER, self::LINE, 2, 'return', $reason);
            $this->assertSame(['returned'], $trace->transactions);
            $this->assertCount(2, $trace->writes);
            $this->assertSame([$kind->value.'.fulfilments.return', $kind->value.'.fulfilments.return'], $trace->abilities);
            $event = $trace->reviewEvent;
            $this->assertSame(self::LINE, $event['draft_key']);
            $this->assertSame(9, $event['actor_id']);
            $this->assertSame($reason, $event['reason']);
            $this->assertSame('return', $event['action']);
            $this->assertSame(3, $event['after_version']);
            $before = json_decode($event['before_values'], true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('submitted', $before['state']);
            $this->assertSame(2, $before['version']);
            $this->assertSame(12, $before['submitted_by']);
            $this->assertSame('draft', $after->state->value);
            $this->assertNull($after->submittedBy);
            $this->assertSame($before['lines'], $after->request->lines);
            $this->assertSame($after->snapshot(), json_decode($event['after_values'], true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function test_fulfilment_approval_requires_an_independent_reviewer_and_a_confirmed_audit(): void
    {
        foreach (TradeOrderKind::cases() as $kind) {
            foreach (['independent', 'creator', 'editor', 'submitter', 'stale_version', 'update_conflict', 'audit_failure'] as $scenario) {
                $actors = [
                    'creator' => $scenario === 'creator' ? 9 : 10,
                    'editor' => $scenario === 'editor' ? 9 : 11,
                    'submitter' => $scenario === 'submitter' ? 9 : 12,
                ];
                [$service, $request, $trace] = $this->fulfilmentFixture($kind, $scenario, $actors);
                $approved = null;
                try {
                    $approved = $service->review($request, $kind, self::ORDER, self::LINE,
                        $scenario === 'stale_version' ? 2 : 3, 'approve', null);
                } catch (RuntimeException $exception) {
                    if ($scenario === 'stale_version') {
                        $this->assertInstanceOf(TradeFulfilmentVersionConflict::class, $exception);
                    } else {
                        $this->assertNotInstanceOf(TradeFulfilmentVersionConflict::class, $exception);
                        $this->assertSame('Fulfilment draft operation was not confirmed. Reconcile using the original draft key.', $exception->getMessage());
                    }
                }
                $this->assertSame([$kind->value.'.fulfilments.approve', $kind->value.'.fulfilments.approve'], $trace->abilities);
                $this->assertSame([], $trace->unexpected);
                $this->assertSame([$scenario === 'independent' ? 'returned' : 'threw'], $trace->transactions);
                $writes = match ($scenario) {
                    'independent', 'audit_failure' => 2,
                    'update_conflict' => 1,
                    default => 0,
                };
                $this->assertCount($writes, $trace->writes, $scenario);
                if ($writes > 0) {
                    $this->assertStringContainsString('update "trade_fulfilment_drafts"', $trace->writes[0]);
                }
                if ($writes === 2) {
                    $event = $trace->reviewEvent;
                    $this->assertSame('approve', $event['action']);
                    $this->assertSame(self::LINE, $event['draft_key']);
                    $this->assertSame(9, $event['actor_id']);
                    $this->assertSame(4, $event['after_version']);
                    $this->assertNull($event['reason']);
                    $before = json_decode($event['before_values'], true, flags: JSON_THROW_ON_ERROR);
                    $after = json_decode($event['after_values'], true, flags: JSON_THROW_ON_ERROR);
                    $this->assertSame('submitted', $before['state']);
                    $this->assertSame(12, $before['submitted_by']);
                    $this->assertSame(3, $before['version']);
                    $this->assertSame([...$before, 'state' => 'approved', 'approved_by' => 9, 'version' => 4], $after);
                }
                if ($scenario === 'independent') {
                    $this->assertSame($after, $approved?->snapshot());
                } else {
                    $this->assertNull($approved);
                }
            }
        }
    }

    /** Memory-only query capture; does not simulate rollback, locks or PostgreSQL.
     * @param  array{creator: int, editor: int, submitter: int}|null  $reviewActors
     * @return array{TradeFulfilmentDraftService, Request, \stdClass}
     */
    private function fulfilmentFixture(TradeOrderKind $kind, string $mode, ?array $reviewActors = null, bool $activation = false): array
    {
        $loading = str_starts_with($mode, 'load_');
        $editing = str_starts_with($mode, 'edit_');
        $browsing = str_starts_with($mode, 'browse_');
        if ($loading || $editing || $browsing) {
            $mode = substr($mode, $browsing ? 7 : 5);
        }
        $posting = str_starts_with($mode, 'post_');
        $orderLines = $this->lines();
        $receiptLines = [['order_line_key' => self::LINE, 'quantity' => '1']];
        $stockComparison = str_starts_with($mode, 'delivery_balance_pin_stock_');
        if ($posting || $stockComparison || str_starts_with($mode, 'receipt_lookup_subtotal_')) {
            $orderLines[] = ['line_key' => self::SECOND_LINE, 'product_id' => $mode === 'post_new_product' ? 8 : 7, 'quantity' => '3'];
            $receiptLines[] = ['order_line_key' => self::SECOND_LINE, 'quantity' => '1'];
        }
        $order = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $orderLines, 2)->submit(2, 1)->approve(3, 2);
        $draft = TradeFulfilmentDraft::create(self::LINE, $order, 9, $receiptLines);
        $rows = $draft->creationRows();
        $submittedHeader = null;
        if ($posting || str_starts_with($mode, 'receipt_') || str_starts_with($mode, 'delivery_balance_')) {
            $submittedHeader = $draft->review('submit', 12, 1)->review('approve', 13, 2)->snapshot();
            unset($submittedHeader['lines']);
        }
        if ($reviewActors !== null) {
            $submitted = TradeFulfilmentDraft::create(self::LINE, $order, $reviewActors['creator'],
                [['order_line_key' => self::LINE, 'quantity' => '2']])
                ->revise($order, $reviewActors['editor'], 1, [['order_line_key' => self::LINE, 'quantity' => '1']])
                ->review('submit', $reviewActors['submitter'], 2);
            $submittedHeader = $submitted->snapshot();
            unset($submittedHeader['lines']);
        }
        $trace = (object) ['writes' => [], 'reads' => [], 'transactions' => [], 'abilities' => [], 'unexpected' => [], 'account_reads' => 0];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $trace->insideTransaction = false;
        $connection->method('transactionLevel')->willReturnCallback(static fn (): int => $trace->insideTransaction ? 1 : 0);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)->willReturnCallback(
            static function (callable $operation) use ($trace): mixed {
                $trace->insideTransaction = true;
                try {
                    $result = $operation();
                    $trace->transactions[] = 'returned';

                    return $result;
                } catch (\Throwable $exception) {
                    $trace->transactions[] = 'threw';
                    $trace->failure = $exception->getMessage();
                    throw $exception;
                } finally {
                    $trace->insideTransaction = false;
                }
            }
        );
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new PostgresProcessor))->from($table));
        $trace->ledgerRows = [];
        $trace->authorizedLines = [];
        $trace->denials = [];
        $selectCallback = function (string $sql, array $bindings, bool $readPdo = false) use ($order, $draft, $rows, $kind, $mode, $trace, $browsing, $submittedHeader, $posting, $stockComparison): array {
            $trace->reads[] = compact('sql', 'bindings');
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                $this->assertStringContainsString('join "trade_fulfilment_drafts" as "receipt" on "receipt"."draft_key" = "p"."receipt_key"', $sql);
                foreach (['order_key' => 'order_key', 'order_kind' => 'kind', 'state' => 'state', 'warehouse_id' => 'warehouse_id',
                    'order_version' => 'version', 'order_content_hash' => 'approved_content_hash'] as $receiptColumn => $orderColumn) {
                    $this->assertStringContainsString('"receipt"."'.$receiptColumn.'" = "o"."'.$orderColumn.'"', $sql);
                }
                $this->assertStringContainsString('"receipt"."version" = "p"."receipt_version"', $sql);
            }
            if (str_starts_with($mode, 'choices_')) {
                if (str_contains($sql, 'from "supplier_bill_payables"')) {
                    $this->assertSame([self::BILL], $bindings);
                    if (! in_array($mode, ['choices_add', 'choices_deduct', 'choices_stale', 'choices_wrong_total', 'choices_wrong_goods'], true)) {
                        return [];
                    }
                    $add = $mode === 'choices_add';

                    return [(object) ['supplier_id' => 5, 'warehouse_id' => 2,
                        'approved_bill_hash' => str_repeat($mode === 'choices_stale' ? 'b' : 'a', 64),
                        'goods_subtotal_bdt' => $mode === 'choices_wrong_goods' ? '99.00' : '100.01',
                        'discount_bdt' => '10.00', 'vat_tax_bdt' => '5.00', 'ait_sign' => $add ? 'add' : 'deduct',
                        'ait_bdt' => '2.00', 'freight_bdt' => '4.00', 'freight_treatment' => 'expense_or_income',
                        'other_charges_bdt' => '3.00', 'printed_total_basis' => 'gross_document',
                        'printed_total_bdt' => $add ? '104.01' : '102.01',
                        'payable_bdt' => $add ? '104.01' : ($mode === 'choices_wrong_total' ? '102.01' : '100.01')]];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts" as "link"')) {
                    $this->assertSame([self::ORDER, self::LINE], $bindings);
                    $this->assertStringContainsString('"undo"."receipt_key" is null', $sql);
                    $link = (object) ['bill_key' => self::BILL, 'state' => $mode === 'choices_draft' ? 'draft' : 'approved',
                        'actor_id' => $mode === 'choices_other' ? 8 : 9, 'submitted_by' => 9, 'supplier_id' => 5,
                        'warehouse_id' => 2, 'submitted_hash' => str_repeat('a', 64), 'posted_bill' => $mode === 'choices_posted' ? self::BILL : null];

                    return match ($mode) {
                        'choices_multiple' => [$link, $link],
                        'choices_missing' => [],
                        default => [$link],
                    };
                }
                if (str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                    $this->assertSame([9, 'purchase', 'approved', 5, 2, self::ORDER, self::LINE, 0, self::BILL], $bindings);
                    foreach (['goods_receipt_reversals', 'COUNT(item.unit_price_bdt)', '"used"."allocation_key" = "a"."allocation_key"', '"used"."receipt_key" = "a"."receipt_key"', '"a"."receipt_key" <>'] as $constraint) {
                        $this->assertStringContainsString($constraint, $sql);
                    }

                    return $mode === 'choices_empty' ? [] : [(object) ['receipt_key' => self::SECOND_RECEIPT, 'allocation_key' => self::SECOND_LINE, 'amount_bdt' => '120.00', 'received_at' => '2026-12-25 10:00:00']];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    $this->assertStringContainsString('SUM(item.quantity * item.unit_price_bdt)', $sql);
                    $old = (object) ['receipt_key' => self::LINE, 'allocation_key' => self::ORDER, 'amount_bdt' => '100.005'];

                    return $mode === 'choices_shared' ? [$old, (object) ['receipt_key' => self::BILL, 'allocation_key' => self::LINE, 'amount_bdt' => '30.005']] : [$old];
                }
                if (str_contains($sql, 'from "supplier_bill_allocation_lines" as "item"')) {
                    $this->assertSame([self::ORDER, self::SECOND_LINE], $bindings);
                    $this->assertStringContainsString('join "products" as "product"', $sql);
                    $old = ['receipt_key' => self::LINE, 'allocation_key' => self::ORDER, 'code' => 'P1', 'name' => 'Paper', 'unit' => 'pack'];

                    return [
                        (object) ($old + ['quantity' => '2.000000', 'unit_price_bdt' => '50.00']),
                        (object) ($old + ['quantity' => '0.5', 'unit_price_bdt' => '0.01']),
                        (object) ['receipt_key' => self::SECOND_RECEIPT, 'allocation_key' => self::SECOND_LINE,
                            'code' => 'P2', 'name' => 'Ink', 'unit' => 'bottle', 'quantity' => '3', 'unit_price_bdt' => $mode === 'choices_changed' ? '41.00' : '40.00'],
                    ];
                }
            }
            if (str_starts_with($mode, 'bill_selection_') && str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                $review = $mode !== 'bill_selection_browse';
                $keys = $review ? [self::LINE, self::SECOND_LINE] : [];
                $this->assertSame([9, 'purchase', 'approved', 5, 2, ...$keys], $bindings);
                $this->assertSame($review, str_contains($sql, 'SUM(item.quantity * item.unit_price_bdt)'));
                $this->assertStringContainsString('not exists', $sql);
                $first = (object) ['allocation_key' => self::LINE, 'receipt_key' => self::ORDER, 'order_key' => self::ORDER];
                $second = (object) ['allocation_key' => self::SECOND_LINE, 'receipt_key' => self::SECOND_RECEIPT, 'order_key' => self::ORDER];
                if ($review) {
                    $first->unrounded_amount_bdt = in_array($mode, ['bill_selection_half_paisa', 'bill_selection_below_half'], true) ? '10' : '10.005000';
                    $second->unrounded_amount_bdt = match ($mode) {
                        'bill_selection_two_halves' => '10.005000',
                        'bill_selection_half_paisa' => '0.005',
                        'bill_selection_below_half' => '0.004999999999',
                        'bill_selection_unpriced' => null,
                        default => '0.000000000001',
                    };
                }

                return $mode === 'bill_selection_unavailable' ? [$first] : [$first, $second];
            }
            if (str_starts_with($mode, 'bill_directory_') && str_contains($sql, 'from "supplier_bill_drafts" as "bill"')) {
                $this->assertStringContainsString('left join "supplier_invoice_references" as "invoice" on "invoice"."bill_key" = "bill"."bill_key" and "invoice"."supplier_id" = "bill"."supplier_id"', $sql);
                $this->assertStringContainsString('"invoice"."invoice_number", "invoice"."invoice_date"', $sql);
                $this->assertStringContainsString('"bill"."state"', $sql);
                $this->assertSame([9, 5, 2, 9, 'purchase', 'approved', 5, 2, self::ORDER], $bindings);
                $this->assertStringContainsString('and exists (select 1', $sql);
                $this->assertStringContainsString('"link"."bill_key" = "bill"."bill_key"', $sql);
                $this->assertStringContainsString('"o"."order_key" = ?', $sql);
                $this->assertStringContainsString('order by "bill"."recorded_at" desc, "bill"."bill_key" desc limit 26', $sql);
                if ($mode === 'bill_directory_2') {
                    $this->assertStringContainsString('offset 25', $sql);

                    return [];
                }

                return array_map(static fn (int $id): object => (object) ['bill_key' => sprintf('00000000-0000-4000-8000-%012d', $id),
                    'invoice_number' => $id === 26 ? '0026' : null, 'invoice_date' => $id === 26 ? '2026-01-01' : null,
                    'recorded_at' => '2026-01-01 12:00:00+06', 'state' => ['draft', 'submitted', 'approved'][$id % 3]], range(26, 1));
            }
            if (str_starts_with($mode, 'invoice_ref_')) {
                if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                    $this->assertStringContainsString('for update', $sql);
                    $this->assertSame([self::BILL, 5, 2, 9, 9, 'purchase', 'approved', 5, 2, self::BILL, self::ORDER], $bindings);

                    return $mode === 'invoice_ref_inaccessible' ? [] : [(object) ['bill_key' => self::BILL, 'state' => 'draft']];
                }
                if (str_contains($sql, 'from "supplier_invoice_references"')) {
                    $this->assertSame([self::BILL, 5], $bindings);

                    return $mode === 'invoice_ref_other_bill' ? [] : [(object) ['invoice_number' => '0017',
                        'invoice_date' => $mode === 'invoice_ref_different_date' ? '2026-12-01' : '2026-12-08']];
                }
            }
            if (str_starts_with($mode, 'bill_lookup_')) {
                $owner = $mode === 'bill_lookup_independent' ? 8 : 9;
                if (str_contains($sql, 'from "supplier_bill_drafts"') && str_contains($sql, 'for update')) {
                    return [(object) ['actor_id' => $owner, 'submitted_by' => $owner,
                        'state' => in_array($mode, ['bill_lookup_self', 'bill_lookup_independent'], true) ? 'submitted' : 'draft']];
                }
                if (str_contains($sql, 'from "supplier_invoice_references"')) {
                    $this->assertSame([self::BILL, 5], $bindings);

                    return in_array($mode, ['bill_lookup_found', 'bill_lookup_independent'], true) ? [(object) ['invoice_number' => '0017', 'invoice_date' => '2026-12-08']] : [];
                }
                if (str_contains($sql, 'join "trade_fulfilment_draft_lines" as "source"')) {
                    $this->assertSame([self::LINE, self::SECOND_LINE], $bindings);
                    $this->assertStringContainsString('"source"."draft_key" = "item"."receipt_key"', $sql);
                    $this->assertStringContainsString('"source"."order_line_key" = "item"."order_line_key"', $sql);
                    $first = (object) ['allocation_key' => self::LINE, 'receipt_key' => self::ORDER, 'order_line_key' => self::LINE,
                        'product_id' => 7, 'quantity' => '9007199254740993.005000', 'unit_price_bdt' => $mode === 'bill_lookup_unpriced_first' ? null : '1.000000'];
                    $second = (object) ['allocation_key' => self::SECOND_LINE, 'receipt_key' => self::SECOND_RECEIPT, 'order_line_key' => self::LINE,
                        'product_id' => 7, 'quantity' => '5000.000001', 'unit_price_bdt' => $mode === 'bill_lookup_unpriced_last' ? null : '0.000001'];

                    return $mode === 'bill_lookup_missing_items' ? [$first] : [$first, $second];
                }
                if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                    $this->assertSame([self::BILL, $owner, 5, 2], $bindings);

                    return $mode === 'bill_lookup_absent' ? [] : [(object) ['bill_key' => self::BILL,
                        'submitted_hash' => $trace->submittedHash ?? null, 'correction_charges' => $trace->correction ?? null, 'recorded_at' => '2026-01-01 12:00:00+06']];
                }
                if (str_contains($sql, 'join "supplier_bill_draft_receipts"')) {
                    $this->assertSame([$owner, 'purchase', 'approved', 5, 2, self::BILL], $bindings);
                    $this->assertStringContainsString('"link"."receipt_key" = "a"."receipt_key"', $sql);
                    $this->assertStringContainsString('"item"."allocation_key" = "a"."allocation_key"', $sql);
                    $this->assertStringContainsString('"item"."receipt_key" = "a"."receipt_key"', $sql);
                    $this->assertStringContainsString('COUNT(*) = COUNT(item.unit_price_bdt) THEN SUM(item.quantity * item.unit_price_bdt)', $sql);

                    return [(object) ['allocation_key' => self::LINE, 'order_key' => $mode === 'bill_lookup_outside_order' ? self::LINE : self::ORDER,
                        'unrounded_amount_bdt' => $mode === 'bill_lookup_unpriced_first' ? null : '9007199254740993.005000000000'],
                        (object) ['allocation_key' => self::SECOND_LINE, 'order_key' => self::SECOND_LINE,
                            'unrounded_amount_bdt' => $mode === 'bill_lookup_unpriced_last' ? null : '0.005000000001']];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    $this->assertSame([self::BILL], $bindings);

                    return [(object) ['aggregate' => $mode === 'bill_lookup_partial' ? 3 : 2]];
                }
            }
            if (str_starts_with($mode, 'bill_payable_')) {
                $items = [
                    (object) ['allocation_key' => self::LINE, 'receipt_key' => self::ORDER, 'order_line_key' => self::LINE,
                        'product_id' => 7, 'quantity' => '1.500000', 'unit_price_bdt' => '101.250000'],
                    (object) ['allocation_key' => self::LINE, 'receipt_key' => self::ORDER, 'order_line_key' => self::SECOND_LINE,
                        'product_id' => 7, 'quantity' => '2.500000', 'unit_price_bdt' => '199.250000'],
                    (object) ['allocation_key' => self::SECOND_LINE, 'receipt_key' => self::SECOND_RECEIPT, 'order_line_key' => self::LINE,
                        'product_id' => 7, 'quantity' => '1.200000', 'unit_price_bdt' => '291.670000'],
                ];
                $invoice = (object) ['invoice_number' => 'INV-2026-0101', 'invoice_date' => '2026-12-10'];
                $normalizedRows = [
                    (object) ['allocation_key' => self::LINE, 'order_key' => self::ORDER, 'unrounded_amount_bdt' => '650'],
                    (object) ['allocation_key' => self::SECOND_LINE, 'order_key' => self::SECOND_LINE, 'unrounded_amount_bdt' => '350.004'],
                ];
                $approvedHash = hash('sha256', json_encode([
                    self::BILL, 2, 5, $invoice, $normalizedRows, $items, '1000.00',
                ], JSON_THROW_ON_ERROR));
                $owner = $mode === 'bill_payable_existing_approved' ? 9 : 8;
                $state = $mode === 'bill_payable_unapproved' ? 'submitted' : 'approved';
                $storedHash = $mode === 'bill_payable_stale_hash' ? str_repeat('0', 64) : $approvedHash;

                if (str_contains($sql, 'from "supplier_bill_drafts"') && str_contains($sql, 'for update')) {
                    $this->assertSame([self::BILL, 5, 2], $bindings);

                    return [(object) ['actor_id' => $owner, 'state' => $state]];
                }
                if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                    $this->assertSame([self::BILL, $owner, 5, 2], $bindings);

                    return [(object) ['bill_key' => self::BILL, 'state' => $state, 'actor_id' => $owner,
                        'submitted_by' => $owner, 'submitted_at' => '2026-12-10 10:00:00+06',
                        'submitted_hash' => $storedHash, 'approved_by' => 12, 'approved_at' => '2026-12-10 11:00:00+06',
                        'recorded_at' => '2026-12-10 09:00:00+06']];
                }
                if (str_contains($sql, 'join "supplier_bill_draft_receipts"')) {
                    return [
                        (object) ['allocation_key' => self::LINE, 'order_key' => self::ORDER, 'unrounded_amount_bdt' => '650.000000'],
                        (object) ['allocation_key' => self::SECOND_LINE, 'order_key' => self::SECOND_LINE, 'unrounded_amount_bdt' => '350.004000'],
                    ];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    return [(object) ['aggregate' => 2]];
                }
                if (str_contains($sql, 'join "trade_fulfilment_draft_lines" as "source"')) {
                    return $items;
                }
                if (str_contains($sql, 'from "supplier_invoice_references"')) {
                    return [$invoice];
                }
                if (str_contains($sql, 'from "supplier_bill_payables"')) {
                    $this->assertSame([self::BILL, 5, 2], $bindings);

                    return $mode === 'bill_payable_replay' ? [(object) [
                        'goods_subtotal_bdt' => '1000.00',
                        'printed_total_bdt' => '1000.00',
                        'payable_bdt' => '1000.00',
                        'determined_by' => 9,
                        'determined_at' => '2026-12-10 12:00:00+06',
                        'approved_bill_hash' => $approvedHash,
                        'no_discount_confirmed' => true,
                        'no_vat_tax_confirmed' => true,
                        'no_ait_confirmed' => true,
                        'no_freight_confirmed' => true,
                        'no_other_charges_confirmed' => true,
                    ]] : [];
                }
            }
            if (str_starts_with($mode, 'assemble_')) {
                if (str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                    $this->assertSame([9, 'purchase', 'approved', 5, 2, self::LINE, self::SECOND_LINE], $bindings);
                    $this->assertStringContainsString('"a"."receipt_version" = "p"."receipt_version"', $sql);
                    $this->assertStringContainsString('order by "a"."allocation_key" asc for update of a', $sql);
                    $first = (object) ['allocation_key' => self::LINE, 'receipt_key' => self::ORDER, 'order_key' => self::ORDER];
                    $second = (object) ['allocation_key' => self::SECOND_LINE,
                        'receipt_key' => $mode === 'assemble_same_receipt' ? self::ORDER : self::SECOND_RECEIPT, 'order_key' => self::SECOND_LINE];

                    return $mode === 'assemble_missing' ? [$first] : [$first, $second];
                }
                if (str_contains($sql, 'from "supplier_bill_drafts"')) {
                    $this->assertSame([self::BILL], $bindings);

                    return in_array($mode, ['assemble_replay', 'assemble_selection_conflict'], true)
                        ? [(object) ['actor_id' => 9, 'supplier_id' => 5, 'warehouse_id' => 2]] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    $this->assertSame([self::BILL], $bindings);
                    $keys = $mode === 'assemble_selection_conflict' ? [self::LINE] : [self::LINE, self::SECOND_LINE];

                    return array_map(static fn (string $key): object => (object) ['allocation_key' => $key], $keys);
                }
            }
            if (str_starts_with($mode, 'delivery_balance_')) {
                if (str_starts_with($mode, 'delivery_balance_pin_') && str_contains($sql, 'from "trade_fulfilment_drafts"')
                    && $bindings === [self::ORDER, self::LINE, 'sales']) {
                    $this->assertStringContainsString('for share', $sql);
                    $header = $draft->snapshot();
                    unset($header['lines']);
                    if ($mode === 'delivery_balance_pin_revised') {
                        $header['version'] = 2;
                    } elseif ($mode === 'delivery_balance_pin_submitted') {
                        $header = $draft->review('submit', 12, 1)->snapshot();
                        unset($header['lines']);
                    }

                    return [(object) $header];
                }
                if (str_contains($sql, 'from "stock_ledger_entries"')) {
                    if (str_contains($sql, 'AS balance')) {
                        $this->assertTrue($stockComparison);
                        $this->assertSame([2, 7], $bindings);
                        $this->assertStringContainsString('"warehouse_id" = ? and "product_id" in (?)', $sql);
                        $this->assertStringContainsString('group by "product_id"', $sql);

                        return $mode === 'delivery_balance_pin_stock_empty' ? [] : [(object) ['product_id' => 7, 'balance' => '1.500000']];
                    }
                    if (str_contains($sql, 'not in')) {
                        $this->assertSame(['delivery', ...array_column($order->lines, 'line_key')], $bindings);

                        return [(object) ['exists' => $mode === 'delivery_balance_orphan']];
                    }
                    $this->assertSame(['delivery', self::ORDER], $bindings);
                    if ($stockComparison || in_array($mode, ['delivery_balance_empty', 'delivery_balance_missing_issue', 'delivery_balance_pin_match'], true)) {
                        return [];
                    }
                    $issue = new StockPostingRequest(StockMovementKind::Issue, 9, 7, 2, 'delivery', self::LINE, self::LINE, '1');

                    return [(object) [...$issue->identity(), 'actor_id' => 9, 'product_id' => 7, 'warehouse_id' => 2,
                        'quantity' => $mode === 'delivery_balance_altered_quantity' ? '2.000000' : '1.000000',
                        'request_hash' => $issue->fingerprint(), 'dispatch_id' => null, 'destination_warehouse_id' => null]];
                }
                if (str_contains($sql, 'join "sales_delivery_postings"')) {
                    $this->assertSame(['sales_delivery_cogs', 'reversal', self::ORDER], $bindings);
                    $this->assertStringContainsString('posting.delivery_key::text = correction.source_id', $sql);

                    return $stockComparison || in_array($mode, ['delivery_balance_empty', 'delivery_balance_missing_marker', 'delivery_balance_pin_match'], true) ? []
                        : [(object) [...$submittedHeader, 'correction_id' => $mode === 'delivery_balance_reversed' ? 77 : null, 'actor_id' => 9, 'delivery_version' => 3, 'delivery_hash' => $draft->request->fingerprint()]];
                }
            }
            if ($posting && str_contains($sql, 'from "stock_ledger_entries"')) {
                if (str_contains($sql, 'SUM(quantity)::text AS total')) {
                    $this->assertSame(['receipt', 'goods_receipt', self::ORDER, 'purchase', self::LINE, self::SECOND_LINE], $bindings);
                    $this->assertStringContainsString('group by "source_line"', $sql);

                    return match ($mode) {
                        'post_replay' => [(object) ['source_line' => self::LINE, 'total' => '2'], (object) ['source_line' => self::SECOND_LINE, 'total' => '1']],
                        default => [(object) ['source_line' => self::LINE, 'total' => $mode === 'post_excess' ? '3' : '1']],
                    };
                }
                if (str_contains($sql, 'AS balance')) {
                    $this->assertSame($mode === 'post_new_product' ? [2, 7, 8] : [2, 7], $bindings);
                    $this->assertStringContainsString('group by "product_id"', $sql);

                    return [(object) ['product_id' => 7, 'balance' => '10.000000']];
                }
                if (str_contains($sql, '"request_hash"')) {
                    $this->assertSame(['goods_receipt', self::LINE], $bindings);
                    $hashes = [];
                    foreach ($trace->authorizedLines as $key) {
                        if ($mode === 'post_replay' || str_starts_with($mode, 'post_changed_') || ($mode === 'post_partial_replay' && $key === self::LINE)) {
                            $entry = new StockPostingRequest(StockMovementKind::Receipt, 9, 7, 2, 'goods_receipt', self::LINE, $key, '1');
                            $hashes[] = (object) ['source_line' => $key, 'request_hash' => $entry->fingerprint(),
                                'quantity' => $mode === 'post_changed_quantity' ? '2.000000' : '1.000000',
                                'product_id' => $mode === 'post_changed_product' ? 8 : 7,
                                'warehouse_id' => $mode === 'post_changed_warehouse' ? 3 : 2,
                                'actor_id' => $mode === 'post_changed_actor' ? 10 : 9,
                                'kind' => $mode === 'post_changed_kind' ? 'issue' : 'receipt',
                                'destination_warehouse_id' => null, 'dispatch_id' => null];
                        }
                    }

                    return $hashes;
                }
            }
            if (str_starts_with($mode, 'receipt_undo_')) {
                $case = substr($mode, 13);
                if (str_contains($sql, 'from "goods_receipt_postings"')) {
                    return [(object) ['actor_id' => 9, 'receipt_version' => 3, 'receipt_hash' => $draft->request->fingerprint()]];
                }
                if (str_contains($sql, 'from "stock_ledger_entries"')) {
                    if (str_contains($sql, '"id" >')) {
                        return $case === 'later' ? [(object) ['id' => 8]] : [];
                    }
                    if (str_contains($sql, '"on_hand_after"')) {
                        return [(object) ['on_hand_after' => $case === 'short' ? '0.000000' : (str_starts_with($case, 'shared') ? '6.000000' : '4.000000')]];
                    }
                    $stock = [];
                    foreach (in_array($case, ['replay', 'shared_replay', 'shared_draft_replay'], true) ? ['goods_receipt', GoodsReceiptReversal::STOCK] : ['goods_receipt'] as $source) {
                        $intent = new StockPostingRequest($source === 'goods_receipt' ? StockMovementKind::Receipt : StockMovementKind::Issue, 9, 7, 2, $source, self::LINE, self::LINE, '1');
                        $stock[] = (object) [...$intent->identity(), 'id' => 7, 'warehouse_id' => 2, 'actor_id' => 9, 'product_id' => 7, 'quantity' => '1.000000', 'request_hash' => $case === 'bad_stock' ? 'bad' : $intent->fingerprint(), 'on_hand_before' => '3.000000', 'on_hand_after' => '4.000000'];
                    }

                    return $stock;
                }
                if (str_contains($sql, 'from "supplier_bill_allocations" as "a"')) {
                    $this->assertStringContainsString('for update of a', $sql);
                    $this->assertStringContainsString('goods_receipt_reversals', $sql);
                    $this->assertStringContainsString('supplier_bill_draft_receipts', $sql);
                    $this->assertStringContainsString('unit_price_bdt', $sql);
                    $this->assertContains(self::LINE, $bindings);

                    return str_starts_with($case, 'shared_draft_review_swap') ? [(object) ['receipt_key' => self::SECOND_RECEIPT, 'allocation_key' => self::ORDER]] : [];
                }
                if (str_contains($sql, 'from "journal_entry_lines"') && str_starts_with($case, 'shared_draft_review_')) {
                    return $case === 'shared_draft_review_journal' ? [(object) ['bill_key' => self::BILL]] : [];
                }
                if (str_contains($sql, 'from "goods_receipt_reversals"')) {
                    if ($case === 'shared_draft_replay') {
                        return [(object) ['reversal_key' => self::SECOND_LINE, 'actor_id' => 9, 'reversal_reason' => 'Incorrect receipt', 'journal_ids' => '[]', 'detached_drafts' => json_encode([self::BILL => ['allocation_key' => self::SECOND_LINE]])]];
                    }

                    return in_array($case, ['replay', 'conflict', 'shared_replay'], true) ? [(object) ['reversal_key' => self::SECOND_LINE, 'actor_id' => 9, 'posting_date' => '2026-12-21', 'reversal_reason' => $case === 'conflict' ? 'Other' : 'Incorrect receipt', 'journal_ids' => json_encode([self::BILL => 112])]] : [];
                }
                if (str_contains($sql, 'from "products"')) {
                    return [(object) ['id' => 7]];
                }
                if (str_contains($sql, 'from "fiscal_period_locks"') || str_contains($sql, 'from "supplier_bill_allocations"')) {
                    return [];
                }
                if (str_contains($sql, 'from "trade_return_postings"')) {
                    return $case === 'returned' ? [(object) ['return_key' => self::LINE]] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts" as "part"')) {
                    $this->assertContains(self::BILL, $bindings);

                    return [
                        (object) ['receipt_key' => self::LINE, 'gross' => $case === 'shared_unpriced' ? null : '50.000000', 'cancelled_receipt' => null, 'goods_subtotal_bdt' => $case === 'shared_mismatch' ? '149.99' : '150.00'],
                        (object) ['receipt_key' => self::SECOND_RECEIPT, 'gross' => '100.00', 'cancelled_receipt' => in_array($case, ['shared_last', 'shared_missing'], true) ? self::SECOND_RECEIPT : null, 'goods_subtotal_bdt' => '150.00'],
                    ];
                }
                if (str_contains($sql, 'from "journal_entry_lines" as "dn"')) {
                    $this->assertContains('supplier_receipt_adjustment', $bindings);

                    return $case === 'shared_last' ? [(object) ['bill_key' => self::BILL, 'debited' => '100.00']] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts" as "a"')) {
                    return [(object) ['amount_bdt' => $case === 'shared_draft_review_swap_save' ? '9007199254740993.01' : '100.00']];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts" as "link"')) {
                    $approved = str_starts_with($case, 'shared_draft_review_');
                    $submitted = $approved || $case === 'shared_draft_submitted';

                    return $case === 'unbilled' ? [] : [(object) ['bill_key' => self::BILL, 'supplier_id' => 5, 'warehouse_id' => 2,
                        'actor_id' => $case === 'shared_draft_other' ? 8 : 9, 'allocation_key' => self::SECOND_LINE,
                        'state' => $approved || $case === 'shared_draft_approved' ? 'approved' : ($submitted ? 'submitted' : 'draft'),
                        'approved_by' => $approved ? 13 : null, 'approved_at' => $approved ? '2026-12-21' : null,
                        'submitted_at' => $submitted ? '2026-12-20' : null, 'submitted_by' => $submitted ? 9 : null, 'submitted_hash' => $submitted ? str_repeat('a', 64) : null]];
                }
                if (str_contains($sql, 'from "supplier_bill_payables"')) {
                    if (in_array($case, ['shared_draft_review_priced', 'shared_draft_review_mismatch', 'shared_draft_review_journal'], true)) {
                        return [(object) ['supplier_id' => 5, 'warehouse_id' => 2, 'payable_bdt' => '150.00',
                            'approved_bill_hash' => str_repeat($case === 'shared_draft_review_mismatch' ? 'b' : 'a', 64)]];
                    }

                    return $case === 'shared_draft_payable' ? [(object) ['bill_key' => self::BILL]] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_draft_receipts"')) {
                    return str_starts_with($case, 'shared') && ! in_array($case, ['shared_draft_review_only', 'shared_draft_review_swap', 'shared_draft_review_unavailable'], true) ? [(object) ['receipt_key' => self::SECOND_RECEIPT, 'order_key' => self::SECOND_LINE]] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_postings"')) {
                    return str_starts_with($case, 'shared_draft_') ? [] : [(object) ['bill_key' => self::BILL, 'journal_entry_id' => 111, 'supplier_id' => 5, 'warehouse_id' => 2, 'posted_by' => 9, 'posting_date' => '2026-12-20', 'debit_account_id' => 12, 'payable_account_id' => 210, 'payable_bdt' => '150.00']];
                }
                $journal = PostedJournalEntry::posting(111, self::ORDER, 'supplier_bill', self::BILL, '2026-12-20', 9, [
                    ['account_id' => 12, 'amount_bdt' => '150.00', 'side' => 'debit'],
                    ['account_id' => 210, 'amount_bdt' => '150.00', 'side' => 'credit', 'supplier_id' => 5, 'bill_key' => self::BILL],
                ]);
                if (str_contains($sql, 'from "journal_entries"')) {
                    if ($case === 'shared_replay') {
                        $this->assertContains('supplier_receipt_adjustment', $bindings);
                        $this->assertContains(self::BILL.':'.self::LINE, $bindings);

                        return [(object) ['id' => 112]];
                    }
                    if (str_contains($sql, '"reverses_entry_id" =')) {
                        return $case === 'already_reversed' ? [(object) ['id' => 112]] : [];
                    }

                    return [(object) ['id' => 111, 'posted_by' => 9, 'posting_date' => '2026-12-20', 'source_type' => 'supplier_bill', 'source_id' => self::BILL, 'entry_key' => self::ORDER, 'balanced_total_bdt' => '150.00', 'request_hash' => $case === 'tampered' ? 'bad' : $journal->fingerprint()]];
                }
                if (str_contains($sql, 'from "journal_entry_lines" as "ap"')) {
                    return in_array($case, ['settled', 'shared_settled'], true) ? [(object) ['id' => 113]] : [];
                }
                if (str_contains($sql, 'from "journal_entry_lines"')) {
                    return array_map(static fn (array $line): object => (object) $line, $journal->lines);
                }
                if (str_contains($sql, 'insert into "journal_entries"')) {
                    $trace->writes[] = $sql;
                    if (str_starts_with($case, 'shared')) {
                        $this->assertSame(['posting', 'supplier_receipt_adjustment', self::BILL.':'.self::LINE], array_slice($bindings, 1, 3));
                    } else {
                        $this->assertSame(['reversal', 111, 'Incorrect receipt', 'supplier_bill', self::BILL], array_slice($bindings, 1, 5));
                    }

                    return [(object) ['id' => 112]];
                }
            }
            if (str_starts_with($mode, 'receipt_') && str_contains($sql, 'from "goods_receipt_postings"')) {
                return $mode === 'receipt_absent' ? [] : [(object) ['receipt_key' => self::LINE, 'order_key' => self::ORDER, 'receipt_version' => 3, 'reversal_reason' => $mode === 'receipt_reversed' ? 'Incorrect receipt' : null,
                    'receipt_hash' => $mode === 'receipt_mismatch' ? str_repeat('0', 64) : $draft->request->fingerprint()]];
            }
            if (str_starts_with($mode, 'receipt_list_') && str_contains($sql, 'from "supplier_bill_allocations"')) {
                $filtered = str_starts_with($mode, 'receipt_list_unpriced_');
                $this->assertSame($filtered, str_contains($sql, 'and exists (select 1 from "supplier_bill_allocation_lines"'));
                $this->assertSame($filtered ? 2 : 1, substr_count($sql, '"unit_price_bdt" is null'));
                $this->assertSame($filtered ? 3 : 2, substr_count($sql, '"bill_lines"."allocation_key" = "supplier_bill_allocations"."allocation_key"'));
                $this->assertSame($filtered ? 3 : 2, substr_count($sql, '"bill_lines"."receipt_key" = "supplier_bill_allocations"."receipt_key"'));
                $this->assertStringContainsString('"unit_price_bdt" is null) as "unpriced_count"', $sql);
                $this->assertStringContainsString('"receipt_key" = ? and "receipt_version" = ? and "actor_id" = ?', $sql);
                $this->assertSame([self::LINE, 3, 9], $bindings);
                $this->assertStringContainsString('order by "recorded_at" desc, "allocation_key" desc limit 26', $sql);
                if (str_ends_with($mode, '_2')) {
                    $this->assertStringContainsString('offset 25', $sql);
                }
                $ids = str_ends_with($mode, '_1') ? range(26, 1) : [1];

                return array_map(static fn (int $id): object => (object) [
                    'allocation_key' => sprintf('00000000-0000-4000-8000-%012d', $id),
                    'recorded_at' => '2026-01-01 12:00:00+06',
                    'line_count' => 3,
                    'unpriced_count' => 1,
                ], $ids);
            }
            if (str_starts_with($mode, 'receipt_lookup_')) {
                if (str_contains($sql, 'from "supplier_bill_allocations"')) {
                    $this->assertStringContainsString('"allocation_key" = ? and "receipt_key" = ? and "receipt_version" = ? and "actor_id" = ?', $sql);
                    $this->assertSame([self::SECOND_LINE, self::LINE, 3, 9], $bindings);
                    $this->assertStringContainsString('select "recorded_at"', $sql);

                    return $mode === 'receipt_lookup_missing' ? [] : [(object) ['recorded_at' => '2026-01-01 12:00:00+06']];
                }
                if (str_contains($sql, 'from "supplier_bill_allocation_lines"')) {
                    $this->assertSame([self::SECOND_LINE, self::LINE], $bindings);
                    if (str_starts_with($mode, 'receipt_lookup_subtotal_')) {
                        return [
                            (object) ['order_line_key' => self::LINE, 'quantity' => '0.600000',
                                'unit_price_bdt' => $mode === 'receipt_lookup_subtotal_missing_first' ? null : '12.340000'],
                            (object) ['order_line_key' => self::SECOND_LINE, 'quantity' => '0.600001',
                                'unit_price_bdt' => $mode === 'receipt_lookup_subtotal_missing_last' ? null : '0.000001'],
                        ];
                    }

                    return [(object) ['order_line_key' => self::LINE,
                        'quantity' => $mode === 'receipt_lookup_small' ? '0.600001' : '0.600000',
                        'unit_price_bdt' => match ($mode) {
                            'receipt_lookup_priced' => '12.340000', 'receipt_lookup_small' => '0.000001', default => null,
                        }]];
                }
            }
            if (str_starts_with($mode, 'receipt_alloc_')) {
                if (str_contains($sql, 'from "supplier_bill_allocations"')) {
                    $this->assertSame([self::SECOND_LINE], $bindings);

                    return in_array($mode, ['receipt_alloc_replay', 'receipt_alloc_legacy', 'receipt_alloc_price_conflict', 'receipt_alloc_conflict'], true)
                        ? [(object) ['receipt_key' => self::LINE, 'actor_id' => 9, 'receipt_version' => 3]] : [];
                }
                if (str_contains($sql, 'from "supplier_bill_allocation_lines"')) {
                    if (str_contains($sql, 'SUM(quantity)')) {
                        $this->assertSame([self::LINE], $bindings);

                        return [(object) ['order_line_key' => self::LINE, 'total' => match ($mode) {
                            'receipt_alloc_replay', 'receipt_alloc_legacy' => '1', 'receipt_alloc_over' => '0.400001', default => '0.4',
                        }]];
                    }
                    $this->assertSame([self::SECOND_LINE, self::LINE], $bindings);

                    return [(object) ['order_line_key' => self::LINE, 'quantity' => $mode === 'receipt_alloc_conflict' ? '0.500000' : '0.600000',
                        'unit_price_bdt' => match ($mode) {
                            'receipt_alloc_legacy' => null, 'receipt_alloc_price_conflict' => '12.340001', default => '12.340000',
                        }]];
                }
            }
            if ($posting && str_contains($sql, 'from "goods_receipt_postings"')) {
                return $mode === 'post_replay' ? [(object) ['actor_id' => 9, 'order_key' => self::ORDER,
                    'receipt_version' => 3, 'receipt_hash' => $draft->request->fingerprint()]] : [];
            }
            if ($posting && str_contains($sql, 'from "products"')) {
                return [(object) ['id' => $bindings[0]]];
            }
            if (str_contains($sql, 'from "users"')) {
                $trace->account_reads++;
                $account = $this->account();
                if (in_array($mode, ['revoked_mfa', 'post_revoked_mfa'], true) && $trace->account_reads > 1) {
                    $account['account_access_version'] = 2;
                    if ($mode === 'post_revoked_mfa' && str_contains($sql, '"account_access_version"')) {
                        $trace->denials[] = $mode;
                    }
                }

                return [(object) $account];
            }
            if (str_contains($sql, 'from "trade_order_documents"')) {
                $workflow = $order->workflow->snapshot();
                if ($mode === 'stale_order') {
                    $workflow['version'] = 4;
                } elseif ($mode === 'draft_order') {
                    $workflow = TradeOrderDocument::draft($kind, self::ORDER, 1, 5, $this->lines(), 2)->workflow->snapshot();
                    $workflow['version'] = 3;
                }

                return [(object) ['order_key' => self::ORDER, 'kind' => $kind->value, 'warehouse_id' => 2,
                    'supplier_id' => $kind === TradeOrderKind::Purchase ? 5 : null,
                    'customer_id' => $kind === TradeOrderKind::Sales ? 5 : null, ...$workflow]];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                if ($mode === 'post_unassigned') {
                    $trace->denials[] = $mode;

                    return [];
                }

                return $mode === 'unassigned' ? [] : [(object) ['warehouse_id' => 2]];
            }
            if (str_contains($sql, 'from "warehouses"')) {
                return [(object) ['is_active' => $mode !== 'inactive_warehouse']];
            }
            if (str_contains($sql, 'from "trade_order_lines"')) {
                return array_map(static fn (array $line, int $index): object => (object) [...$line, 'position' => $index + 1],
                    $order->lines, array_keys($order->lines));
            }
            if (str_contains($sql, 'from "trade_fulfilment_drafts"')) {
                if ($submittedHeader !== null) {
                    return [(object) $submittedHeader];
                }
                if ($browsing) {
                    return array_map(static fn (int $number): object => (object) [
                        'draft_key' => sprintf('aaaaaaaa-aaaa-4aaa-8aaa-%012d', $number),
                        'state' => match ($mode) {
                            'unknown_state' => 'unexpected',
                            'submitted_only' => 'submitted',
                            'posted_only' => 'approved',
                            default => ['draft', 'submitted', 'approved'][$number % 3],
                        },
                        'version' => match ($mode) {
                            'submitted_only' => 2,
                            'posted_only' => 3,
                            default => 1 + $number % 3,
                        },
                        'order_version' => 3, 'order_content_hash' => $order->workflow->contentHash,
                    ], range(26, 1));
                }

                return [(object) [...$rows['header'], 'creation_hash' => $mode === 'conflict' ? str_repeat('0', 64) : $draft->creationFingerprint,
                    'state' => $mode === 'submitted' ? 'submitted' : 'draft',
                    'submitted_by' => $mode === 'submitted' ? 12 : null,
                    'version' => match ($mode) {
                        'after_return' => 4,
                        'revised', 'submitted' => 2,
                        default => 1,
                    }]];
            }
            if (str_contains($sql, 'from "trade_fulfilment_draft_lines"')) {
                if ($posting || $stockComparison || str_starts_with($mode, 'receipt_lookup_subtotal_')) {
                    return array_map(static fn (array $line): object => (object) $line, $rows['lines']);
                }
                if ($mode === 'missing_line') {
                    return [];
                }

                return [(object) [...$rows['lines'][0], 'quantity' => $mode === 'wrong_quantity' ? '2.000000' : '1.000000']];
            }
            if (str_contains($sql, 'from "trade_fulfilment_draft_events"')) {
                if ($mode === 'after_return') {
                    return [(object) ['after_version' => 3, 'reason' => 'Correct the quantity.']];
                }
                if ($mode === 'missing_audit') {
                    return [];
                }

                return [(object) [...$rows['event'], 'after_values' => $mode === 'wrong_audit' ? '{}' : $rows['event']['after_values']]];
            }
            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected synthetic query.');
        };
        $connection->method('select')->willReturnCallback($selectCallback);
        $connection->method('selectFromWriteConnection')->willReturnCallback($selectCallback);
        $connection->method('affectingStatement')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): int {
            $trace->writes[] = $sql;
            if (str_starts_with($mode, 'invoice_ref_')) {
                $trace->invoiceBindings = $bindings;

                return $mode === 'invoice_ref_new' ? 1 : 0;
            }
            if (str_starts_with($mode, 'bill_payable_')) {
                $trace->payableBindings = $bindings;

                return $mode === 'bill_payable_exact' ? 1 : 0;
            }

            return in_array($mode, ['created', 'audit_failure'], true) ? 1 : 0;
        });
        $connection->method('insert')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode, $submittedHeader): bool {
            $trace->writes[] = $sql;
            if (str_contains($sql, 'insert into "journal_entry_lines"')) {
                $trace->adjustmentScope = [$bindings[2], $bindings[8]];
                $trace->billCorrection = [$bindings[0], $bindings[1], $bindings[7], $bindings[9], $bindings[10], $bindings[11], $bindings[16], $bindings[17]];

                return $mode !== 'receipt_undo_journal_failure';
            }
            if ($mode === 'bill_lookup_independent' && str_contains($sql, 'insert into "supplier_bill_payables"')) {
                $trace->activated = $bindings;

                return ! $trace->failActivation;
            }
            if ($mode === 'receipt_undo_shared_draft_review_swap' && str_contains($sql, 'insert into "supplier_bill_draft_receipts"')) {
                $trace->replacement = $bindings;
            }
            if (str_contains($sql, 'insert into "goods_receipt_reversals"')) {
                $trace->draftAudit = json_decode($bindings[4], true, 512, JSON_THROW_ON_ERROR);

                return ! in_array($mode, ['receipt_undo_audit_failure', 'receipt_undo_shared_draft_failed'], true);
            }
            if (str_starts_with($mode, 'assemble_')) {
                if (! $trace->insideTransaction) {
                    $trace->unexpected[] = 'bill assembly write outside transaction';
                }
                if (str_contains($sql, 'insert into "supplier_bill_draft_receipts"')) {
                    $trace->linkBindings = $bindings;

                    return $mode !== 'assemble_link_failure';
                }
            }
            if (str_contains($sql, 'insert into "stock_ledger_entries"')) {
                preg_match('/\(([^)]+)\) values/i', $sql, $columns);
                $names = array_map(static fn (string $column): string => trim($column, ' "'), explode(',', $columns[1]));
                $trace->ledgerRows[] = array_combine($names, $bindings);

                return $mode !== 'post_second_line_failure' || count($trace->ledgerRows) !== 2;
            }
            if (str_contains($sql, 'insert into "goods_receipt_postings"')) {
                return $mode !== 'post_audit_failure';
            }
            if (str_contains($sql, 'insert into "supplier_bill_allocation_lines"')) {
                preg_match('/\(([^)]+)\) values/i', $sql, $columns);
                $names = array_map(static fn (string $column): string => trim($column, ' "'), explode(',', $columns[1]));
                $trace->billLine = array_combine($names, $bindings);

                return $mode !== 'receipt_alloc_line_failure';
            }
            if (($mode === 'submitted' || $submittedHeader !== null) && str_contains($sql, 'trade_fulfilment_draft_events')) {
                preg_match('/\(([^)]+)\) values/i', $sql, $columns);
                $names = array_map(static fn (string $column): string => trim($column, ' "'), explode(',', $columns[1]));
                $trace->reviewEvent = array_combine($names, $bindings);
            }

            return ! ($mode === 'audit_failure' && str_contains($sql, 'trade_fulfilment_draft_events'));
        });
        $connection->method('update')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): int {
            $trace->writes[] = $sql;
            if ($mode === 'receipt_undo_shared_draft_submitted' || str_starts_with($mode, 'receipt_undo_shared_draft_review_')) {
                $trace->reset = $bindings;
            }
            if (in_array($mode, ['bill_lookup_found', 'bill_lookup_independent'], true) && str_contains($sql, 'update "supplier_bill_drafts"')) {
                return 1;
            }

            return $mode === 'update_conflict' ? 0 : 1;
        });
        $connection->method('delete')->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode): int {
            $trace->writes[] = $sql;

            if (str_contains($sql, 'delete from "supplier_bill_payables"')) {
                $trace->invalidated = $bindings;
            }
            if (str_contains($sql, 'delete from "supplier_bill_draft_receipts"')) {
                $trace->detached = $bindings;

                return $mode === 'receipt_undo_shared_draft_stale' ? 0 : 1;
            }

            return $mode === 'delete_conflict' ? 0 : 1;
        });
        $gate = $this->createMock(Gate::class);
        $request = $this->request(true);
        $gateChecks = str_starts_with($mode, 'delivery_balance_') || str_starts_with($mode, 'receipt_undo_') ? 4 : ($activation ? 3 : 2);
        if ($stockComparison) {
            $gate->expects($this->once())->method('allows')->with('stock.balances.view')
                ->willReturn($mode !== 'delivery_balance_pin_stock_denied');
        }
        $gate->expects($this->exactly($gateChecks))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $draftChecks = match ($mode) {
            'receipt_undo_shared_draft_review_swap_save', 'receipt_undo_shared_draft_review_swap_changed' => 4,
            'receipt_undo_shared_draft_review_reset', 'receipt_undo_shared_draft_review_swap', 'receipt_undo_shared_draft_review_unavailable', 'receipt_undo_shared_draft_review_forbidden' => 3,
            'receipt_undo_shared_draft_review_priced', 'receipt_undo_shared_draft_review_mismatch', 'receipt_undo_shared_draft_review_journal' => 4,
            'receipt_undo_shared_draft_submitted' => 2,
            'receipt_undo_shared_draft_open','receipt_undo_shared_draft_denied','receipt_undo_shared_draft_stale','receipt_undo_shared_draft_payable','receipt_undo_shared_draft_failed' => 1,
            default => 0,
        };
        $gate->expects($this->exactly($gateChecks + $draftChecks))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace, $mode): Response {
            $trace->abilities[] = $ability;
            if (($mode === 'receipt_undo_shared_draft_denied' && $ability === 'purchase.fulfilments.allocate_bill')
                || ($mode === 'receipt_undo_shared_draft_review_forbidden' && $ability === 'purchase.fulfilments.return_bill')) {
                throw new AuthorizationException('Denied');
            }
            if ($mode === 'post_revoked_gate' && count($trace->abilities) === 2) {
                $trace->denials[] = $mode;
                throw new AuthorizationException('Synthetic posting permission revoked.');
            }

            return Response::allow();
        });

        $postingPolicy = $finance = null;
        if (str_starts_with($mode, 'receipt_undo_')) {
            $postingPolicy = $this->createMock(StockPostingAuthorization::class);
            $finance = $this->createMock(FinancialPostingAuthorization::class);
            if ($mode === 'receipt_undo_closed') {
                $finance->expects($this->once())->method('authorizeJournalReversal')->willThrowException(new DomainException('Closed period'));
            }
        }
        if ($posting) {
            $postingPolicy = $this->createMock(StockPostingAuthorization::class);
            $calls = match ($mode) {
                'post_revoked_gate', 'post_revoked_mfa', 'post_unassigned' => 0,
                'post_deny_first_line' => 1,
                default => 2,
            };
            $postingPolicy->expects($this->exactly($calls))->method('authorize')
                ->willReturnCallback(function (Connection $actualConnection, StockPostingRequest $entry) use ($trace, $connection, $mode): void {
                    $this->assertSame($connection, $actualConnection);
                    $this->assertSame([], $trace->writes);
                    if (($mode === 'post_deny_first_line' && $entry->sourceLine === self::LINE)
                        || ($mode === 'post_deny_second_line' && $entry->sourceLine === self::SECOND_LINE)) {
                        $trace->denials[] = $mode;
                        throw new DomainException('Synthetic receipt line permission denied.');
                    }
                    $trace->authorizedLines[] = $entry->sourceLine;
                });
        }

        return [new TradeFulfilmentDraftService($connection, $gate, $postingPolicy, $finance), $request, $trace];
    }

    /** Synthetic SQL capture, not a database simulator or evidence of rollback/concurrency. @return array{TradeOrderService, Request, \stdClass} */
    private function fixture(TradeOrderDocument $document, string $mode): array
    {
        $trace = (object) ['reads' => [], 'writes' => [], 'transactions' => [], 'abilities' => [], 'warehouses' => [], 'unexpected' => []];
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('getPdo');
        $connection->expects($this->never())->method('getReadPdo');
        $connection->method('getDriverName')->willReturn('pgsql');
        $connection->method('transactionLevel')->willReturnOnConsecutiveCalls(0, $mode === 'incomplete_cleanup' ? 1 : 0);
        $connection->expects($this->once())->method('transaction')->with($this->isCallable(), 1)->willReturnCallback(
            static function (callable $operation) use ($trace, $mode): mixed {
                try {
                    $result = $operation();
                    if ($mode === 'commit_failure') {
                        throw new DomainException('Synthetic commit failure, not a business rejection.');
                    }
                    $trace->transactions[] = 'returned';

                    return $result;
                } catch (\Throwable $exception) {
                    $trace->transactions[] = 'threw';
                    if ($mode === 'rollback_failure') {
                        throw new DomainException('Synthetic rollback failure, not the original rejection.');
                    }
                    throw $exception;
                }
            }
        );
        $connection->expects($this->once())->method('selectOne')->with('SHOW transaction_isolation', [], false)
            ->willReturn((object) ['transaction_isolation' => 'read committed']);
        $connection->method('table')->willReturnCallback(static fn (string $table): Builder => (new Builder($connection, new PostgresGrammar($connection), new Processor))->from($table));
        $connection->method('select')->willReturnCallback(function (string $sql, array $bindings, bool $readPdo) use ($document, $trace, $mode): array {
            $trace->reads[] = compact('sql', 'bindings');
            if ($readPdo) {
                $trace->unexpected[] = 'read replica';
            }
            if (str_contains($sql, 'from "users"')) {
                return [(object) $this->account()];
            }
            if (str_contains($sql, 'from "trade_order_documents"')) {
                if ($mode === 'browse') {
                    return array_map(static fn (int $number): object => (object) [
                        'order_key' => sprintf('aaaaaaaa-aaaa-4aaa-8aaa-%012d', $number), 'warehouse_id' => 2,
                        'supplier_id' => '9007199254740993', 'customer_id' => '9007199254740993', 'state' => 'approved', 'version' => 3,
                    ], range(26, 1));
                }

                return [(object) [
                    'order_key' => $document->orderKey, 'kind' => $document->kind->value,
                    'warehouse_id' => $document->warehouseId,
                    'supplier_id' => $document->kind === TradeOrderKind::Purchase ? 5 : null,
                    'customer_id' => $document->kind === TradeOrderKind::Sales ? 5 : null,
                    'creation_hash' => $mode === 'conflict' ? str_repeat('0', 64) : hash('sha256', '9:'.$document->workflow->contentHash),
                    ...$document->workflow->snapshot(),
                ]];
            }
            if (str_contains($sql, 'from "warehouse_assignments"')) {
                $warehouse = $bindings[1];
                $trace->warehouses[] = $warehouse;

                return ($mode === 'warehouse_denied' && $warehouse === 3) || $mode === 'return_scope_denied'
                    ? [] : [(object) ['warehouse_id' => $warehouse]];
            }
            if (str_contains($sql, 'from "warehouses"') || str_contains($sql, 'from "products"')
                || str_contains($sql, 'from "suppliers"') || str_contains($sql, 'from "customers"')) {
                $inactive = ($mode === 'inactive_warehouse' && str_contains($sql, 'from "warehouses"'))
                    || ($mode === 'inactive_product' && str_contains($sql, 'from "products"'))
                    || ($mode === 'inactive_party' && (str_contains($sql, 'from "suppliers"') || str_contains($sql, 'from "customers"')));

                return [(object) ['is_active' => ! $inactive]];
            }
            if (str_contains($sql, 'from "trade_order_lines"')) {
                return [(object) [...$document->lines[0], 'position' => 1]];
            }
            $trace->unexpected[] = $sql;
            throw new RuntimeException('Unexpected synthetic query.');
        });
        foreach (['insert', 'affectingStatement', 'update', 'delete'] as $method) {
            $connection->method($method)->willReturnCallback(static function (string $sql, array $bindings) use ($trace, $mode, $method): bool|int {
                $trace->writes[] = ['sql' => $sql, 'bindings' => $bindings];
                if ($method === 'insert') {
                    return ! ($mode === 'audit_failure' && str_contains($sql, '"trade_order_events"'));
                }
                if ($method === 'affectingStatement' && in_array($mode, ['replay', 'conflict'], true)) {
                    return 0;
                }

                return $method === 'update' && $mode === 'update_conflict' ? 0 : 1;
            });
        }
        $gate = $this->createMock(Gate::class);
        $request = $this->request(true);
        $gate->expects($this->exactly($mode === 'replay' ? 3 : 2))->method('forUser')->with($request->user('web'))->willReturnSelf();
        $gate->expects($this->exactly($mode === 'replay' ? 3 : 2))->method('authorize')->willReturnCallback(static function (string $ability) use ($trace, $document): Response {
            $prefix = $document->kind->value.'.orders.';
            $trace->abilities[] = str_starts_with($ability, $prefix) ? substr($ability, strlen($prefix)) : $ability;

            return Response::allow();
        });

        return [new TradeOrderService($connection, $gate), $request, $trace];
    }

    /** @return array<string, mixed> */
    private function account(): array
    {
        return ['id' => 9, 'account_state' => 'active', 'account_access_version' => 1, 'password' => 'synthetic-hash',
            'two_factor_secret' => 'synthetic-ciphertext', 'two_factor_confirmed_at' => '2026-01-01'];
    }

    private function request(bool $verified): Request
    {
        $account = $this->account();
        $user = new User;
        $user->setRawAttributes($account);
        $request = new Request;
        $request->setUserResolver(static fn (?string $guard = null): User => $user);
        if ($verified) {
            $session = new Store('synthetic', new ArraySessionHandler(120), str_repeat('a', 40));
            $session->put(VerifiedMfaSession::KEY, [
                'user_id' => '9', 'session_id' => $session->getId(),
                'fingerprint' => hash('sha256', serialize(['9', $account['account_access_version'], $account['password'], $account['two_factor_secret'], $account['two_factor_confirmed_at']])),
            ]);
            $request->setLaravelSession($session);
        }

        return $request;
    }

    /** @return list<array{line_key: string, product_id: int, quantity: string}> */
    private function lines(): array
    {
        return [['line_key' => self::LINE, 'product_id' => 7, 'quantity' => '3']];
    }
}
