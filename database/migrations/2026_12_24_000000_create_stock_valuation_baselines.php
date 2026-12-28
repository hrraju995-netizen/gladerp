<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-entry cost baseline tables for Opening Stock and positive Stock Adjustments (Q19).
 * Purchase receipt costs are derived from approved supplier_bill_allocation_lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stock_unit_costs', function (Blueprint $table): void {
            $table->foreignId('stock_ledger_entry_id')->primary()->constrained('stock_ledger_entries')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('unit_cost_bdt', 18, 6);
            $table->decimal('total_cost_bdt', 36, 2);
            $table->string('evidence_reference', 120);
            $table->char('content_hash', 64);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
        });
        DB::statement('ALTER TABLE opening_stock_unit_costs ADD CONSTRAINT opening_stock_unit_costs_valid CHECK (
            unit_cost_bdt > 0 AND total_cost_bdt > 0 AND length(trim(evidence_reference)) > 0 AND length(trim(content_hash)) = 64)');

        Schema::create('stock_adjustment_unit_costs', function (Blueprint $table): void {
            $table->foreignId('stock_ledger_entry_id')->primary()->constrained('stock_ledger_entries')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('unit_cost_bdt', 18, 6);
            $table->decimal('total_cost_bdt', 36, 2);
            $table->string('evidence_reference', 120);
            $table->char('content_hash', 64);
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
        });
        DB::statement('ALTER TABLE stock_adjustment_unit_costs ADD CONSTRAINT stock_adjustment_unit_costs_valid CHECK (
            unit_cost_bdt > 0 AND total_cost_bdt > 0 AND length(trim(evidence_reference)) > 0 AND length(trim(content_hash)) = 64)');
    }

    /** Destructive development reversal only; never approved cleanup of cost baselines. */
    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_unit_costs');
        Schema::dropIfExists('opening_stock_unit_costs');
    }
};
