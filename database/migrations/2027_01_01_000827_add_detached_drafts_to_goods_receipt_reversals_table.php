<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipt_reversals', function (Blueprint $table): void {
            $table->jsonb('detached_drafts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_reversals', function (Blueprint $table): void {
            $table->dropColumn('detached_drafts');
        });
    }
};
