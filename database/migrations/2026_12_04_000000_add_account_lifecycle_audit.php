<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only. No account creation, permission grant, activation or mail delivery. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->integer('account_access_version')->default(1);
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_access_version_positive CHECK (account_access_version > 0)');

        Schema::create('account_lifecycle_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->string('before_state', 16)->nullable();
            $table->string('after_state', 16);
            $table->integer('after_access_version');
            $table->timestampTz('occurred_at');
            $table->index(['user_id', 'id']);
        });
        DB::statement("ALTER TABLE account_lifecycle_audit_events ADD CONSTRAINT account_lifecycle_transition CHECK ((action = 'created_pending' AND before_state IS NULL AND after_state = 'pending') OR (before_state IS NOT NULL AND ((action = 'invitation_prepared' AND before_state = 'pending' AND after_state = 'pending') OR (action = 'invitation_activated' AND before_state = 'pending' AND after_state = 'active') OR (action = 'disabled' AND before_state = 'active' AND after_state = 'disabled') OR (action = 'reactivated' AND before_state = 'disabled' AND after_state = 'active'))))");
        DB::statement('ALTER TABLE account_lifecycle_audit_events ADD CONSTRAINT account_lifecycle_version_positive CHECK (after_access_version > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_lifecycle_audit_events');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('account_access_version');
        });
    }
};
