<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable posted General Ledger, Supplier Bill posting links and single-bill
 * Supplier Payment workflow/posting schema source. No account codes, opening balances
 * or posting permissions are seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('entry_key')->unique();
            $table->string('kind', 16);
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->string('reversal_reason', 1000)->nullable();
            $table->string('source_type', 96);
            $table->string('source_id', 96);
            $table->date('posting_date');
            $table->decimal('balanced_total_bdt', 36, 2);
            $table->char('request_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->index(['source_type', 'source_id', 'id'], 'journal_entries_source_order');
            $table->index(['posting_date', 'id'], 'journal_entries_date_order');
        });
        DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_kind_valid CHECK (
            balanced_total_bdt > 0
            AND ((kind = 'posting' AND reverses_entry_id IS NULL AND reversal_reason IS NULL)
                OR (kind = 'reversal' AND reverses_entry_id IS NOT NULL AND reverses_entry_id < id
                    AND reversal_reason IS NOT NULL AND length(trim(reversal_reason)) > 0)))");
        DB::statement("CREATE UNIQUE INDEX journal_entries_original_source_unique ON journal_entries (source_type, source_id) WHERE kind = 'posting'");

        Schema::create('journal_entry_lines', function (Blueprint $table): void {
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->integer('line_number');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('side', 8);
            $table->decimal('amount_bdt', 36, 2);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->uuid('bill_key')->nullable();
            $table->foreign('bill_key', 'journal_line_bill_payable_fk')
                ->references('bill_key')->on('supplier_bill_payables')->restrictOnDelete();
            $table->primary(['journal_entry_id', 'line_number']);
            $table->index(['account_id', 'journal_entry_id'], 'journal_lines_account_order');
            $table->index(['supplier_id', 'bill_key', 'journal_entry_id'], 'journal_lines_supplier_bill_order');
        });
        DB::statement("ALTER TABLE journal_entry_lines ADD CONSTRAINT journal_entry_lines_valid CHECK (
            line_number BETWEEN 1 AND 500
            AND side IN ('debit', 'credit')
            AND amount_bdt > 0
            AND (bill_key IS NULL OR supplier_id IS NOT NULL))");

        Schema::create('supplier_bill_postings', function (Blueprint $table): void {
            $table->uuid('bill_key')->primary();
            $table->foreign('bill_key')->references('bill_key')->on('supplier_bill_payables')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('debit_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('payable_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('payable_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->unique(['bill_key', 'supplier_id', 'warehouse_id'], 'posted_bill_scope_unique');
        });
        DB::statement('ALTER TABLE supplier_bill_postings ADD CONSTRAINT supplier_bill_postings_valid CHECK (
            payable_bdt > 0 AND debit_account_id <> payable_account_id)');

        Schema::create('supplier_payment_drafts', function (Blueprint $table): void {
            $table->uuid('payment_key')->primary();
            $table->uuid('bill_key');
            $table->foreignId('supplier_id');
            $table->foreignId('warehouse_id');
            $table->foreign(['bill_key', 'supplier_id', 'warehouse_id'], 'payment_draft_posted_bill_fk')
                ->references(['bill_key', 'supplier_id', 'warehouse_id'])->on('supplier_bill_postings')->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('payment_date');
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
            $table->index(['bill_key', 'state'], 'supplier_payment_drafts_bill_state');
        });
        DB::statement("ALTER TABLE supplier_payment_drafts ADD CONSTRAINT supplier_payment_drafts_state_valid CHECK (
            amount_bdt > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('supplier_payment_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('payment_key');
            $table->foreign('payment_key')->references('payment_key')->on('supplier_payment_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['payment_key', 'after_version']);
        });
        DB::statement("ALTER TABLE supplier_payment_events ADD CONSTRAINT supplier_payment_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('supplier_payment_postings', function (Blueprint $table): void {
            $table->uuid('payment_key')->primary();
            $table->foreign('payment_key')->references('payment_key')->on('supplier_payment_drafts')->restrictOnDelete();
            $table->uuid('bill_key');
            $table->foreign('bill_key')->references('bill_key')->on('supplier_bill_postings')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('payable_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('cash_bank_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('amount_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->index(['bill_key', 'journal_entry_id'], 'supplier_payment_postings_bill_order');
        });
        DB::statement('ALTER TABLE supplier_payment_postings ADD CONSTRAINT supplier_payment_postings_valid CHECK (
            amount_bdt > 0 AND payable_account_id <> cash_bank_account_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_postings');
        Schema::dropIfExists('supplier_payment_events');
        Schema::dropIfExists('supplier_payment_drafts');
        Schema::dropIfExists('supplier_bill_postings');
        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
    }
};
