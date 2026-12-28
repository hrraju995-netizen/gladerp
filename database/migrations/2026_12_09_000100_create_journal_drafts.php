<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('draft_key');
            $table->char('review_hash', 64);
            $table->jsonb('review_snapshot');
            $table->timestampTz('created_at');
            $table->unique(['created_by', 'draft_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_drafts');
    }
};
