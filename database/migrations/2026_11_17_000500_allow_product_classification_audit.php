<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Unexecuted source. Historical audit payloads are preserved without rewriting. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE product_audit_events DROP CONSTRAINT product_audit_action_valid');
        DB::statement("ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_action_valid CHECK (action IN ('created', 'name_updated', 'deactivated', 'details_updated'))");
    }

    /** Will reject if classification history exists; never delete history to force rollback. */
    public function down(): void
    {
        DB::statement('ALTER TABLE product_audit_events DROP CONSTRAINT product_audit_action_valid');
        DB::statement("ALTER TABLE product_audit_events ADD CONSTRAINT product_audit_action_valid CHECK (action IN ('created', 'name_updated', 'deactivated'))");
    }
};
