<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only; retention, audit viewing and database privileges require approval. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('occurred_at');
            $table->unique(['product_id', 'after_version']);
        });
        DB::statement("ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_action_valid CHECK (action IN ('created', 'name_updated'))");
        DB::statement('ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_version_positive CHECK (after_version > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_audit_events');
    }
};
