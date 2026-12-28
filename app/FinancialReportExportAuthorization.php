<?php

declare(strict_types=1);

namespace App;

/**
 * Fail-closed export policy boundary for scoped financial statements and books.
 *
 * Intentionally left unbound until export formats, field visibility, retention,
 * and authorization scope rules (Q33) are finalized and explicitly bound.
 */
interface FinancialReportExportAuthorization
{
    public function authorize(
        FinancialReportExportKind $kind,
        FinancialReportExportFormat $format,
        ?string $fromDate,
        string $toDate,
        int $actorId,
    ): void;
}
