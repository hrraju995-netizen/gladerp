<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipt_reversals', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->foreign('receipt_key')->references('receipt_key')->on('goods_receipt_postings')->restrictOnDelete();
            $table->uuid('reversal_key')->unique();
            $table->jsonb('journal_ids');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('posting_date');
            $table->string('reversal_reason', 1000);
            $table->timestampTz('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_reversals');
    }
};
