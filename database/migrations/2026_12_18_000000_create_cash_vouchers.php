<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash/Bank Debit Voucher & Credit Voucher workflow and General Ledger posting
 * audit schema. Unexecuted source; no accounts or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_voucher_drafts', function (Blueprint $table): void {
            $table->uuid('voucher_key')->primary();
            $table->string('kind', 20);
            $table->date('voucher_date');
            $table->foreignId('cash_bank_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('payee_or_payer', 160);
            $table->string('reference', 120)->nullable();
            $table->string('narration', 250);
            $table->decimal('total_amount_bdt', 36, 2);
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
            $table->unique(
                ['voucher_key', 'kind', 'cash_bank_account_id'],
                'cash_voucher_drafts_scope_unique',
            );
            $table->index(['state', 'kind', 'voucher_date'], 'cash_voucher_drafts_state_kind_date');
        });
        DB::statement("ALTER TABLE cash_voucher_drafts ADD CONSTRAINT cash_voucher_drafts_state_valid CHECK (
            kind IN ('debit_voucher', 'credit_voucher')
            AND total_amount_bdt > 0
            AND length(trim(payee_or_payer)) > 0
            AND (reference IS NULL OR length(trim(reference)) > 0)
            AND length(trim(narration)) > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('cash_voucher_draft_lines', function (Blueprint $table): void {
            $table->id();
            $table->uuid('voucher_key');
            $table->foreign('voucher_key')->references('voucher_key')->on('cash_voucher_drafts')->restrictOnDelete();
            $table->unsignedInteger('line_number');
            $table->uuid('line_key');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->decimal('amount_bdt', 36, 2);
            $table->string('memo', 250)->nullable();
            $table->unique(['voucher_key', 'line_number'], 'cash_voucher_lines_number_unique');
            $table->unique(['voucher_key', 'line_key'], 'cash_voucher_lines_key_unique');
        });
        DB::statement('ALTER TABLE cash_voucher_draft_lines ADD CONSTRAINT cash_voucher_draft_lines_valid CHECK (
            line_number > 0
            AND amount_bdt > 0
            AND (memo IS NULL OR length(trim(memo)) > 0))');

        Schema::create('cash_voucher_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('voucher_key');
            $table->foreign('voucher_key')->references('voucher_key')->on('cash_voucher_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['voucher_key', 'after_version']);
        });
        DB::statement("ALTER TABLE cash_voucher_events ADD CONSTRAINT cash_voucher_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('cash_voucher_postings', function (Blueprint $table): void {
            $table->uuid('voucher_key')->primary();
            $table->string('kind', 20);
            $table->foreignId('cash_bank_account_id');
            $table->foreign(['voucher_key', 'kind', 'cash_bank_account_id'], 'cash_voucher_postings_scope_fk')
                ->references(['voucher_key', 'kind', 'cash_bank_account_id'])
                ->on('cash_voucher_drafts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('total_amount_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->index(['posting_date', 'kind'], 'cash_voucher_postings_date_kind');
        });
        DB::statement("ALTER TABLE cash_voucher_postings ADD CONSTRAINT cash_voucher_postings_valid CHECK (
            kind IN ('debit_voucher', 'credit_voucher') AND total_amount_bdt > 0)");
    }

    /** Destructive development reversal only; never approved cleanup of posted cash voucher history. */
    public function down(): void
    {
        Schema::dropIfExists('cash_voucher_postings');
        Schema::dropIfExists('cash_voucher_events');
        Schema::dropIfExists('cash_voucher_draft_lines');
        Schema::dropIfExists('cash_voucher_drafts');
    }
};
