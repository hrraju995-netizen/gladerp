<?php

declare(strict_types=1);

namespace App\Http;

use App\AccountingBookReportService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; permission checks precede validation and service resolution. */
final class AccountingBookReportController
{
    public function dayBook(Request $request): Response
    {
        Gate::authorize('accounting.reports.view');
        $data = Validator::make($request->query(), [
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ])->validate();

        try {
            $report = app(AccountingBookReportService::class)->dayBookReport(
                $request,
                $data['from_date'],
                $data['to_date'],
            );
        } catch (DomainException) {
            abort(422, 'Day Book report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Day Book report could not be verified.');
        }

        return response()->view('preview.day-book', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function cashBook(Request $request): Response
    {
        Gate::authorize('accounting.reports.view');
        $data = Validator::make($request->query(), [
            'from_date' => ['required', 'string', 'date_format:Y-m-d'],
            'to_date' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:from_date'],
            'cash_bank_accounts' => ['required', 'array', 'list', 'min:1'],
            'cash_bank_accounts.*' => ['required', 'integer', 'min:1', 'distinct:strict'],
        ])->validate();

        $accounts = array_map(static fn (mixed $id): int => (int) $id, $data['cash_bank_accounts']);

        try {
            $report = app(AccountingBookReportService::class)->cashBookReport(
                $request,
                $data['from_date'],
                $data['to_date'],
                $accounts,
            );
        } catch (DomainException) {
            abort(422, 'Cash Book report unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Cash Book report could not be verified.');
        }

        return response()->view('preview.cash-book', $report, 200, ['Cache-Control' => 'no-store']);
    }

    public function comparativeStatements(Request $request): Response
    {
        Gate::authorize('accounting.reports.view');
        $data = Validator::make($request->query(), [
            'current_from' => ['required', 'string', 'date_format:Y-m-d'],
            'current_to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:current_from'],
            'prior_from' => ['required', 'string', 'date_format:Y-m-d'],
            'prior_to' => ['required', 'string', 'date_format:Y-m-d', 'after_or_equal:prior_from'],
        ])->validate();

        try {
            $report = app(AccountingBookReportService::class)->comparativeStatementsReport(
                $request,
                $data['current_from'],
                $data['current_to'],
                $data['prior_from'],
                $data['prior_to'],
            );
        } catch (DomainException) {
            abort(422, 'Comparative financial statements unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Comparative financial statements could not be verified.');
        }

        return response()->view('preview.comparative-statements', $report, 200, ['Cache-Control' => 'no-store']);
    }
}
