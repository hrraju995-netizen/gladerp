<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_return_reversals', function (Blueprint $table): void {
            $table->uuid('return_key')->primary();
            $table->foreign('return_key')->references('return_key')->on('trade_return_postings')->restrictOnDelete();
            $table->uuid('reversal_key')->unique();
            $table->foreignId('journal_entry_id')->nullable()->unique()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('posting_date');
            $table->string('reversal_reason', 1000);
            $table->timestampTz('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_reversals');
    }
};
