<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Unexecuted draft storage source. Approval never inserts stock ledger movements. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stock_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->date('effective_date');
            $table->string('evidence_reference');
            $table->string('state', 16)->default('draft');
            $table->integer('version')->default(1);
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('last_editor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->char('content_hash', 64);
            $table->char('approved_content_hash', 64)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE opening_stock_documents ADD CONSTRAINT opening_version_positive CHECK (version > 0)');
        DB::statement("ALTER TABLE opening_stock_documents ADD CONSTRAINT opening_state_approval CHECK ((state = 'draft' AND submitted_by IS NULL AND approved_by IS NULL AND approved_content_hash IS NULL) OR (state = 'submitted' AND submitted_by IS NOT NULL AND approved_by IS NULL AND approved_content_hash IS NULL) OR (state = 'approved' AND submitted_by IS NOT NULL AND approved_by IS NOT NULL AND approved_content_hash IS NOT NULL AND approved_content_hash = content_hash AND approved_by <> creator_id AND approved_by <> last_editor_id AND approved_by <> submitted_by))");
        Schema::create('opening_stock_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('opening_stock_documents')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('position');
            $table->decimal('quantity', 24, 6);
            $table->unique(['document_id', 'product_id']);
            $table->unique(['document_id', 'position']);
        });
        DB::statement('ALTER TABLE opening_stock_lines ADD CONSTRAINT opening_line_valid CHECK (position BETWEEN 1 AND 1000 AND quantity > 0 AND quantity < 1000000000000000000)');
        Schema::create('opening_stock_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained('opening_stock_documents')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->text('reason')->nullable();
            $table->timestampTz('recorded_at');
            $table->unique(['document_id', 'after_version']);
        });
        DB::statement("ALTER TABLE opening_stock_events ADD CONSTRAINT opening_event_valid CHECK (after_version > 0 AND action IN ('created', 'revised', 'submitted', 'approved', 'returned'))");
    }

    /** Destructive development reversal only; not an approved operational recovery plan. */
    public function down(): void
    {
        Schema::dropIfExists('opening_stock_events');
        Schema::dropIfExists('opening_stock_lines');
        Schema::dropIfExists('opening_stock_documents');
    }
};
