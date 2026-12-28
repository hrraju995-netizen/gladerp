<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_bill_drafts', function (Blueprint $table): void {
            $table->uuid('bill_key')->primary();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestampTz('recorded_at');
        });

        Schema::create('supplier_bill_draft_receipts', function (Blueprint $table): void {
            $table->uuid('bill_key');
            $table->uuid('receipt_key');
            $table->uuid('allocation_key')->unique();
            $table->primary(['bill_key', 'receipt_key']);
            $table->foreign('bill_key')->references('bill_key')->on('supplier_bill_drafts')->restrictOnDelete();
            $table->foreign(['allocation_key', 'receipt_key'], 'bill_draft_allocation_receipt_fk')
                ->references(['allocation_key', 'receipt_key'])->on('supplier_bill_allocations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_draft_receipts');
        Schema::dropIfExists('supplier_bill_drafts');
    }
};
