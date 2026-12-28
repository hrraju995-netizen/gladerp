<?php

declare(strict_types=1);

namespace App\Http;

use App\ManagementDashboardService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class ManagementDashboardController
{
    public function show(Request $request, string $warehouse): Response
    {
        Gate::authorize('dashboard.view');
        $data = Validator::make([
            'warehouse' => $warehouse,
            'as_of_date' => $request->query('as_of_date'),
            'cash_bank_accounts' => $request->query('cash_bank_accounts', []),
        ], [
            'warehouse' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,17}\z/'],
            'as_of_date' => ['required', 'string', 'date_format:Y-m-d'],
            'cash_bank_accounts' => ['sometimes', 'array', 'list'],
            'cash_bank_accounts.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
        ])->validate();

        $cashBankAccounts = array_map(
            static fn (mixed $id): int => (int) $id,
            $data['cash_bank_accounts'] ?? [],
        );

        try {
            $dashboard = app(ManagementDashboardService::class)->warehouseDashboard(
                $request,
                (int) $data['warehouse'],
                $data['as_of_date'],
                $cashBankAccounts,
            );
        } catch (DomainException) {
            abort(422, 'Management dashboard unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Management dashboard could not be verified.');
        }

        return response()->view('preview.management-dashboard', $dashboard, 200, ['Cache-Control' => 'no-store']);
    }
}
