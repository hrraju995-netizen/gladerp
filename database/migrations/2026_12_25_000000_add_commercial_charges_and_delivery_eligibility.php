<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Evolve supplier_bill_payables and sales_invoice_receivables to support verified itemized
 * Discounts, VAT/Tax, signed AIT (+/-), Freight, and Other Charges, plus Q35 Sales Delivery
 * payment-percentage rules, advance collections, and separation-of-duties overrides.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE supplier_bill_payables DROP CONSTRAINT supplier_bill_payable_exact_match');
        Schema::table('supplier_bill_payables', function (Blueprint $table): void {
            $table->decimal('discount_bdt', 36, 2)->default('0.00');
            $table->decimal('vat_tax_bdt', 36, 2)->default('0.00');
            $table->string('ait_sign', 12)->default('none');
            $table->decimal('ait_bdt', 36, 2)->default('0.00');
            $table->decimal('freight_bdt', 36, 2)->default('0.00');
            $table->string('freight_treatment', 24)->default('none');
            $table->decimal('other_charges_bdt', 36, 2)->default('0.00');
            $table->string('printed_total_basis', 20)->default('net_settlement');
        });
        DB::statement("ALTER TABLE supplier_bill_payables ADD CONSTRAINT supplier_bill_payable_algebra_valid CHECK (
            goods_subtotal_bdt > 0
            AND discount_bdt >= 0 AND vat_tax_bdt >= 0 AND ait_bdt >= 0 AND freight_bdt >= 0 AND other_charges_bdt >= 0
            AND goods_subtotal_bdt - discount_bdt > 0
            AND ((no_discount_confirmed = true AND discount_bdt = 0) OR (no_discount_confirmed = false AND discount_bdt > 0))
            AND ((no_vat_tax_confirmed = true AND vat_tax_bdt = 0) OR (no_vat_tax_confirmed = false AND vat_tax_bdt > 0))
            AND ((no_ait_confirmed = true AND ait_sign = 'none' AND ait_bdt = 0) OR (no_ait_confirmed = false AND ait_sign IN ('add', 'deduct') AND ait_bdt > 0))
            AND ((no_freight_confirmed = true AND freight_treatment = 'none' AND freight_bdt = 0) OR (no_freight_confirmed = false AND freight_treatment IN ('expense_or_income', 'capitalize_inventory') AND freight_bdt > 0))
            AND ((no_other_charges_confirmed = true AND other_charges_bdt = 0) OR (no_other_charges_confirmed = false AND other_charges_bdt > 0))
            AND printed_total_basis IN ('net_settlement', 'gross_document')
            AND payable_bdt > 0
            AND payable_bdt = (goods_subtotal_bdt - discount_bdt) + vat_tax_bdt + freight_bdt + other_charges_bdt + CASE WHEN ait_sign = 'add' THEN ait_bdt WHEN ait_sign = 'deduct' THEN -ait_bdt ELSE 0 END
            AND printed_total_bdt = CASE WHEN printed_total_basis = 'gross_document'
                THEN (goods_subtotal_bdt - discount_bdt) + vat_tax_bdt + freight_bdt + other_charges_bdt + CASE WHEN ait_sign = 'add' THEN ait_bdt ELSE 0 END
                ELSE payable_bdt END)");

        DB::statement('ALTER TABLE sales_invoice_receivables DROP CONSTRAINT sales_invoice_receivable_exact_match');
        Schema::table('sales_invoice_receivables', function (Blueprint $table): void {
            $table->decimal('discount_bdt', 36, 2)->default('0.00');
            $table->decimal('vat_tax_bdt', 36, 2)->default('0.00');
            $table->string('ait_sign', 12)->default('none');
            $table->decimal('ait_bdt', 36, 2)->default('0.00');
            $table->decimal('freight_bdt', 36, 2)->default('0.00');
            $table->string('freight_treatment', 24)->default('none');
            $table->decimal('other_charges_bdt', 36, 2)->default('0.00');
            $table->string('printed_total_basis', 20)->default('net_settlement');
        });
        DB::statement("ALTER TABLE sales_invoice_receivables ADD CONSTRAINT sales_invoice_receivable_algebra_valid CHECK (
            goods_subtotal_bdt > 0
            AND discount_bdt >= 0 AND vat_tax_bdt >= 0 AND ait_bdt >= 0 AND freight_bdt >= 0 AND other_charges_bdt >= 0
            AND goods_subtotal_bdt - discount_bdt > 0
            AND ((no_discount_confirmed = true AND discount_bdt = 0) OR (no_discount_confirmed = false AND discount_bdt > 0))
            AND ((no_vat_tax_confirmed = true AND vat_tax_bdt = 0) OR (no_vat_tax_confirmed = false AND vat_tax_bdt > 0))
            AND ((no_ait_confirmed = true AND ait_sign = 'none' AND ait_bdt = 0) OR (no_ait_confirmed = false AND ait_sign IN ('add', 'deduct') AND ait_bdt > 0))
            AND ((no_freight_confirmed = true AND freight_treatment = 'none' AND freight_bdt = 0) OR (no_freight_confirmed = false AND freight_treatment = 'expense_or_income' AND freight_bdt > 0))
            AND ((no_other_charges_confirmed = true AND other_charges_bdt = 0) OR (no_other_charges_confirmed = false AND other_charges_bdt > 0))
            AND printed_total_basis IN ('net_settlement', 'gross_document')
            AND receivable_bdt > 0
            AND receivable_bdt = (goods_subtotal_bdt - discount_bdt) + vat_tax_bdt + freight_bdt + other_charges_bdt + CASE WHEN ait_sign = 'add' THEN ait_bdt WHEN ait_sign = 'deduct' THEN -ait_bdt ELSE 0 END
            AND printed_total_bdt = CASE WHEN printed_total_basis = 'gross_document'
                THEN (goods_subtotal_bdt - discount_bdt) + vat_tax_bdt + freight_bdt + other_charges_bdt + CASE WHEN ait_sign = 'add' THEN ait_bdt ELSE 0 END
                ELSE receivable_bdt END)");

        Schema::create('sales_order_delivery_payment_rules', function (Blueprint $table): void {
            $table->uuid('order_key')->primary();
            $table->foreign('order_key')->references('order_key')->on('trade_order_documents')->restrictOnDelete();
            $table->decimal('order_commercial_value_bdt', 36, 2);
            $table->decimal('minimum_collection_percent', 5, 2);
            $table->string('denominator_basis', 32);
            $table->decimal('approved_credit_limit_bdt', 36, 2)->default('0.00');
            $table->integer('version');
            $table->foreignId('configured_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->char('content_hash', 64);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE sales_order_delivery_payment_rules ADD CONSTRAINT sales_delivery_rule_valid CHECK (
            order_commercial_value_bdt > 0
            AND minimum_collection_percent >= 0 AND minimum_collection_percent <= 100
            AND denominator_basis IN ('cumulative_delivery_value', 'full_order_value')
            AND approved_credit_limit_bdt >= 0
            AND version > 0
            AND approved_by <> configured_by
            AND length(trim(content_hash)) = 64)");

        Schema::create('sales_order_advance_collections', function (Blueprint $table): void {
            $table->uuid('collection_key')->primary();
            $table->uuid('order_key');
            $table->foreign('order_key')->references('order_key')->on('trade_order_documents')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('amount_bdt', 36, 2);
            $table->date('collection_date');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->index(['order_key', 'collection_date'], 'sales_order_adv_collections_order_idx');
        });
        DB::statement('ALTER TABLE sales_order_advance_collections ADD CONSTRAINT sales_order_adv_collection_positive CHECK (amount_bdt > 0)');

        Schema::create('sales_delivery_eligibility_overrides', function (Blueprint $table): void {
            $table->uuid('override_key')->primary();
            $table->uuid('delivery_key')->unique();
            $table->foreign('delivery_key')->references('draft_key')->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->integer('delivery_version');
            $table->decimal('max_shortfall_bdt', 36, 2);
            $table->string('reason', 1000);
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->char('content_hash', 64);
            $table->timestampTz('approved_at');
        });
        DB::statement('ALTER TABLE sales_delivery_eligibility_overrides ADD CONSTRAINT sales_delivery_override_valid CHECK (
            delivery_version > 0
            AND max_shortfall_bdt > 0
            AND requested_by <> approved_by
            AND length(trim(reason)) > 0
            AND length(trim(content_hash)) = 64)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_delivery_eligibility_overrides');
        Schema::dropIfExists('sales_order_advance_collections');
        Schema::dropIfExists('sales_order_delivery_payment_rules');

        DB::statement('ALTER TABLE sales_invoice_receivables DROP CONSTRAINT sales_invoice_receivable_algebra_valid');
        Schema::table('sales_invoice_receivables', function (Blueprint $table): void {
            $table->dropColumn([
                'discount_bdt',
                'vat_tax_bdt',
                'ait_sign',
                'ait_bdt',
                'freight_bdt',
                'freight_treatment',
                'other_charges_bdt',
                'printed_total_basis',
            ]);
        });
        DB::statement('ALTER TABLE sales_invoice_receivables ADD CONSTRAINT sales_invoice_receivable_exact_match CHECK (
            goods_subtotal_bdt > 0
            AND printed_total_bdt = goods_subtotal_bdt
            AND receivable_bdt = goods_subtotal_bdt
            AND no_discount_confirmed = true
            AND no_vat_tax_confirmed = true
            AND no_ait_confirmed = true
            AND no_freight_confirmed = true
            AND no_other_charges_confirmed = true)');

        DB::statement('ALTER TABLE supplier_bill_payables DROP CONSTRAINT supplier_bill_payable_algebra_valid');
        Schema::table('supplier_bill_payables', function (Blueprint $table): void {
            $table->dropColumn([
                'discount_bdt',
                'vat_tax_bdt',
                'ait_sign',
                'ait_bdt',
                'freight_bdt',
                'freight_treatment',
                'other_charges_bdt',
                'printed_total_basis',
            ]);
        });
        DB::statement('ALTER TABLE supplier_bill_payables ADD CONSTRAINT supplier_bill_payable_exact_match CHECK (
            goods_subtotal_bdt > 0
            AND printed_total_bdt = goods_subtotal_bdt
            AND payable_bdt = goods_subtotal_bdt
            AND no_discount_confirmed = true
            AND no_vat_tax_confirmed = true
            AND no_ait_confirmed = true
            AND no_freight_confirmed = true
            AND no_other_charges_confirmed = true)');
    }
};
