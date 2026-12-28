<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE supplier_bill_allocation_lines ADD COLUMN unit_price_bdt numeric
            CHECK (unit_price_bdt > 0 AND unit_price_bdt < 1000000000000 AND scale(unit_price_bdt) <= 6)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE supplier_bill_allocation_lines DROP COLUMN unit_price_bdt');
    }
};
