<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable audit trail for scoped Financial Report Exports (Trial Balance,
 * Profit & Loss, Balance Sheet, Day Book). Unexecuted source; no permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_report_export_events', function (Blueprint $table): void {
            $table->uuid('export_key')->primary();
            $table->string('report_kind', 32);
            $table->string('format', 16);
            $table->date('from_date')->nullable();
            $table->date('to_date');
            $table->unsignedInteger('row_count');
            $table->char('payload_sha256', 64);
            $table->foreignId('exported_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('exported_at');
            $table->index(['report_kind', 'exported_at'], 'fin_export_events_kind_time');
            $table->index(['exported_by', 'exported_at'], 'fin_export_events_actor_time');
        });
        DB::statement("ALTER TABLE financial_report_export_events ADD CONSTRAINT fin_export_events_valid CHECK (
            report_kind IN ('trial_balance', 'profit_and_loss', 'balance_sheet', 'day_book')
            AND format IN ('csv', 'print_html')
            AND ((report_kind IN ('profit_and_loss', 'day_book') AND from_date IS NOT NULL AND from_date <= to_date)
                OR (report_kind IN ('trial_balance', 'balance_sheet') AND from_date IS NULL))
            AND length(trim(payload_sha256)) = 64)");
    }

    /** Destructive development reversal only; never approved cleanup of export audit history. */
    public function down(): void
    {
        Schema::dropIfExists('financial_report_export_events');
    }
};
