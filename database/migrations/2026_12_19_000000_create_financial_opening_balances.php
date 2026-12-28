<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financial Opening Balances (COA Cutover) workflow, General Ledger posting,
 * and reconciliation audit schema. Unexecuted source; no accounts or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_opening_balance_drafts', function (Blueprint $table): void {
            $table->uuid('opening_key')->primary();
            $table->date('effective_date');
            $table->string('fiscal_year_code', 16);
            $table->string('reference', 120)->nullable();
            $table->string('cutover_note', 250);
            $table->decimal('balanced_total_bdt', 36, 2);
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
                ['opening_key', 'fiscal_year_code', 'effective_date'],
                'fin_opening_drafts_scope_unique',
            );
            $table->index(['fiscal_year_code', 'state'], 'fin_opening_drafts_fy_state');
        });
        DB::statement("ALTER TABLE financial_opening_balance_drafts ADD CONSTRAINT fin_opening_drafts_state_valid CHECK (
            balanced_total_bdt > 0
            AND length(trim(fiscal_year_code)) > 0
            AND (reference IS NULL OR length(trim(reference)) > 0)
            AND length(trim(cutover_note)) > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('financial_opening_balance_draft_lines', function (Blueprint $table): void {
            $table->id();
            $table->uuid('opening_key');
            $table->foreign('opening_key')->references('opening_key')->on('financial_opening_balance_drafts')->restrictOnDelete();
            $table->unsignedInteger('line_number');
            $table->uuid('line_key');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('side', 6);
            $table->decimal('amount_bdt', 36, 2);
            $table->string('note', 250)->nullable();
            $table->unique(['opening_key', 'line_number'], 'fin_opening_lines_number_unique');
            $table->unique(['opening_key', 'line_key'], 'fin_opening_lines_key_unique');
            $table->unique(['opening_key', 'account_id'], 'fin_opening_lines_account_unique');
        });
        DB::statement("ALTER TABLE financial_opening_balance_draft_lines ADD CONSTRAINT fin_opening_lines_valid CHECK (
            line_number > 0
            AND side IN ('debit', 'credit')
            AND amount_bdt > 0
            AND (note IS NULL OR length(trim(note)) > 0))");

        Schema::create('financial_opening_balance_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('opening_key');
            $table->foreign('opening_key')->references('opening_key')->on('financial_opening_balance_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['opening_key', 'after_version']);
        });
        DB::statement("ALTER TABLE financial_opening_balance_events ADD CONSTRAINT fin_opening_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('financial_opening_balance_postings', function (Blueprint $table): void {
            $table->uuid('opening_key')->primary();
            $table->string('fiscal_year_code', 16);
            $table->date('effective_date');
            $table->foreign(['opening_key', 'fiscal_year_code', 'effective_date'], 'fin_opening_postings_scope_fk')
                ->references(['opening_key', 'fiscal_year_code', 'effective_date'])
                ->on('financial_opening_balance_drafts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('balanced_total_bdt', 36, 2);
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
            $table->index(['fiscal_year_code', 'effective_date'], 'fin_opening_postings_fy_date');
        });
        DB::statement('ALTER TABLE financial_opening_balance_postings ADD CONSTRAINT fin_opening_postings_valid CHECK (
            balanced_total_bdt > 0)');
    }

    /** Destructive development reversal only; never approved cleanup of posted opening balances. */
    public function down(): void
    {
        Schema::dropIfExists('financial_opening_balance_postings');
        Schema::dropIfExists('financial_opening_balance_events');
        Schema::dropIfExists('financial_opening_balance_draft_lines');
        Schema::dropIfExists('financial_opening_balance_drafts');
    }
};
