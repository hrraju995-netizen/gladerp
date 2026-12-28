<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipt_postings', function (Blueprint $table): void {
            $table->uuid('receipt_key')->primary();
            $table->uuid('order_key');
            $table->foreign(['receipt_key', 'order_key'])->references(['draft_key', 'order_key'])
                ->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->integer('receipt_version');
            $table->char('receipt_hash', 64);
            $table->timestampTz('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_postings');
    }
};
