<?php

declare(strict_types=1);

namespace App;

use DomainException;

/**
 * Bangladesh July-June fiscal year boundary and posting period lock validator.
 */
final readonly class FiscalPeriod
{
    private function __construct(
        public string $calendarDate,
        public string $fiscalYearCode,
        public int $startYear,
        public int $endYear,
        public string $startDate,
        public string $endDate,
        public int $fiscalMonth,
    ) {}

    public static function forDate(string $calendarDate): self
    {
        $normalized = SupplierPaymentDocument::validateCalendarDate($calendarDate);
        $year = (int) substr($normalized, 0, 4);
        $month = (int) substr($normalized, 5, 2);

        if ($month >= 7) {
            $startYear = $year;
            $endYear = $year + 1;
            $fiscalMonth = $month - 6;
        } else {
            $startYear = $year - 1;
            $endYear = $year;
            $fiscalMonth = $month + 6;
        }

        if ($startYear < 1900 || $endYear > 9999) {
            throw new DomainException('Calendar date falls outside supported fiscal years.');
        }

        return new self(
            $normalized,
            sprintf('FY%04d-%04d', $startYear, $endYear),
            $startYear,
            $endYear,
            sprintf('%04d-07-01', $startYear),
            sprintf('%04d-06-30', $endYear),
            $fiscalMonth,
        );
    }

    /**
     * @param  iterable<mixed>  $lockWindows
     */
    public static function assertOpen(string $calendarDate, iterable $lockWindows): self
    {
        $period = self::forDate($calendarDate);

        foreach ($lockWindows as $window) {
            if (is_object($window)) {
                $window = get_object_vars($window);
            }
            if (! is_array($window) || ! array_key_exists('start_date', $window) || ! array_key_exists('end_date', $window)) {
                throw new DomainException('Invalid fiscal period lock window.');
            }
            $start = SupplierPaymentDocument::validateCalendarDate($window['start_date']);
            $end = SupplierPaymentDocument::validateCalendarDate($window['end_date']);
            if ($start > $end) {
                throw new DomainException('Invalid fiscal period lock window.');
            }
            if ($period->calendarDate >= $start && $period->calendarDate <= $end) {
                throw new DomainException('Posting date falls within a locked fiscal period.');
            }
        }

        return $period;
    }
}
