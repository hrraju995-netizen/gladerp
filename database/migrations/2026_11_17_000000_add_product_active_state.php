<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Unexecuted source. Existing rows require an approved state/backfill review. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true);
        });
        DB::statement('ALTER TABLE product_audit_events DROP CONSTRAINT product_audit_action_valid');
        DB::statement("ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_action_valid CHECK (action IN ('created', 'name_updated', 'deactivated'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE product_audit_events DROP CONSTRAINT product_audit_action_valid');
        DB::statement("ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_action_valid CHECK (action IN ('created', 'name_updated'))");
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('is_active');
        });
    }
};
