<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_bill_allocations', function (Blueprint $table): void {
            $table->uuid('allocation_key')->primary();
            $table->uuid('receipt_key');
            $table->foreign('receipt_key')->references('receipt_key')->on('goods_receipt_postings')->restrictOnDelete();
            $table->integer('receipt_version');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->unique(['allocation_key', 'receipt_key'], 'bill_allocation_receipt_unique');
        });
        Schema::create('supplier_bill_allocation_lines', function (Blueprint $table): void {
            $table->uuid('allocation_key');
            $table->uuid('receipt_key');
            $table->uuid('order_line_key');
            $table->decimal('quantity', 24, 6);
            $table->primary(['allocation_key', 'order_line_key']);
            $table->foreign(['allocation_key', 'receipt_key'], 'bill_line_allocation_fk')
                ->references(['allocation_key', 'receipt_key'])->on('supplier_bill_allocations')->restrictOnDelete();
            $table->foreign(['receipt_key', 'order_line_key'], 'bill_line_receipt_fk')
                ->references(['draft_key', 'order_line_key'])->on('trade_fulfilment_draft_lines')->restrictOnDelete();
            $table->index(['receipt_key', 'order_line_key'], 'bill_line_receipt_totals');
        });
        DB::statement('ALTER TABLE supplier_bill_allocation_lines ADD CONSTRAINT bill_line_quantity_valid CHECK (quantity > 0 AND quantity < 1000000000000000000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_allocation_lines');
        Schema::dropIfExists('supplier_bill_allocations');
    }
};
