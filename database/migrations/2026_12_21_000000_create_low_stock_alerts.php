<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Per-warehouse low-stock threshold definitions, change events, and alert
 * acknowledgment audit schema. Unexecuted source; no thresholds or recipients seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('low_stock_thresholds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('minimum_quantity', 24, 6);
            $table->decimal('reorder_target_quantity', 24, 6)->nullable();
            $table->string('note', 250)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('version');
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['warehouse_id', 'product_id'], 'low_stock_thresholds_wh_product_unique');
            $table->index(['warehouse_id', 'is_active'], 'low_stock_thresholds_wh_active');
        });
        DB::statement('ALTER TABLE low_stock_thresholds ADD CONSTRAINT low_stock_thresholds_valid CHECK (
            minimum_quantity > 0
            AND minimum_quantity < 1000000000000000000
            AND (reorder_target_quantity IS NULL
                OR (reorder_target_quantity >= minimum_quantity AND reorder_target_quantity < 1000000000000000000))
            AND (note IS NULL OR length(trim(note)) > 0)
            AND version > 0)');

        Schema::create('low_stock_threshold_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('threshold_id')->constrained('low_stock_thresholds')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->integer('after_version');
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
            $table->unique(['threshold_id', 'after_version'], 'low_stock_threshold_events_version_unique');
        });
        DB::statement("ALTER TABLE low_stock_threshold_events ADD CONSTRAINT low_stock_threshold_events_valid CHECK (
            ((action = 'created' AND after_version = 1 AND before_values IS NULL)
                OR (action IN ('revised', 'deactivated', 'reactivated') AND after_version > 1 AND before_values IS NOT NULL)))");

        Schema::create('low_stock_alert_acknowledgments', function (Blueprint $table): void {
            $table->uuid('acknowledgment_key')->primary();
            $table->foreignId('threshold_id')->constrained('low_stock_thresholds')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('on_hand_quantity', 24, 6);
            $table->decimal('minimum_quantity', 24, 6);
            $table->string('note', 250);
            $table->char('acknowledgment_hash', 64);
            $table->foreignId('acknowledged_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('acknowledged_at');
            $table->index(['threshold_id', 'acknowledged_at'], 'low_stock_ack_threshold_time');
        });
        DB::statement('ALTER TABLE low_stock_alert_acknowledgments ADD CONSTRAINT low_stock_ack_valid CHECK (
            on_hand_quantity >= 0
            AND minimum_quantity > 0
            AND on_hand_quantity <= minimum_quantity
            AND length(trim(note)) > 0)');
    }

    /** Destructive development reversal only; never approved cleanup of alert audit history. */
    public function down(): void
    {
        Schema::dropIfExists('low_stock_alert_acknowledgments');
        Schema::dropIfExists('low_stock_threshold_events');
        Schema::dropIfExists('low_stock_thresholds');
    }
};
