<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only; requires the separately approved PostgreSQL migration harness. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->integer('version')->default(1);
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_version_positive CHECK (version > 0)');
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    }
};
