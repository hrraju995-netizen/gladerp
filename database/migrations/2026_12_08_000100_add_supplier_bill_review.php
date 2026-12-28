<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_bill_drafts', function (Blueprint $table): void {
            $table->string('state', 16)->default('draft');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('submitted_at')->nullable();
            $table->char('submitted_hash', 64)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
        });
        DB::statement("ALTER TABLE supplier_bill_drafts ADD CONSTRAINT supplier_bill_review_state CHECK (
            (state = 'draft' AND submitted_by IS NULL AND submitted_at IS NULL AND submitted_hash IS NULL AND approved_by IS NULL AND approved_at IS NULL)
            OR (state IN ('submitted','approved') AND submitted_by IS NOT NULL AND submitted_at IS NOT NULL AND submitted_hash IS NOT NULL
                AND ((state = 'submitted' AND approved_by IS NULL AND approved_at IS NULL)
                    OR (state = 'approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL AND approved_by NOT IN (actor_id, submitted_by)))))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE supplier_bill_drafts DROP CONSTRAINT supplier_bill_review_state');
        Schema::table('supplier_bill_drafts', function (Blueprint $table): void {
            $table->dropForeign(['submitted_by']);
            $table->dropForeign(['approved_by']);
            $table->dropColumn(['state', 'submitted_by', 'submitted_at', 'submitted_hash', 'approved_by', 'approved_at']);
        });
    }
};
