<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only; does not grant administrator permissions or create assignments. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->integer('warehouse_assignment_version')->default(1);
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT warehouse_assignment_version_positive CHECK (warehouse_assignment_version > 0)');
        Schema::create('warehouse_assignment_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->integer('after_version');
            $table->jsonb('before_warehouse_ids');
            $table->jsonb('after_warehouse_ids');
            $table->timestampTz('occurred_at');
            $table->unique(['user_id', 'after_version']);
        });
        DB::statement('ALTER TABLE warehouse_assignment_audit_events ADD CONSTRAINT warehouse_assignment_audit_version CHECK (after_version > 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_assignment_audit_events');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('warehouse_assignment_version');
        });
    }
};
