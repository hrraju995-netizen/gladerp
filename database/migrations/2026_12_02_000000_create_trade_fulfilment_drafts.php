<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Draft storage source only; no receipt, delivery, stock or financial posting. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_fulfilment_drafts', function (Blueprint $table): void {
            $table->uuid('draft_key')->primary();
            $table->uuid('order_key');
            $table->foreign('order_key')->references('order_key')->on('trade_order_documents')->restrictOnDelete();
            $table->string('order_kind', 16);
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->integer('order_version');
            $table->char('order_content_hash', 64);
            $table->char('creation_hash', 64);
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->integer('version');
            $table->timestampsTz();
            $table->unique(['draft_key', 'order_key']);
            $table->index(['order_key', 'warehouse_id']);
        });
        DB::statement("ALTER TABLE trade_fulfilment_drafts ADD CONSTRAINT trade_fulfilment_kind_valid CHECK (order_kind IN ('purchase', 'sales'))");
        DB::statement('ALTER TABLE trade_fulfilment_drafts ADD CONSTRAINT trade_fulfilment_versions_valid CHECK (version > 0 AND order_version > 0 AND (version <> 1 OR creator_id = last_editor_id))');
        Schema::create('trade_fulfilment_draft_lines', function (Blueprint $table): void {
            $table->uuid('draft_key');
            $table->uuid('order_key');
            $table->uuid('order_line_key');
            $table->foreign(['draft_key', 'order_key'])->references(['draft_key', 'order_key'])->on('trade_fulfilment_drafts')->restrictOnDelete();
            /** Historical line identity is checked by the adapter against the locked order revision. */
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('position');
            $table->decimal('quantity', 24, 6);
            $table->primary(['draft_key', 'order_line_key']);
            $table->unique(['draft_key', 'position']);
        });
        DB::statement('ALTER TABLE trade_fulfilment_draft_lines ADD CONSTRAINT trade_fulfilment_line_valid CHECK (position BETWEEN 1 AND 1000 AND quantity > 0 AND quantity < 1000000000000000000)');
        Schema::create('trade_fulfilment_draft_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('draft_key');
            $table->foreign('draft_key')->references('draft_key')->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['draft_key', 'after_version']);
        });
        DB::statement("ALTER TABLE trade_fulfilment_draft_events ADD CONSTRAINT trade_fulfilment_event_valid CHECK ((action = 'created' AND after_version = 1 AND before_values IS NULL) OR (action = 'revised' AND after_version > 1 AND before_values IS NOT NULL))");
    }

    /** Destructive schema reversal; not authorization for operational cleanup. */
    public function down(): void
    {
        Schema::dropIfExists('trade_fulfilment_draft_events');
        Schema::dropIfExists('trade_fulfilment_draft_lines');
        Schema::dropIfExists('trade_fulfilment_drafts');
    }
};
