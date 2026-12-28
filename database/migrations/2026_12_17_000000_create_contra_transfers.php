<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contra Voucher / Internal Cash-Bank Account-to-Account Transfer workflow and
 * General Ledger posting audit schema. Unexecuted source; no accounts or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contra_transfer_drafts', function (Blueprint $table): void {
            $table->uuid('transfer_key')->primary();
            $table->foreignId('source_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('destination_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('transfer_date');
            $table->decimal('amount_bdt', 36, 2);
            $table->string('reference_note', 250);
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
                ['transfer_key', 'source_account_id', 'destination_account_id'],
                'contra_transfer_drafts_scope_unique',
            );
            $table->index(['state', 'transfer_date'], 'contra_transfer_drafts_state_date');
        });
        DB::statement("ALTER TABLE contra_transfer_drafts ADD CONSTRAINT contra_transfer_drafts_state_valid CHECK (
            source_account_id <> destination_account_id
            AND amount_bdt > 0
            AND length(trim(reference_note)) > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('contra_transfer_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('transfer_key');
            $table->foreign('transfer_key')->references('transfer_key')->on('contra_transfer_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['transfer_key', 'after_version']);
        });
        DB::statement("ALTER TABLE contra_transfer_events ADD CONSTRAINT contra_transfer_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('contra_transfer_postings', function (Blueprint $table): void {
            $table->uuid('transfer_key')->primary();
            $table->foreignId('source_account_id');
            $table->foreignId('destination_account_id');
            $table->foreign(['transfer_key', 'source_account_id', 'destination_account_id'], 'contra_transfer_postings_scope_fk')
                ->references(['transfer_key', 'source_account_id', 'destination_account_id'])
                ->on('contra_transfer_drafts')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->decimal('amount_bdt', 36, 2);
            $table->date('posting_date');
            $table->char('posting_hash', 64);
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('posted_at');
        });
        DB::statement('ALTER TABLE contra_transfer_postings ADD CONSTRAINT contra_transfer_postings_valid CHECK (
            amount_bdt > 0 AND source_account_id <> destination_account_id)');
    }

    /** Destructive development reversal only; never approved cleanup of posted contra history. */
    public function down(): void
    {
        Schema::dropIfExists('contra_transfer_postings');
        Schema::dropIfExists('contra_transfer_events');
        Schema::dropIfExists('contra_transfer_drafts');
    }
};
