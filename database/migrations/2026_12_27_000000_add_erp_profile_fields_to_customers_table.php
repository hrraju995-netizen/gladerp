<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('company_name', 255)->nullable()->after('name');
            $table->string('contact_person', 255)->nullable()->after('company_name');
            $table->string('alt_phone', 64)->nullable()->after('phone');
            $table->string('email', 255)->nullable()->after('alt_phone');
            $table->string('customer_group', 100)->nullable()->after('email');
            $table->string('tax_id', 100)->nullable()->after('customer_group');
            $table->string('district', 120)->nullable()->after('tax_id');
            $table->string('area', 160)->nullable()->after('district');
            $table->text('shipping_address')->nullable()->after('address');
            $table->decimal('credit_limit_bdt', 18, 2)->nullable()->after('shipping_address');
            $table->integer('credit_days')->nullable()->after('credit_limit_bdt');
            $table->string('salesperson', 160)->nullable()->after('credit_days');
            $table->decimal('opening_advance_bdt', 18, 2)->default('0.00')->after('salesperson');
            $table->text('notes')->nullable()->after('opening_advance_bdt');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn([
                'company_name',
                'contact_person',
                'alt_phone',
                'email',
                'customer_group',
                'tax_id',
                'district',
                'area',
                'shipping_address',
                'credit_limit_bdt',
                'credit_days',
                'salesperson',
                'opening_advance_bdt',
                'notes',
            ]);
        });
    }
};
