<?php

declare(strict_types=1);

namespace App\Http;

use App\FinancialReportExportFormat;
use App\FinancialReportExportKind;
use App\FinancialReportExportService;
use App\TradeOrderInput;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use RuntimeException;

/** Inactive route bundle; export and export-audit permissions precede validation and service resolution. */
final class FinancialReportExportController
{
    public function export(Request $request, string $kind): Response
    {
        Gate::authorize('accounting.reports.export');
        $data = Validator::make([
            'kind' => $kind,
            'payload' => $request->except('_token'),
        ], [
            'kind' => ['required', 'string', 'in:'.implode(',', array_map(static fn (FinancialReportExportKind $item): string => $item->value, FinancialReportExportKind::cases()))],
            'payload' => ['required', 'array:export_key,format,from_date,to_date'],
            'payload.export_key' => TradeOrderInput::keyRules(),
            'payload.format' => ['required', 'string', 'in:'.implode(',', array_map(static fn (FinancialReportExportFormat $item): string => $item->value, FinancialReportExportFormat::cases()))],
            'payload.from_date' => ['nullable', 'string', 'date_format:Y-m-d'],
            'payload.to_date' => ['required', 'string', 'date_format:Y-m-d'],
        ])->validate();

        $payload = $data['payload'];

        try {
            $result = app(FinancialReportExportService::class)->exportReport(
                request: $request,
                exportKey: $payload['export_key'],
                kind: $data['kind'],
                format: $payload['format'],
                fromDate: $payload['from_date'] ?? null,
                toDate: $payload['to_date'],
            );
        } catch (DomainException|InvalidArgumentException) {
            abort(422, 'Financial report export scope, balance, or Q33 export policy is invalid.');
        } catch (RuntimeException) {
            abort(503, 'Financial report export could not be verified.');
        }

        if ($result['format'] === FinancialReportExportFormat::Csv->value) {
            return response($result['csv'], 200, [
                'Content-Type' => FinancialReportExportFormat::Csv->contentType(),
                'Content-Disposition' => 'attachment; filename="'.$result['filename'].'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->view('preview.financial-export-print', $result, 200, ['Cache-Control' => 'no-store']);
    }

    public function auditLog(Request $request): JsonResponse
    {
        Gate::authorize('accounting.reports.export-audit.view');
        $data = Validator::make($request->query(), [
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ])->validate();

        try {
            $log = app(FinancialReportExportService::class)->auditLog(
                $request,
                $data['from_date'],
                $data['to_date'],
            );
        } catch (DomainException|InvalidArgumentException) {
            return new JsonResponse(
                ['message' => 'Financial export audit log query is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Financial export audit log could not be verified.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }

        return new JsonResponse(['data' => $log], 200, ['Cache-Control' => 'no-store']);
    }
}
