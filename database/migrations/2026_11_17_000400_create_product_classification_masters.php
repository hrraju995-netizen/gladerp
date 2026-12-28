<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Source only: separate execution approval required; no backfill or access grants. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['categories', 'brands'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('code');
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->integer('version')->default(1);
                $table->timestampsTz();
            });
            DB::statement("CREATE UNIQUE INDEX {$name}_code_unique ON {$name} (lower(code))");
            DB::statement("ALTER TABLE {$name} ADD CONSTRAINT {$name}_version_positive CHECK (version > 0)");
            Schema::create($name.'_audit_events', function (Blueprint $table) use ($name): void {
                $table->id();
                $table->foreignId('record_id')->constrained($name)->restrictOnDelete();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->string('action', 32);
                $table->integer('after_version');
                $table->jsonb('before_values')->nullable();
                $table->jsonb('after_values');
                $table->timestampTz('occurred_at');
                $table->unique(['record_id', 'after_version']);
            });
            DB::statement("ALTER TABLE {$name}_audit_events ADD CONSTRAINT {$name}_audit_action CHECK (action IN ('created', 'updated', 'deactivated'))");
            DB::statement("ALTER TABLE {$name}_audit_events ADD CONSTRAINT {$name}_audit_version_positive CHECK (after_version > 0)");
        }
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('category_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained('brands')->restrictOnDelete();
        });
    }

    /** Destructive reversal source, not an approved operational recovery procedure. */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('brand_id');
            $table->dropConstrainedForeignId('category_id');
        });
        foreach (['brands', 'categories'] as $name) {
            Schema::dropIfExists($name.'_audit_events');
            Schema::dropIfExists($name);
        }
    }
};
