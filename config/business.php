<?php

declare(strict_types=1);

return [
    'currency' => env('APP_CURRENCY', 'BDT'),
    'delivery_costing_method' => env('SHADE_ERP_DELIVERY_COSTING_METHOD', 'weighted_average'),
    'display_date_format' => env('APP_DATE_FORMAT', 'd-m-Y'),
    'fiscal_year_start_month' => (int) env('APP_FISCAL_YEAR_START_MONTH', 7),
    'runtime_enabled' => (bool) env('SHADE_ERP_RUNTIME_ENABLED', env('APP_ENV') !== 'testing'),
    'mfa_required' => (bool) env('SHADE_ERP_MFA_REQUIRED', true),
    'coa' => [
        'cash_in_hand' => '1110',
        'cash_at_bank' => '1120',
        'accounts_receivable' => '1130',
        'inventory_control' => '1210',
        'input_vat' => '1410',
        'advance_ait_receivable' => '1420',
        'accounts_payable' => '2100',
        'customer_advances' => env('SHADE_ERP_CUSTOMER_ADVANCES_CODE', '2200'),
        'withheld_ait_payable' => '2210',
        'output_vat_payable' => '2310',
        'output_ait_payable' => '2320',
        'owners_equity' => '3100',
        'retained_earnings' => '3200',
        'sales_revenue' => '4100',
        'freight_recovery' => '4150',
        'other_sales_charges' => '4160',
        'purchase_discount' => '4210',
        'cogs' => '5100',
        'sales_discount' => '5150',
        'freight_expense' => '5205',
        'other_purchase_charges' => '5210',
        'ait_surcharge_expense' => '5220',
        'inventory_adjustment_loss' => '5300',
    ],
];
