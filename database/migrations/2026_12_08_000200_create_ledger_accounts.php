<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('classification', 16);
            $table->foreignId('parent_id')->nullable();
            $table->string('parent_kind', 8)->default('group');
            $table->string('kind', 8);
            $table->string('code', 32);
            $table->string('name', 120);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['id', 'classification', 'kind']);
            $table->index(['classification', 'parent_id', 'code']);
        });
        DB::statement("ALTER TABLE ledger_accounts ADD CHECK (classification IN ('assets','liabilities','equity','income','expenses')),
            ADD CHECK (kind IN ('group','ledger') AND parent_kind = 'group'),
            ADD CHECK (parent_id IS NULL OR parent_id < id),
            ADD CHECK (length(trim(code)) > 0 AND code = trim(code) AND length(trim(name)) > 0),
            ADD FOREIGN KEY (parent_id, classification, parent_kind)
                REFERENCES ledger_accounts (id, classification, kind) ON DELETE RESTRICT");
        DB::statement('CREATE UNIQUE INDEX ledger_accounts_code_unique ON ledger_accounts (lower(code))');
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
