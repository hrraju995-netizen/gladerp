<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Role-based and user-wise explicit permission matrix schema (Q03).
 * Unexecuted source; does not seed default grants or alter administrator_access.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_permission_profiles', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->integer('version');
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 255);
            $table->char('content_hash', 64);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE user_permission_profiles ADD CONSTRAINT user_perm_profiles_valid CHECK (
            version > 0 AND updated_by <> user_id AND length(trim(reason)) > 0 AND length(trim(content_hash)) = 64)');

        Schema::create('user_role_assignments', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 48);
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('assigned_at');
            $table->primary(['user_id', 'role'], 'user_role_assignments_pk');
            $table->index(['role', 'user_id'], 'user_role_assignments_role_idx');
        });
        DB::statement("ALTER TABLE user_role_assignments ADD CONSTRAINT user_role_assignments_valid CHECK (
            role IN ('system_administrator', 'executive_viewer', 'operations_manager', 'accountant',
                'purchase_officer', 'sales_officer', 'warehouse_keeper', 'auditor')
            AND assigned_by <> user_id)");

        Schema::create('user_permission_overrides', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('ability', 96);
            $table->string('effect', 8);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('updated_at');
            $table->primary(['user_id', 'ability'], 'user_perm_overrides_pk');
        });
        DB::statement("ALTER TABLE user_permission_overrides ADD CONSTRAINT user_perm_overrides_valid CHECK (
            effect IN ('grant', 'revoke') AND length(trim(ability)) > 0 AND updated_by <> user_id)");

        Schema::create('user_permission_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->integer('after_version');
            $table->string('reason', 255);
            $table->jsonb('before_snapshot')->nullable();
            $table->jsonb('after_snapshot');
            $table->timestampTz('occurred_at');
            $table->unique(['user_id', 'after_version'], 'user_perm_audit_user_version_uq');
            $table->index(['actor_id', 'occurred_at'], 'user_perm_audit_actor_time_idx');
        });
        DB::statement('ALTER TABLE user_permission_audit_events ADD CONSTRAINT user_perm_audit_valid CHECK (
            after_version > 0 AND actor_id <> user_id AND length(trim(reason)) > 0)');
    }

    /** Destructive development reversal only; never approved cleanup of permission audit history. */
    public function down(): void
    {
        Schema::dropIfExists('user_permission_audit_events');
        Schema::dropIfExists('user_permission_overrides');
        Schema::dropIfExists('user_role_assignments');
        Schema::dropIfExists('user_permission_profiles');
    }
};
