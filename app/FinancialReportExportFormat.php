<?php

declare(strict_types=1);

namespace App;

/**
 * Supported export output formats for audited financial reports.
 */
enum FinancialReportExportFormat: string
{
    case Csv = 'csv';
    case PrintHtml = 'print_html';

    public function contentType(): string
    {
        return match ($this) {
            self::Csv => 'text/csv; charset=UTF-8',
            self::PrintHtml => 'text/html; charset=UTF-8',
        };
    }

    public function extension(): string
    {
        return match ($this) {
            self::Csv => 'csv',
            self::PrintHtml => 'html',
        };
    }
}
