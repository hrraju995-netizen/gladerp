<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal Period Close & Reopen governance workflow and execution audit schema
 * governing `fiscal_period_locks`. Unexecuted source; no permissions seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_period_lock_requests', function (Blueprint $table): void {
            $table->uuid('request_key')->primary();
            $table->string('action', 16);
            $table->string('fiscal_year_code', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->unsignedBigInteger('target_lock_id')->nullable();
            $table->string('reason', 1000);
            $table->char('creation_hash', 64);
            $table->char('content_hash', 64);
            $table->char('approved_content_hash', 64)->nullable();
            $table->string('state', 16)->default('draft');
            $table->integer('version');
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(
                ['request_key', 'action', 'fiscal_year_code', 'start_date', 'end_date'],
                'fpl_requests_scope_unique',
            );
            $table->index(['fiscal_year_code', 'state'], 'fpl_requests_fy_state');
        });
        DB::statement("ALTER TABLE fiscal_period_lock_requests ADD CONSTRAINT fpl_requests_state_valid CHECK (
            start_date <= end_date
            AND length(trim(fiscal_year_code)) > 0
            AND length(trim(reason)) > 0
            AND ((action = 'lock' AND target_lock_id IS NULL)
                OR (action = 'reopen' AND target_lock_id IS NOT NULL AND target_lock_id > 0))
            AND version > 0
            AND ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL
                    AND (version <> 1 OR creator_id = last_editor_id))
                OR (state = 'submitted' AND version >= 2 AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL)
                OR (state = 'approved' AND version >= 3 AND submitted_by IS NOT NULL AND approved_by IS NOT NULL
                    AND approved_content_hash = content_hash
                    AND approved_by NOT IN (creator_id, last_editor_id, submitted_by))))");

        Schema::create('fiscal_period_lock_events', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_key');
            $table->foreign('request_key')->references('request_key')->on('fiscal_period_lock_requests')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->string('reason', 1000)->nullable();
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['request_key', 'after_version']);
        });
        DB::statement("ALTER TABLE fiscal_period_lock_events ADD CONSTRAINT fpl_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'submit', 'approve', 'return') AND after_version > 1 AND before_values IS NOT NULL))
            AND ((action = 'return' AND reason IS NOT NULL AND length(trim(reason)) > 0)
                OR (action <> 'return' AND reason IS NULL)))");

        Schema::create('fiscal_period_lock_executions', function (Blueprint $table): void {
            $table->uuid('request_key')->primary();
            $table->string('action', 16);
            $table->string('fiscal_year_code', 16);
            $table->date('start_date');
            $table->date('end_date');
            $table->foreign(['request_key', 'action', 'fiscal_year_code', 'start_date', 'end_date'], 'fpl_executions_scope_fk')
                ->references(['request_key', 'action', 'fiscal_year_code', 'start_date', 'end_date'])
                ->on('fiscal_period_lock_requests')->restrictOnDelete();
            $table->unsignedBigInteger('lock_id');
            $table->char('execution_hash', 64);
            $table->foreignId('executed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('executed_at');
            $table->index(['fiscal_year_code', 'executed_at'], 'fpl_executions_fy_time');
        });
        DB::statement("ALTER TABLE fiscal_period_lock_executions ADD CONSTRAINT fpl_executions_valid CHECK (
            action IN ('lock', 'reopen')
            AND start_date <= end_date
            AND lock_id > 0)");
    }

    /** Destructive development reversal only; never approved cleanup of period lock history. */
    public function down(): void
    {
        Schema::dropIfExists('fiscal_period_lock_executions');
        Schema::dropIfExists('fiscal_period_lock_events');
        Schema::dropIfExists('fiscal_period_lock_requests');
    }
};
