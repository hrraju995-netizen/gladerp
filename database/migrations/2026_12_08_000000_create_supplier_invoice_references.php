<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_bill_drafts', function (Blueprint $table): void {
            $table->unique(['bill_key', 'supplier_id'], 'bill_supplier_pair_unique');
        });
        Schema::create('supplier_invoice_references', function (Blueprint $table): void {
            $table->uuid('bill_key')->primary();
            $table->foreignId('supplier_id');
            $table->string('invoice_number')->collation('C');
            $table->date('invoice_date');
            $table->unique(['supplier_id', 'invoice_number'], 'supplier_invoice_number_unique');
            $table->foreign(['bill_key', 'supplier_id'], 'invoice_supplier_bill_fk')
                ->references(['bill_key', 'supplier_id'])->on('supplier_bill_drafts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_references');
        Schema::table('supplier_bill_drafts', function (Blueprint $table): void {
            $table->dropUnique('bill_supplier_pair_unique');
        });
    }
};
