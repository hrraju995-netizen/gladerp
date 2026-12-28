<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Payable determination source only; no ledger account mapping, GL posting or backfill of approved bills. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_bill_payables', function (Blueprint $table): void {
            $table->uuid('bill_key')->primary();
            $table->foreignId('supplier_id');
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('determined_by')->constrained('users')->restrictOnDelete();
            $table->char('approved_bill_hash', 64);
            $table->decimal('goods_subtotal_bdt', 36, 2);
            $table->decimal('printed_total_bdt', 36, 2);
            $table->decimal('payable_bdt', 36, 2);
            $table->boolean('no_discount_confirmed');
            $table->boolean('no_vat_tax_confirmed');
            $table->boolean('no_ait_confirmed');
            $table->boolean('no_freight_confirmed');
            $table->boolean('no_other_charges_confirmed');
            $table->timestampTz('determined_at');
            $table->foreign(['bill_key', 'supplier_id'], 'payable_supplier_bill_fk')
                ->references(['bill_key', 'supplier_id'])->on('supplier_bill_drafts')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE supplier_bill_payables ADD CONSTRAINT supplier_bill_payable_exact_match CHECK (
            goods_subtotal_bdt > 0
            AND printed_total_bdt = goods_subtotal_bdt
            AND payable_bdt = goods_subtotal_bdt
            AND no_discount_confirmed = true
            AND no_vat_tax_confirmed = true
            AND no_ait_confirmed = true
            AND no_freight_confirmed = true
            AND no_other_charges_confirmed = true)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_bill_payables');
    }
};
