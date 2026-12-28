<?php

declare(strict_types=1);

namespace App\Http;

use App\CustomerExcelImportService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Protected controller for full ERP customer Excel/CSV import, templates, and export.
 */
final class CustomerExcelImportController
{
    /** @var list<string> */
    private const ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'csv', 'tsv', 'txt'];

    public function workspace(): Response
    {
        Gate::authorize('catalog.customers.create');

        return response()->view('preview.customer-import', [
            'defaultOpeningDate' => now('Asia/Dhaka')->format('Y-m-d'),
            'offsetAccounts' => [
                ['code' => '3100', 'label' => '3100 — Owners Equity (মালিকের মূলধন)'],
                ['code' => '3200', 'label' => '3200 — Retained Earnings (সংরক্ষিত আয়)'],
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function template(): Response
    {
        Gate::authorize('catalog.customers.view');
        $csv = app(CustomerExcelImportService::class)->sampleCsv();

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="glad-erp-customers-template.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function templateXlsx(): Response
    {
        Gate::authorize('catalog.customers.view');
        $xlsx = app(CustomerExcelImportService::class)->sampleXlsx();

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="glad-erp-customers-template.xlsx"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function export(Request $request): Response
    {
        Gate::authorize('catalog.customers.view');
        $format = strtolower((string) $request->query('format', 'csv'));
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            $format = 'csv';
        }

        $exported = app(CustomerExcelImportService::class)->exportCustomers($format);

        return response($exported['content'], 200, [
            'Content-Type' => $exported['mime'],
            'Content-Disposition' => 'attachment; filename="'.$exported['filename'].'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('catalog.customers.create');
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'default_opening_date' => ['required', 'date_format:Y-m-d'],
            'auto_generate_codes' => ['sometimes', 'boolean'],
            'mapping' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return new JsonResponse([
                'message' => 'Unsupported file format. Please upload an .xlsx, .xls, .csv, .tsv, or .txt file.',
            ], 422, ['Cache-Control' => 'no-store']);
        }

        $mappingOverrides = $this->decodeMapping($validated['mapping'] ?? null);

        try {
            $result = app(CustomerExcelImportService::class)->preview(
                $file->getRealPath(),
                $extension,
                $mappingOverrides,
                $validated['default_opening_date'],
                (bool) ($validated['auto_generate_codes'] ?? true),
            );

            return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 422, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return new JsonResponse(['message' => 'Could not inspect the uploaded spreadsheet.'], 503, ['Cache-Control' => 'no-store']);
        }
    }

    public function execute(Request $request): JsonResponse
    {
        Gate::authorize('catalog.customers.create');
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:5120'],
            'default_opening_date' => ['required', 'date_format:Y-m-d'],
            'offset_account_code' => ['required', 'in:3100,3200'],
            'auto_generate_codes' => ['sometimes', 'boolean'],
            'update_existing_contacts' => ['sometimes', 'boolean'],
            'skip_invalid' => ['sometimes', 'boolean'],
            'mapping' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ]);

        /** @var UploadedFile $file */
        $file = $validated['file'];
        $extension = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return new JsonResponse([
                'message' => 'Unsupported file format. Please upload an .xlsx, .xls, .csv, .tsv, or .txt file.',
            ], 422, ['Cache-Control' => 'no-store']);
        }

        $mappingOverrides = $this->decodeMapping($validated['mapping'] ?? null);

        try {
            $result = app(CustomerExcelImportService::class)->import(
                $request,
                $file->getRealPath(),
                $extension,
                $mappingOverrides,
                $validated['default_opening_date'],
                $validated['offset_account_code'],
                (bool) ($validated['auto_generate_codes'] ?? true),
                (bool) ($validated['update_existing_contacts'] ?? false),
                (bool) ($validated['skip_invalid'] ?? false),
            );

            return new JsonResponse(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException $exception) {
            return new JsonResponse(['message' => $exception->getMessage()], 422, ['Cache-Control' => 'no-store']);
        } catch (Throwable) {
            return new JsonResponse(['message' => 'Customer Excel import failed. No changes were saved.'], 503, ['Cache-Control' => 'no-store']);
        }
    }

    /**
     * @return array<string, int|string|null>
     */
    private function decodeMapping(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
