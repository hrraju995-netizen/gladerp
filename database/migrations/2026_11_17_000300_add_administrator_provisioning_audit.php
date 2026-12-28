<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only. The singleton is coordination metadata, never an administrator grant. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('administrator_access', function (Blueprint $table): void {
            $table->integer('version')->default(1);
        });
        DB::statement('ALTER TABLE administrator_access ADD CONSTRAINT administrator_access_version_positive CHECK (version > 0)');
        Schema::create('administrator_provisioning_state', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->foreignId('bootstrapped_user_id')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE administrator_provisioning_state ADD CONSTRAINT administrator_provisioning_singleton CHECK (id = 1)');
        DB::table('administrator_provisioning_state')->insert(['id' => 1, 'bootstrapped_user_id' => null]);
        Schema::create('administrator_access_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->boolean('before_enabled');
            $table->boolean('after_enabled');
            $table->integer('after_version');
            $table->string('operator_reference', 100);
            $table->string('approval_reference', 100);
            $table->timestampTz('occurred_at');
            $table->unique(['user_id', 'after_version']);
        });
        DB::statement("ALTER TABLE administrator_access_audit_events ADD CONSTRAINT administrator_access_audit_transition CHECK ((action IN ('bootstrap', 'grant') AND NOT before_enabled AND after_enabled) OR (action = 'revoke' AND before_enabled AND NOT after_enabled))");
        DB::statement('ALTER TABLE administrator_access_audit_events ADD CONSTRAINT administrator_access_audit_version CHECK (after_version > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('administrator_access_audit_events');
        Schema::dropIfExists('administrator_provisioning_state');
        Schema::table('administrator_access', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
