<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Unexecuted source. Reservations and documents must commit together. No expiration/reuse policy. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stock_create_requests', function (Blueprint $table): void {
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('payload_hash', 64);
            $table->foreignId('document_id')->nullable()->constrained('opening_stock_documents')->restrictOnDelete();
            $table->primary(['actor_id', 'request_key']);
            $table->unique('document_id');
        });
    }

    /** Removing these records loses retry protection; not an approved operational cleanup. */
    public function down(): void
    {
        Schema::dropIfExists('opening_stock_create_requests');
    }
};
