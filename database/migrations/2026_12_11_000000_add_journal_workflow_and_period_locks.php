<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual Journal Voucher approval/posting workflow, fiscal period locks,
 * and cash-flow classification split schema source.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table): void {
            $table->string('state', 16)->default('draft');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('return_reason', 1000)->nullable();
        });
        DB::statement("ALTER TABLE journal_drafts ADD CONSTRAINT journal_drafts_review_state CHECK (
            (state = 'draft' AND submitted_by IS NULL AND submitted_at IS NULL AND approved_by IS NULL AND approved_at IS NULL
                AND (return_reason IS NULL OR length(trim(return_reason)) > 0))
            OR (state = 'submitted' AND submitted_by IS NOT NULL AND submitted_at IS NOT NULL
                AND approved_by IS NULL AND approved_at IS NULL AND return_reason IS NULL)
            OR (state = 'approved' AND submitted_by IS NOT NULL AND submitted_at IS NOT NULL
                AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND return_reason IS NULL
                AND approved_by NOT IN (created_by, submitted_by)))");

        Schema::create('journal_draft_postings', function (Blueprint $table): void {
            $table->foreignId('journal_draft_id')->primary()->constrained('journal_drafts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
        });

        Schema::create('fiscal_period_locks', function (Blueprint $table): void {
            $table->id();
            $table->string('fiscal_year_code', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('reason', 1000);
            $table->foreignId('locked_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('locked_at');
            $table->index(['start_date', 'end_date'], 'fiscal_period_locks_window');
        });
        DB::statement('ALTER TABLE fiscal_period_locks ADD CONSTRAINT fiscal_period_locks_valid CHECK (
            start_date <= end_date AND length(trim(fiscal_year_code)) > 0 AND length(trim(reason)) > 0)');

        Schema::create('cash_flow_allocations', function (Blueprint $table): void {
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->string('category', 16);
            $table->decimal('amount_bdt', 36, 2);
            $table->foreignId('allocated_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('allocated_at');
            $table->primary(['journal_entry_id', 'category']);
        });
        DB::statement("ALTER TABLE cash_flow_allocations ADD CONSTRAINT cash_flow_allocations_valid CHECK (
            category IN ('operating', 'investing', 'financing') AND amount_bdt > 0)");
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_flow_allocations');
        Schema::dropIfExists('fiscal_period_locks');
        Schema::dropIfExists('journal_draft_postings');
        DB::statement('ALTER TABLE journal_drafts DROP CONSTRAINT journal_drafts_review_state');
        Schema::table('journal_drafts', function (Blueprint $table): void {
            $table->dropForeign(['submitted_by']);
            $table->dropForeign(['approved_by']);
            $table->dropColumn(['state', 'submitted_by', 'submitted_at', 'approved_by', 'approved_at', 'return_reason']);
        });
    }
};
