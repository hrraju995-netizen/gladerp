<?php

declare(strict_types=1);

namespace App;

enum LedgerAccountClass: string
{
    case Assets = 'assets';
    case Liabilities = 'liabilities';
    case Equity = 'equity';
    case Income = 'income';
    case Expenses = 'expenses';
}
