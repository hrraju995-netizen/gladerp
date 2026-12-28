<?php

declare(strict_types=1);

namespace App;

use App\Models\User;
use Closure;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Unrouted scoped Financial Report Export service supporting Trial Balance,
 * Profit & Loss, Balance Sheet, and Day Book exports in formula-safe CSV and
 * print-ready HTML, backed by an immutable audit trail.
 *
 * Export generation fails closed until a FinancialReportExportAuthorization
 * policy implementation (Q33) is explicitly bound.
 */
final class FinancialReportExportService
{
    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?FinancialReportExportAuthorization $exportAuthorization = null,
    ) {}

    /**
     * @return array{
     *     export_key: string,
     *     replayed: bool,
     *     kind: string,
     *     kind_label: string,
     *     format: string,
     *     from_date: ?string,
     *     to_date: string,
     *     filename: string,
     *     headers: list<string>,
     *     rows: list<list<string>>,
     *     summary: array<string, string>,
     *     row_count: int,
     *     csv: string,
     *     payload_sha256: string,
     * }
     */
    public function exportReport(
        Request $request,
        string $exportKey,
        FinancialReportExportKind|string $kind,
        FinancialReportExportFormat|string $format,
        ?string $fromDate,
        string $toDate,
    ): array {
        $this->requireUuid($exportKey);
        $resolvedKind = $this->resolveKind($kind);
        $resolvedFormat = $this->resolveFormat($format);
        $normalizedTo = SupplierPaymentDocument::validateCalendarDate($toDate);
        $normalizedFrom = null;

        if ($resolvedKind->requiresFromDate()) {
            if ($fromDate === null) {
                throw new DomainException($resolvedKind->label().' export requires from_date.');
            }
            $normalizedFrom = SupplierPaymentDocument::validateCalendarDate($fromDate);
            if ($normalizedFrom > $normalizedTo) {
                throw new DomainException($resolvedKind->label().' export from_date cannot follow to_date.');
            }
        } elseif ($fromDate !== null) {
            throw new DomainException($resolvedKind->label().' export does not accept from_date.');
        }

        $this->authorizeGateOnly($request, 'accounting.reports.export');
        if ($this->exportAuthorization === null) {
            throw new DomainException('Financial report export is unavailable without approved Q33 export policy.');
        }

        return $this->inTransaction(
            $request,
            'accounting.reports.export',
            'Financial report export could not be confirmed. Reconcile using the original export key.',
            function (int $actor) use ($exportKey, $resolvedKind, $resolvedFormat, $normalizedFrom, $normalizedTo): array {
                $this->exportAuthorization->authorize(
                    $resolvedKind,
                    $resolvedFormat,
                    $normalizedFrom,
                    $normalizedTo,
                    $actor,
                );

                $hydrated = $this->hydrateEntries($normalizedFrom, $normalizedTo);
                $report = match ($resolvedKind) {
                    FinancialReportExportKind::TrialBalance => GeneralLedgerReport::trialBalance(
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                    FinancialReportExportKind::ProfitAndLoss => GeneralLedgerReport::profitAndLoss(
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                    FinancialReportExportKind::BalanceSheet => GeneralLedgerReport::balanceSheet(
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                    FinancialReportExportKind::DayBook => ComparativeFinancialReport::dayBook(
                        (string) $normalizedFrom,
                        $normalizedTo,
                        $hydrated['accounts'],
                        $hydrated['entries'],
                    ),
                };

                $formatted = FinancialReportExportFormatter::format(
                    $resolvedKind,
                    $resolvedFormat,
                    $normalizedFrom,
                    $normalizedTo,
                    $report,
                );

                $now = now('UTC');
                $inserted = $this->connection->table('financial_report_export_events')->insertOrIgnore([
                    'export_key' => $exportKey,
                    'report_kind' => $resolvedKind->value,
                    'format' => $resolvedFormat->value,
                    'from_date' => $normalizedFrom,
                    'to_date' => $normalizedTo,
                    'row_count' => $formatted['row_count'],
                    'payload_sha256' => $formatted['payload_sha256'],
                    'exported_by' => $actor,
                    'exported_at' => $now,
                ]);

                $stored = $this->connection->table('financial_report_export_events')->useWritePdo()
                    ->where('export_key', $exportKey)
                    ->lockForUpdate()
                    ->first();

                if (
                    $stored === null
                    || $stored->report_kind !== $resolvedKind->value
                    || $stored->format !== $resolvedFormat->value
                    || $stored->from_date !== $normalizedFrom
                    || $stored->to_date !== $normalizedTo
                    || $this->identity($stored->exported_by) !== $actor
                    || ! is_string($stored->payload_sha256 ?? null)
                    || ! hash_equals($formatted['payload_sha256'], $stored->payload_sha256)
                ) {
                    throw new DomainException('Financial export key conflicts with another report payload or scope.');
                }

                return [
                    'export_key' => $exportKey,
                    'replayed' => $inserted === 0,
                    ...$formatted,
                ];
            },
            true,
        );
    }

    /**
     * @return array{
     *     from_date: string,
     *     to_date: string,
     *     total_exports: int,
     *     events: list<array{
     *         export_key: string,
     *         report_kind: string,
     *         format: string,
     *         from_date: ?string,
     *         to_date: string,
     *         row_count: int,
     *         payload_sha256: string,
     *         exported_by: int,
     *         exported_at: string,
     *     }>,
     * }
     */
    public function auditLog(Request $request, string $fromDate, string $toDate): array
    {
        $from = SupplierPaymentDocument::validateCalendarDate($fromDate);
        $to = SupplierPaymentDocument::validateCalendarDate($toDate);
        if ($from > $to) {
            throw new DomainException('Export audit start date cannot follow end date.');
        }

        return $this->inTransaction(
            $request,
            'accounting.reports.export-audit.view',
            'Financial export audit log could not be verified.',
            function () use ($from, $to): array {
                $rows = $this->connection->table('financial_report_export_events')->useWritePdo()
                    ->where('exported_at', '>=', $from.' 00:00:00+00')
                    ->where('exported_at', '<=', $to.' 23:59:59+00')
                    ->orderBy('exported_at')
                    ->orderBy('export_key')
                    ->get([
                        'export_key',
                        'report_kind',
                        'format',
                        'from_date',
                        'to_date',
                        'row_count',
                        'payload_sha256',
                        'exported_by',
                        'exported_at',
                    ]);

                $events = [];
                foreach ($rows as $row) {
                    $events[] = [
                        'export_key' => (string) $row->export_key,
                        'report_kind' => (string) $row->report_kind,
                        'format' => (string) $row->format,
                        'from_date' => $row->from_date === null ? null : (string) $row->from_date,
                        'to_date' => (string) $row->to_date,
                        'row_count' => (int) $row->row_count,
                        'payload_sha256' => (string) $row->payload_sha256,
                        'exported_by' => $this->identity($row->exported_by),
                        'exported_at' => (string) $row->exported_at,
                    ];
                }

                return [
                    'from_date' => $from,
                    'to_date' => $to,
                    'total_exports' => count($events),
                    'events' => $events,
                ];
            },
        );
    }

    /**
     * @return array{
     *     accounts: array<int, array{code: string, name: string, classification: LedgerAccountClass}>,
     *     entries: list<PostedJournalEntry>,
     * }
     */
    private function hydrateEntries(?string $fromDate, string $toDate): array
    {
        $query = $this->connection->table('journal_entries')->useWritePdo()
            ->where('posting_date', '<=', $toDate);

        if ($fromDate !== null) {
            $query->where('posting_date', '>=', $fromDate);
        }

        $entryRows = $query
            ->orderBy('posting_date')
            ->orderBy('id')
            ->get([
                'id',
                'entry_key',
                'kind',
                'reverses_entry_id',
                'reversal_reason',
                'source_type',
                'source_id',
                'posting_date',
                'posted_by',
            ]);

        if ($entryRows->isEmpty()) {
            return ['accounts' => [], 'entries' => []];
        }

        $entryIds = [];
        foreach ($entryRows as $entryRow) {
            $entryIds[] = $this->identity($entryRow->id);
        }

        $lineRows = $this->connection->table('journal_entry_lines')->useWritePdo()
            ->whereIn('journal_entry_id', $entryIds)
            ->orderBy('journal_entry_id')
            ->orderBy('line_number')
            ->get([
                'journal_entry_id',
                'line_number',
                'account_id',
                'side',
                'amount_bdt',
                'supplier_id',
                'bill_key',
                'customer_id',
                'invoice_key',
            ]);

        $linesByEntry = [];
        $accountIds = [];
        foreach ($lineRows as $lineRow) {
            $entryId = $this->identity($lineRow->journal_entry_id);
            $accountId = $this->identity($lineRow->account_id);
            $accountIds[$accountId] = true;
            $linesByEntry[$entryId][] = [
                'account_id' => $accountId,
                'side' => $lineRow->side,
                'amount_bdt' => SupplierPaymentDocument::normalizeAmount($lineRow->amount_bdt),
                'supplier_id' => ($lineRow->supplier_id ?? null) === null ? null : $this->identity($lineRow->supplier_id),
                'bill_key' => $lineRow->bill_key ?? null,
                'customer_id' => ($lineRow->customer_id ?? null) === null ? null : $this->identity($lineRow->customer_id),
                'invoice_key' => $lineRow->invoice_key ?? null,
            ];
        }

        $accountsById = [];
        if ($accountIds !== []) {
            foreach ($this->connection->table('ledger_accounts')->useWritePdo()
                ->whereIn('id', array_keys($accountIds))
                ->get(['id', 'code', 'name', 'classification']) as $account) {
                $accountsById[$this->identity($account->id)] = [
                    'code' => (string) $account->code,
                    'name' => (string) $account->name,
                    'classification' => LedgerAccountClass::from((string) $account->classification),
                ];
            }
        }

        $entries = [];
        foreach ($entryRows as $row) {
            $entryId = $this->identity($row->id);
            $entries[] = PostedJournalEntry::restore(
                $entryId,
                (string) $row->entry_key,
                (string) $row->kind,
                $row->reverses_entry_id === null ? null : $this->identity($row->reverses_entry_id),
                $row->reversal_reason === null ? null : (string) $row->reversal_reason,
                (string) $row->source_type,
                (string) $row->source_id,
                (string) $row->posting_date,
                $this->identity($row->posted_by),
                $linesByEntry[$entryId] ?? [],
            );
        }

        return ['accounts' => $accountsById, 'entries' => $entries];
    }

    private function resolveKind(FinancialReportExportKind|string $kind): FinancialReportExportKind
    {
        if ($kind instanceof FinancialReportExportKind) {
            return $kind;
        }

        $resolved = FinancialReportExportKind::tryFrom($kind);
        if ($resolved === null) {
            throw new DomainException('Unsupported financial report export kind.');
        }

        return $resolved;
    }

    private function resolveFormat(FinancialReportExportFormat|string $format): FinancialReportExportFormat
    {
        if ($format instanceof FinancialReportExportFormat) {
            return $format;
        }

        $resolved = FinancialReportExportFormat::tryFrom($format);
        if ($resolved === null) {
            throw new DomainException('Unsupported financial report export format.');
        }

        return $resolved;
    }

    /**
     * @template T
     *
     * @param  Closure(int): T  $operation
     * @return T
     */
    private function inTransaction(
        Request $request,
        string $ability,
        string $failureMessage,
        Closure $operation,
        bool $preAuthorizedGate = false,
    ): mixed {
        $actor = $preAuthorizedGate ? $this->authorizeMfaOnly($request) : $this->authorize($request, $ability);
        if ($this->connection->getDriverName() !== 'pgsql' || $this->connection->transactionLevel() !== 0) {
            throw new DomainException('Financial report export requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Financial report export requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Financial report export access changed.');
                }

                return $operation($actor);
            }, 1);
        } catch (AuthorizationException|DomainException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new RuntimeException($failureMessage);
        }
    }

    private function authorizeGateOnly(Request $request, string $ability): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated financial report export actor required.');
        }

        $actor = $this->identity($user->getKey());
        $this->gate->forUser($user)->authorize($ability);

        return $actor;
    }

    private function authorizeMfaOnly(Request $request): int
    {
        $user = $request->user('web');
        if (
            ! $user instanceof User
            || ! $request->user() instanceof User
            || (string) $request->user()->getKey() !== (string) $user->getKey()
        ) {
            throw new DomainException('Authenticated financial report export actor required.');
        }

        $actor = $this->identity($user->getKey());

        if (
            ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Financial report export requires current MFA verification.');
        }

        return $actor;
    }

    private function authorize(Request $request, string $ability): int
    {
        $user = $request->user('web');
        $actor = $this->authorizeGateOnly($request, $ability);

        if (
            ! $user instanceof User
            || ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Financial report export requires current MFA verification.');
        }

        return $actor;
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid financial report export UUID.');
            }
        }
    }

    private function identity(mixed $value): int
    {
        if (
            (! is_int($value) && ! is_string($value))
            || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1
            || ! is_int($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))
        ) {
            throw new DomainException('Invalid financial export record identity.');
        }

        return $id;
    }
}
