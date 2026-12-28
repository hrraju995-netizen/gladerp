<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * First-stage Sales Invoice, receivable determination, single-invoice Customer Receipt
 * workflow/posting and Accounts Receivable subledger lines on journal_entry_lines.
 * No COA codes, delivery-eligibility formulas, taxes or posting permissions are seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_delivery_postings', function (Blueprint $table): void {
            $table->unique(['delivery_key', 'order_key'], 'sales_delivery_postings_scope_unique');
        });

        Schema::create('sales_invoice_drafts', function (Blueprint $table): void {
            $table->uuid('invoice_key')->primary();
            $table->uuid('delivery_key');
            $table->integer('delivery_version');
            $table->uuid('order_key');
            $table->foreign(['delivery_key', 'order_key'], 'sales_invoice_delivery_fk')
                ->references(['delivery_key', 'order_key'])->on('sales_delivery_postings')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('invoice_date');
            $table->string('unrounded_subtotal_bdt', 80);
            $table->decimal('goods_subtotal_bdt', 36, 2);
            $table->char('creation_hash', 64);
            $table->char('content_hash', 64);
            $table->char('approved_content_hash', 64)->nullable();
            $table->string('state', 16)->default('draft');
            $table->integer('version');
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['invoice_key', 'customer_id'], 'sales_invoice_drafts_customer_scope');
            $table->index(['delivery_key', 'state'], 'sales_invoice_drafts_delivery_state');
        });
        DB::statement("ALTER TABLE sales_invoice_drafts ADD CONSTRAINT sales_invoice_drafts_state_valid CHECK (
            delivery_version > 0
            AND goods_subtotal_bdt > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('sales_invoice_draft_lines', function (Blueprint $table): void {
            $table->uuid('invoice_key');
            $table->foreign('invoice_key')->references('invoice_key')->on('sales_invoice_drafts')->restrictOnDelete();
            $table->integer('position');
            $table->uuid('order_line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->decimal('unit_price_bdt', 18, 6);
            $table->string('unrounded_amount_bdt', 80);
            $table->primary(['invoice_key', 'position']);
            $table->unique(['invoice_key', 'order_line_key'], 'sales_invoice_lines_order_line_unique');
        });
        DB::statement('ALTER TABLE sales_invoice_draft_lines ADD CONSTRAINT sales_invoice_draft_lines_valid CHECK (
            position >= 1 AND quantity > 0 AND unit_price_bdt > 0)');

        Schema::create('sales_invoice_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('invoice_key');
            $table->foreign('invoice_key')->references('invoice_key')->on('sales_invoice_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['invoice_key', 'after_version']);
        });
        DB::statement("ALTER TABLE sales_invoice_events ADD CONSTRAINT sales_invoice_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('sales_invoice_receivables', function (Blueprint $table): void {
            $table->uuid('invoice_key')->primary();
            $table->foreignId('customer_id');
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('determined_by')->constrained('users')->restrictOnDelete();
            $table->char('approved_invoice_hash', 64);
            $table->decimal('goods_subtotal_bdt', 36, 2);
            $table->decimal('printed_total_bdt', 36, 2);
            $table->decimal('receivable_bdt', 36, 2);
            $table->boolean('no_discount_confirmed');
            $table->boolean('no_vat_tax_confirmed');
            $table->boolean('no_ait_confirmed');
            $table->boolean('no_freight_confirmed');
            $table->boolean('no_other_charges_confirmed');
            $table->timestampTz('determined_at');
            $table->foreign(['invoice_key', 'customer_id'], 'receivable_customer_invoice_fk')
                ->references(['invoice_key', 'customer_id'])->on('sales_invoice_drafts')->restrictOnDelete();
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

        Schema::create('sales_invoice_postings', function (Blueprint $table): void {
            $table->uuid('invoice_key')->primary();
            $table->foreign('invoice_key')->references('invoice_key')->on('sales_invoice_receivables')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('receivable_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('credit_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('receivable_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->unique(['invoice_key', 'customer_id', 'warehouse_id'], 'posted_invoice_scope_unique');
        });
        DB::statement('ALTER TABLE sales_invoice_postings ADD CONSTRAINT sales_invoice_postings_valid CHECK (
            receivable_bdt > 0 AND receivable_account_id <> credit_account_id)');

        Schema::create('customer_receipt_drafts', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->uuid('invoice_key');
            $table->foreignId('customer_id');
            $table->foreignId('warehouse_id');
            $table->foreign(['invoice_key', 'customer_id', 'warehouse_id'], 'receipt_draft_posted_invoice_fk')
                ->references(['invoice_key', 'customer_id', 'warehouse_id'])->on('sales_invoice_postings')->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('receipt_date');
            $table->decimal('amount_bdt', 36, 2);
            $table->char('creation_hash', 64);
            $table->char('content_hash', 64);
            $table->char('approved_content_hash', 64)->nullable();
            $table->string('state', 16)->default('draft');
            $table->integer('version');
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['invoice_key', 'state'], 'customer_receipt_drafts_invoice_state');
        });
        DB::statement("ALTER TABLE customer_receipt_drafts ADD CONSTRAINT customer_receipt_drafts_state_valid CHECK (
            amount_bdt > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('customer_receipt_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('receipt_key');
            $table->foreign('receipt_key')->references('receipt_key')->on('customer_receipt_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['receipt_key', 'after_version']);
        });
        DB::statement("ALTER TABLE customer_receipt_events ADD CONSTRAINT customer_receipt_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('customer_receipt_postings', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->foreign('receipt_key')->references('receipt_key')->on('customer_receipt_drafts')->restrictOnDelete();
            $table->uuid('invoice_key');
            $table->foreign('invoice_key')->references('invoice_key')->on('sales_invoice_postings')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('receivable_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('amount_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->index(['invoice_key', 'journal_entry_id'], 'customer_receipt_postings_invoice_order');
        });
        DB::statement('ALTER TABLE customer_receipt_postings ADD CONSTRAINT customer_receipt_postings_valid CHECK (
            amount_bdt > 0 AND receivable_account_id <> cash_bank_account_id)');

        DB::statement('ALTER TABLE journal_entry_lines DROP CONSTRAINT journal_entry_lines_valid');
        Schema::table('journal_entry_lines', function (Blueprint $table): void {
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->uuid('invoice_key')->nullable();
            $table->foreign('invoice_key', 'journal_line_invoice_receivable_fk')
                ->references('invoice_key')->on('sales_invoice_receivables')->restrictOnDelete();
            $table->index(['customer_id', 'invoice_key', 'journal_entry_id'], 'journal_lines_customer_invoice_order');
        });
        DB::statement("ALTER TABLE journal_entry_lines ADD CONSTRAINT journal_entry_lines_valid CHECK (
            line_number BETWEEN 1 AND 500
            AND side IN ('debit', 'credit')
            AND amount_bdt > 0
            AND (bill_key IS NULL OR supplier_id IS NOT NULL)
            AND (invoice_key IS NULL OR customer_id IS NOT NULL)
            AND (supplier_id IS NULL OR customer_id IS NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE journal_entry_lines DROP CONSTRAINT journal_entry_lines_valid');
        Schema::table('journal_entry_lines', function (Blueprint $table): void {
            $table->dropIndex('journal_lines_customer_invoice_order');
            $table->dropForeign('journal_line_invoice_receivable_fk');
            $table->dropForeign(['customer_id']);
            $table->dropColumn(['customer_id', 'invoice_key']);
        });
        DB::statement("ALTER TABLE journal_entry_lines ADD CONSTRAINT journal_entry_lines_valid CHECK (
            line_number BETWEEN 1 AND 500
            AND side IN ('debit', 'credit')
            AND amount_bdt > 0
            AND (bill_key IS NULL OR supplier_id IS NOT NULL))");

        Schema::dropIfExists('customer_receipt_postings');
        Schema::dropIfExists('customer_receipt_events');
        Schema::dropIfExists('customer_receipt_drafts');
        Schema::dropIfExists('sales_invoice_postings');
        Schema::dropIfExists('sales_invoice_receivables');
        Schema::dropIfExists('sales_invoice_events');
        Schema::dropIfExists('sales_invoice_draft_lines');
        Schema::dropIfExists('sales_invoice_drafts');

        Schema::table('sales_delivery_postings', function (Blueprint $table): void {
            $table->dropUnique('sales_delivery_postings_scope_unique');
        });
    }
};
