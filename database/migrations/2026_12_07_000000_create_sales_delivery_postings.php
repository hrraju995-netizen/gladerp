<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_delivery_postings', function (Blueprint $table): void {
            $table->uuid('delivery_key')->primary();
            $table->uuid('order_key')->index();
            $table->foreign(['delivery_key', 'order_key'])->references(['draft_key', 'order_key'])
                ->on('trade_fulfilment_drafts')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->integer('delivery_version');
            $table->char('delivery_hash', 64);
            $table->timestampTz('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_delivery_postings');
    }
};
