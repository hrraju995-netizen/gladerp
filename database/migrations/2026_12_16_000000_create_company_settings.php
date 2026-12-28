<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Single-company profile and audit trail with locked Bangladesh regional defaults
 * (BDT, Asia/Dhaka, d-m-Y, July fiscal start). Unexecuted source; nothing seeded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('company_name', 200);
            $table->string('legal_name', 200)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('tax_registration_number', 80)->nullable();
            $table->char('currency_code', 3)->default('BDT');
            $table->string('timezone', 64)->default('Asia/Dhaka');
            $table->string('display_date_format', 16)->default('d-m-Y');
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(7);
            $table->integer('version')->default(1);
            $table->char('content_hash', 64);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE company_settings ADD CONSTRAINT company_settings_singleton_and_region_valid CHECK (
            id = 1
            AND version > 0
            AND length(trim(company_name)) > 0
            AND currency_code = 'BDT'
            AND timezone = 'Asia/Dhaka'
            AND display_date_format = 'd-m-Y'
            AND fiscal_year_start_month = 7)");

        Schema::create('company_settings_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('company_settings_id');
            $table->foreign('company_settings_id')
                ->references('id')->on('company_settings')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->integer('after_version')->unique();
            $table->jsonb('before_values')->nullable();
            $table->jsonb('after_values');
            $table->timestampTz('recorded_at');
        });
        DB::statement("ALTER TABLE company_settings_events ADD CONSTRAINT company_settings_events_valid CHECK (
            company_settings_id = 1
            AND ((action = 'initialized' AND after_version = 1 AND before_values IS NULL)
                OR (action = 'updated' AND after_version > 1 AND before_values IS NOT NULL)))");
    }

    /** Destructive development reversal only; never approved cleanup of company audit history. */
    public function down(): void
    {
        Schema::dropIfExists('company_settings_events');
        Schema::dropIfExists('company_settings');
    }
};
