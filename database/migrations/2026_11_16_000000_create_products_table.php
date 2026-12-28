<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** PostgreSQL migration source only; never run against an unapproved instance. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 255);
            $table->string('name', 255);
            $table->string('unit', 100);
            $table->timestampsTz();
        });

        DB::statement('CREATE UNIQUE INDEX products_code_case_insensitive_unique ON products (lower(code))');
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
