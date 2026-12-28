<?php

declare(strict_types=1);

namespace App\Http;

use App\TradeRegisterReportService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; view and export permissions are checked separately before validation. */
final class TradeRegisterReportController
{
    public function purchaseRegister(Request $request, string $warehouse): Response
    {
        Gate::authorize('purchase.reports.view');
        $data = $this->validateInputs($request, $warehouse, 'supplier_id');

        try {
            $report = app(TradeRegisterReportService::class)->purchaseRegister(
                $request,
                $data['warehouse_id'],
                $data['from_date'],
                $data['to_date'],
                $data['party_id'],
            );
        } catch (DomainException) {
            abort(422, 'Purchase register report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Purchase register report could not be verified.');
        }

        return response()->view('preview.trade-register', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function exportPurchaseRegister(Request $request, string $warehouse): Response
    {
        Gate::authorize('purchase.reports.export');
        $data = $this->validateInputs($request, $warehouse, 'supplier_id');

        try {
            $export = app(TradeRegisterReportService::class)->exportPurchaseRegisterCsv(
                $request,
                $data['warehouse_id'],
                $data['from_date'],
                $data['to_date'],
                $data['party_id'],
            );
        } catch (DomainException) {
            abort(422, 'Purchase register export unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Purchase register export could not be verified.');
        }

        return $this->csvResponse($export['filename'], $export['csv']);
    }

    public function salesRegister(Request $request, string $warehouse): Response
    {
        Gate::authorize('sales.reports.view');
        $data = $this->validateInputs($request, $warehouse, 'customer_id');

        try {
            $report = app(TradeRegisterReportService::class)->salesRegister(
                $request,
                $data['warehouse_id'],
                $data['from_date'],
                $data['to_date'],
                $data['party_id'],
            );
        } catch (DomainException) {
            abort(422, 'Sales register report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Sales register report could not be verified.');
        }

        return response()->view('preview.trade-register', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function exportSalesRegister(Request $request, string $warehouse): Response
    {
        Gate::authorize('sales.reports.export');
        $data = $this->validateInputs($request, $warehouse, 'customer_id');

        try {
            $export = app(TradeRegisterReportService::class)->exportSalesRegisterCsv(
                $request,
                $data['warehouse_id'],
                $data['from_date'],
                $data['to_date'],
                $data['party_id'],
            );
        } catch (DomainException) {
            abort(422, 'Sales register export unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Sales register export could not be verified.');
        }

        return $this->csvResponse($export['filename'], $export['csv']);
    }

    /**
     * @return array{warehouse_id: int, from_date: string, to_date: string, party_id: ?int}
     */
    private function validateInputs(Request $request, string $warehouse, string $partyParam): array
    {
        $validated = Validator::make([
            'warehouse' => $warehouse,
            'from_date' => $request->query('from_date'),
            'to_date' => $request->query('to_date'),
            $partyParam => $request->query($partyParam),
        ], [
            'warehouse' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            $partyParam => ['nullable', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
        ])->validate();

        $partyRaw = $validated[$partyParam] ?? null;

        return [
            'warehouse_id' => (int) $validated['warehouse'],
            'from_date' => $validated['from_date'],
            'to_date' => $validated['to_date'],
            'party_id' => $partyRaw === null ? null : (int) $partyRaw,
        ];
    }

    private function csvResponse(string $filename, string $csv): Response
    {
        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
