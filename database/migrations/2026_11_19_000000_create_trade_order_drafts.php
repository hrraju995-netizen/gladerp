<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Unexecuted quantity-draft storage; no prices, taxes, numbering or stock/financial posting. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_order_documents', function (Blueprint $table): void {
            $table->uuid('order_key')->primary();
            $table->string('kind', 16);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('state', 16);
            $table->integer('version');
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->char('creation_hash', 64);
            $table->char('content_hash', 64);
            $table->char('approved_content_hash', 64)->nullable();
            $table->timestampsTz();
            $table->index(['warehouse_id', 'kind', 'state']);
        });
        DB::statement("ALTER TABLE trade_order_documents ADD CONSTRAINT trade_order_party CHECK ((kind = 'purchase' AND supplier_id IS NOT NULL AND customer_id IS NULL) OR (kind = 'sales' AND customer_id IS NOT NULL AND supplier_id IS NULL))");
        DB::statement('ALTER TABLE trade_order_documents ADD CONSTRAINT trade_order_version CHECK (version > 0)');
        DB::statement("ALTER TABLE trade_order_documents ADD CONSTRAINT trade_order_approval CHECK ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL AND (version <> 1 OR creator_id = last_editor_id)) OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL) OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL AND approved_content_hash IS NOT NULL AND approved_content_hash = content_hash AND approved_by <> creator_id AND approved_by <> last_editor_id AND approved_by <> submitted_by))");
        Schema::create('trade_order_lines', function (Blueprint $table): void {
            $table->uuid('order_key');
            $table->foreign('order_key')->references('order_key')->on('trade_order_documents')->restrictOnDelete();
            $table->uuid('line_key');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('position');
            $table->decimal('quantity', 24, 6);
            $table->primary(['order_key', 'line_key']);
            $table->unique(['order_key', 'position']);
        });
        DB::statement('ALTER TABLE trade_order_lines ADD CONSTRAINT trade_order_line_quantity CHECK (position BETWEEN 1 AND 1000 AND quantity > 0 AND quantity < 1000000000000000000)');
        Schema::create('trade_order_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('order_key');
            $table->foreign('order_key')->references('order_key')->on('trade_order_documents')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['order_key', 'after_version']);
        });
        DB::statement("ALTER TABLE trade_order_events ADD CONSTRAINT trade_order_event_valid CHECK (after_version > 0 AND action IN ('created', 'revised', 'submitted', 'approved', 'returned'))");
    }

    /** Destructive development reversal, not authorization for operational cleanup. */
    public function down(): void
    {
        Schema::dropIfExists('trade_order_events');
        Schema::dropIfExists('trade_order_lines');
        Schema::dropIfExists('trade_order_documents');
    }
};
