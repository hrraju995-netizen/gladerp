<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Two-stage Warehouse Stock Transfer schema: draft/review/dispatch posting (Stage 1)
 * and partial/full transfer receipt draft/review/posting (Stage 2) linked to
 * stock_ledger_entries. Unexecuted source; no stock balances or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfer_drafts', function (Blueprint $table): void {
            $table->uuid('transfer_key')->primary();
            $table->foreignId('source_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('transfer_date');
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
                ['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'],
                'stock_transfer_drafts_scope_unique',
            );
        });
        DB::statement("ALTER TABLE stock_transfer_drafts ADD CONSTRAINT stock_transfer_drafts_state_valid CHECK (
            source_warehouse_id <> destination_warehouse_id
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('stock_transfer_draft_lines', function (Blueprint $table): void {
            $table->uuid('transfer_key');
            $table->foreign('transfer_key')->references('transfer_key')->on('stock_transfer_drafts')->restrictOnDelete();
            $table->integer('position');
            $table->uuid('line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->primary(['transfer_key', 'position']);
            $table->unique(['transfer_key', 'line_key'], 'stock_transfer_lines_key_unique');
            $table->unique(['transfer_key', 'product_id'], 'stock_transfer_lines_product_unique');
        });
        DB::statement('ALTER TABLE stock_transfer_draft_lines ADD CONSTRAINT stock_transfer_draft_lines_valid CHECK (
            position >= 1 AND quantity > 0 AND quantity < 1000000000000000000)');

        Schema::create('stock_transfer_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('transfer_key');
            $table->foreign('transfer_key')->references('transfer_key')->on('stock_transfer_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['transfer_key', 'after_version']);
        });
        DB::statement("ALTER TABLE stock_transfer_events ADD CONSTRAINT stock_transfer_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('stock_transfer_dispatch_postings', function (Blueprint $table): void {
            $table->uuid('transfer_key')->primary();
            $table->foreignId('source_warehouse_id');
            $table->foreignId('destination_warehouse_id');
            $table->foreign(['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'], 'stock_transfer_dispatch_scope_fk')
                ->references(['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'])
                ->on('stock_transfer_drafts')->restrictOnDelete();
            $table->integer('transfer_version');
            $table->char('transfer_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->unique(
                ['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'],
                'stock_transfer_dispatch_scope_unique',
            );
        });
        DB::statement('ALTER TABLE stock_transfer_dispatch_postings ADD CONSTRAINT stock_transfer_dispatch_postings_valid CHECK (
            transfer_version >= 3 AND source_warehouse_id <> destination_warehouse_id)');

        Schema::create('stock_transfer_dispatch_posting_lines', function (Blueprint $table): void {
            $table->uuid('transfer_key');
            $table->foreign('transfer_key')->references('transfer_key')->on('stock_transfer_dispatch_postings')->restrictOnDelete();
            $table->uuid('line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('dispatch_ledger_entry_id')
                ->constrained('stock_ledger_entries', 'id', 'stock_transfer_dispatch_lines_ledger_fk')
                ->restrictOnDelete();
            $table->unique('dispatch_ledger_entry_id', 'stock_transfer_dispatch_lines_ledger_unique');
            $table->decimal('dispatched_quantity', 24, 6);
            $table->primary(['transfer_key', 'line_key']);
        });
        DB::statement('ALTER TABLE stock_transfer_dispatch_posting_lines ADD CONSTRAINT stock_transfer_dispatch_lines_valid CHECK (
            dispatched_quantity > 0 AND dispatched_quantity < 1000000000000000000)');

        Schema::create('stock_transfer_receipt_drafts', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->uuid('transfer_key');
            $table->integer('transfer_version');
            $table->foreignId('source_warehouse_id');
            $table->foreignId('destination_warehouse_id');
            $table->foreign(['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'], 'stock_transfer_receipt_dispatch_fk')
                ->references(['transfer_key', 'source_warehouse_id', 'destination_warehouse_id'])
                ->on('stock_transfer_dispatch_postings')->restrictOnDelete();
            $table->date('receipt_date');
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
            $table->index(['transfer_key', 'state'], 'stock_transfer_receipt_drafts_transfer_state');
            $table->unique(
                ['receipt_key', 'transfer_key', 'destination_warehouse_id'],
                'stock_transfer_receipt_drafts_scope_unique',
            );
        });
        DB::statement("ALTER TABLE stock_transfer_receipt_drafts ADD CONSTRAINT stock_transfer_receipt_drafts_state_valid CHECK (
            transfer_version >= 3
            AND source_warehouse_id <> destination_warehouse_id
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('stock_transfer_receipt_draft_lines', function (Blueprint $table): void {
            $table->uuid('receipt_key');
            $table->foreign('receipt_key')->references('receipt_key')->on('stock_transfer_receipt_drafts')->restrictOnDelete();
            $table->integer('position');
            $table->uuid('transfer_line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('dispatch_ledger_entry_id')
                ->constrained('stock_ledger_entries', 'id', 'stock_transfer_receipt_lines_ledger_fk')
                ->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->primary(['receipt_key', 'position']);
            $table->unique(['receipt_key', 'transfer_line_key'], 'stock_transfer_receipt_lines_unique');
        });
        DB::statement('ALTER TABLE stock_transfer_receipt_draft_lines ADD CONSTRAINT stock_transfer_receipt_draft_lines_valid CHECK (
            position >= 1 AND quantity > 0 AND quantity < 1000000000000000000)');

        Schema::create('stock_transfer_receipt_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('receipt_key');
            $table->foreign('receipt_key')->references('receipt_key')->on('stock_transfer_receipt_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['receipt_key', 'after_version']);
        });
        DB::statement("ALTER TABLE stock_transfer_receipt_events ADD CONSTRAINT stock_transfer_receipt_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('stock_transfer_receipt_postings', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->uuid('transfer_key');
            $table->foreignId('destination_warehouse_id');
            $table->foreign(['receipt_key', 'transfer_key', 'destination_warehouse_id'], 'stock_transfer_receipt_postings_scope_fk')
                ->references(['receipt_key', 'transfer_key', 'destination_warehouse_id'])
                ->on('stock_transfer_receipt_drafts')->restrictOnDelete();
            $table->foreign('transfer_key')->references('transfer_key')->on('stock_transfer_dispatch_postings')->restrictOnDelete();
            $table->integer('receipt_version');
            $table->char('receipt_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
        });
        DB::statement('ALTER TABLE stock_transfer_receipt_postings ADD CONSTRAINT stock_transfer_receipt_postings_valid CHECK (
            receipt_version >= 3)');
    }

    /** Destructive development reversal only; never approved cleanup of posted transfer history. */
    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_receipt_postings');
        Schema::dropIfExists('stock_transfer_receipt_events');
        Schema::dropIfExists('stock_transfer_receipt_draft_lines');
        Schema::dropIfExists('stock_transfer_receipt_drafts');
        Schema::dropIfExists('stock_transfer_dispatch_posting_lines');
        Schema::dropIfExists('stock_transfer_dispatch_postings');
        Schema::dropIfExists('stock_transfer_events');
        Schema::dropIfExists('stock_transfer_draft_lines');
        Schema::dropIfExists('stock_transfer_drafts');
    }
};
