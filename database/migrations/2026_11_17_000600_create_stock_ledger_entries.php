<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Unexecuted source; no balances, movements, permissions or approved source documents are seeded. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('source_type', 96);
            $table->string('source_id', 96);
            $table->string('source_line', 96);
            $table->string('kind', 24);
            $table->char('request_hash', 64);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('destination_warehouse_id')->nullable()->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('dispatch_id')->nullable()->constrained('stock_ledger_entries')->restrictOnDelete();
            $table->decimal('quantity', 24, 6);
            $table->decimal('on_hand_before', 24, 6);
            $table->decimal('on_hand_after', 24, 6);
            $table->timestampTz('recorded_at');
            $table->unique(['source_type', 'source_id', 'source_line', 'kind'], 'stock_source_stage_unique');
            $table->index(['product_id', 'warehouse_id', 'id'], 'stock_product_warehouse_order');
            $table->index(['dispatch_id', 'kind'], 'stock_dispatch_receipts');
        });
        DB::statement("ALTER TABLE stock_ledger_entries ADD CONSTRAINT stock_kind_valid CHECK (kind IN ('opening', 'receipt', 'issue', 'transfer_dispatch', 'transfer_receipt'))");
        DB::statement('ALTER TABLE stock_ledger_entries ADD CONSTRAINT stock_quantities_valid CHECK (quantity > 0 AND quantity < 1000000000000000000 AND on_hand_before >= 0 AND on_hand_before < 1000000000000000000 AND on_hand_after >= 0 AND on_hand_after < 1000000000000000000)');
        DB::statement("ALTER TABLE stock_ledger_entries ADD CONSTRAINT stock_balance_step CHECK (on_hand_after = on_hand_before + CASE WHEN kind IN ('opening', 'receipt', 'transfer_receipt') THEN quantity ELSE -quantity END)");
        DB::statement("ALTER TABLE stock_ledger_entries ADD CONSTRAINT stock_transfer_shape CHECK ((kind = 'transfer_dispatch' AND destination_warehouse_id IS NOT NULL AND destination_warehouse_id <> warehouse_id AND dispatch_id IS NULL) OR (kind = 'transfer_receipt' AND destination_warehouse_id IS NULL AND dispatch_id IS NOT NULL AND dispatch_id <> id) OR (kind IN ('opening', 'receipt', 'issue') AND destination_warehouse_id IS NULL AND dispatch_id IS NULL))");
    }

    /** Destructive development reversal only; never approved cleanup of posted history. */
    public function down(): void
    {
        Schema::dropIfExists('stock_ledger_entries');
    }
};
