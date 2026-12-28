<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * First-stage Purchase Return (against posted Goods Receipt) and Sales Return
 * (against posted Sales Delivery) workflow and posting audit schema.
 * Unexecuted source; no returns, financial reversals, or permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_return_drafts', function (Blueprint $table): void {
            $table->uuid('return_key')->primary();
            $table->string('order_kind', 16);
            $table->uuid('fulfilment_key');
            $table->integer('fulfilment_version');
            $table->uuid('order_key');
            $table->foreign(['fulfilment_key', 'order_key'], 'trade_return_drafts_fulfilment_fk')
                ->references(['draft_key', 'order_key'])->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('return_date');
            $table->string('reason', 1000);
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
            $table->unique(['return_key', 'order_kind', 'warehouse_id'], 'trade_return_drafts_scope_unique');
            $table->index(['fulfilment_key', 'state'], 'trade_return_drafts_fulfilment_state');
        });
        DB::statement("ALTER TABLE trade_return_drafts ADD CONSTRAINT trade_return_drafts_state_valid CHECK (
            ((order_kind = 'purchase' AND supplier_id IS NOT NULL AND customer_id IS NULL)
                OR (order_kind = 'sales' AND customer_id IS NOT NULL AND supplier_id IS NULL))
            AND fulfilment_version >= 3
            AND length(trim(reason)) > 0
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('trade_return_draft_lines', function (Blueprint $table): void {
            $table->uuid('return_key');
            $table->foreign('return_key')->references('return_key')->on('trade_return_drafts')->restrictOnDelete();
            $table->integer('position');
            $table->uuid('order_line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->string('condition_note', 250);
            $table->primary(['return_key', 'position']);
            $table->unique(['return_key', 'order_line_key'], 'trade_return_lines_order_line_unique');
        });
        DB::statement('ALTER TABLE trade_return_draft_lines ADD CONSTRAINT trade_return_draft_lines_valid CHECK (
            position >= 1 AND quantity > 0 AND quantity < 1000000000000000000 AND length(trim(condition_note)) > 0)');

        Schema::create('trade_return_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('return_key');
            $table->foreign('return_key')->references('return_key')->on('trade_return_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['return_key', 'after_version']);
        });
        DB::statement("ALTER TABLE trade_return_events ADD CONSTRAINT trade_return_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('trade_return_postings', function (Blueprint $table): void {
            $table->uuid('return_key')->primary();
            $table->string('order_kind', 16);
            $table->uuid('fulfilment_key');
            $table->uuid('order_key');
            $table->foreignId('warehouse_id');
            $table->foreign(['return_key', 'order_kind', 'warehouse_id'], 'trade_return_postings_scope_fk')
                ->references(['return_key', 'order_kind', 'warehouse_id'])
                ->on('trade_return_drafts')->restrictOnDelete();
            $table->foreign(['fulfilment_key', 'order_key'], 'trade_return_postings_fulfilment_fk')
                ->references(['draft_key', 'order_key'])
                ->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->integer('return_version');
            $table->char('return_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->index(['fulfilment_key', 'order_kind'], 'trade_return_postings_fulfilment_kind');
        });
        DB::statement("ALTER TABLE trade_return_postings ADD CONSTRAINT trade_return_postings_valid CHECK (
            order_kind IN ('purchase', 'sales') AND return_version >= 3)");
    }

    /** Destructive development reversal only; never approved cleanup of posted return history. */
    public function down(): void
    {
        Schema::dropIfExists('trade_return_postings');
        Schema::dropIfExists('trade_return_events');
        Schema::dropIfExists('trade_return_draft_lines');
        Schema::dropIfExists('trade_return_drafts');
    }
};
