<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouse-scoped Stock Adjustments & Damages workflow and posting audit schema.
 * Unexecuted source; no stock balances, write-off journals, or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustment_drafts', function (Blueprint $table): void {
            $table->uuid('adjustment_key')->primary();
            $table->string('adjustment_kind', 32);
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('adjustment_date');
            $table->string('reason', 1000);
            $table->string('evidence_reference', 250);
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
                ['adjustment_key', 'adjustment_kind', 'warehouse_id'],
                'stock_adjustment_drafts_scope_unique',
            );
            $table->index(['warehouse_id', 'state'], 'stock_adjustment_drafts_wh_state');
        });
        DB::statement("ALTER TABLE stock_adjustment_drafts ADD CONSTRAINT stock_adjustment_drafts_state_valid CHECK (
            adjustment_kind IN ('damage', 'shortage', 'surplus', 'count_correction_out', 'count_correction_in')
            AND length(trim(reason)) > 0
            AND length(trim(evidence_reference)) > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('stock_adjustment_draft_lines', function (Blueprint $table): void {
            $table->uuid('adjustment_key');
            $table->foreign('adjustment_key')->references('adjustment_key')->on('stock_adjustment_drafts')->restrictOnDelete();
            $table->integer('position');
            $table->uuid('line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->string('note', 250);
            $table->primary(['adjustment_key', 'position']);
            $table->unique(['adjustment_key', 'line_key'], 'stock_adjustment_lines_key_unique');
            $table->unique(['adjustment_key', 'product_id'], 'stock_adjustment_lines_product_unique');
        });
        DB::statement('ALTER TABLE stock_adjustment_draft_lines ADD CONSTRAINT stock_adjustment_draft_lines_valid CHECK (
            position >= 1 AND quantity > 0 AND quantity < 1000000000000000000 AND length(trim(note)) > 0)');

        Schema::create('stock_adjustment_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('adjustment_key');
            $table->foreign('adjustment_key')->references('adjustment_key')->on('stock_adjustment_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['adjustment_key', 'after_version']);
        });
        DB::statement("ALTER TABLE stock_adjustment_events ADD CONSTRAINT stock_adjustment_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('stock_adjustment_postings', function (Blueprint $table): void {
            $table->uuid('adjustment_key')->primary();
            $table->string('adjustment_kind', 32);
            $table->foreignId('warehouse_id');
            $table->foreign(['adjustment_key', 'adjustment_kind', 'warehouse_id'], 'stock_adjustment_postings_scope_fk')
                ->references(['adjustment_key', 'adjustment_kind', 'warehouse_id'])
                ->on('stock_adjustment_drafts')->restrictOnDelete();
            $table->integer('adjustment_version');
            $table->char('adjustment_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->index(['warehouse_id', 'adjustment_kind'], 'stock_adjustment_postings_wh_kind');
        });
        DB::statement("ALTER TABLE stock_adjustment_postings ADD CONSTRAINT stock_adjustment_postings_valid CHECK (
            adjustment_kind IN ('damage', 'shortage', 'surplus', 'count_correction_out', 'count_correction_in')
            AND adjustment_version >= 3)");
    }

    /** Destructive development reversal only; never approved cleanup of posted adjustment history. */
    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_postings');
        Schema::dropIfExists('stock_adjustment_events');
        Schema::dropIfExists('stock_adjustment_draft_lines');
        Schema::dropIfExists('stock_adjustment_drafts');
    }
};
