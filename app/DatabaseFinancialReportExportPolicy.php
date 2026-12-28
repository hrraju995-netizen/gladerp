<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Validates actor identity and report cutoff boundaries for Financial Report exports (Q33).
 */
final class DatabaseFinancialReportExportPolicy implements FinancialReportExportAuthorization
{
    public function authorize(
        FinancialReportExportKind $kind,
        FinancialReportExportFormat $format,
        ?string $fromDate,
        string $toDate,
        int $actorId,
    ): void {
        if ($actorId < 1) {
            throw new DomainException('Financial report export requires a valid actor identity.');
        }

        $normalizedTo = SupplierPaymentDocument::validateCalendarDate($toDate);
        if (in_array($kind, [FinancialReportExportKind::TrialBalance, FinancialReportExportKind::BalanceSheet], true)) {
            if ($fromDate !== null) {
                throw new DomainException('Point-in-time financial exports cannot include a from_date.');
            }

            return;
        }

        if ($fromDate === null) {
            throw new DomainException('Period financial exports require both from_date and to_date.');
        }

        $normalizedFrom = SupplierPaymentDocument::validateCalendarDate($fromDate);
        if ($normalizedFrom > $normalizedTo) {
            throw new DomainException('Financial report export from_date must not exceed to_date.');
        }
    }
}
