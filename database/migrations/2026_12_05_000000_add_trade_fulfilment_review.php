<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trade_fulfilment_drafts', function (Blueprint $table): void {
            $table->string('state', 16)->default('draft');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE trade_fulfilment_drafts ADD CONSTRAINT fulfilment_review_state CHECK (
            (state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL)
            OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL)
            OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                AND approved_by NOT IN (creator_id, last_editor_id, submitted_by)))");
        Schema::table('trade_fulfilment_draft_events', function (Blueprint $table): void {
            $table->string('reason', 1000)->nullable();
        });
        DB::statement("ALTER TABLE trade_fulfilment_draft_events DROP CONSTRAINT trade_fulfilment_event_valid,
            ADD CONSTRAINT trade_fulfilment_event_valid CHECK (
                ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised','submit','approve','return') AND after_version > 1 AND before_values IS NOT NULL))
                AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE trade_fulfilment_draft_events DROP CONSTRAINT trade_fulfilment_event_valid,
            ADD CONSTRAINT trade_fulfilment_event_valid CHECK ((action = 'created' AND after_version = 1 AND before_values IS NULL)
            OR (action = 'revised' AND after_version > 1 AND before_values IS NOT NULL))");
        Schema::table('trade_fulfilment_draft_events', function (Blueprint $table): void {
            $table->dropColumn('reason');
        });
        DB::statement('ALTER TABLE trade_fulfilment_drafts DROP CONSTRAINT fulfilment_review_state');
        Schema::table('trade_fulfilment_drafts', function (Blueprint $table): void {
            $table->dropColumn(['state', 'submitted_by', 'approved_by']);
        });
    }
};
