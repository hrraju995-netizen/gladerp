<?php

declare(strict_types=1);

namespace App\Http;

use App\CompanySettingsProfile;
use App\CompanySettingsService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; view and manage permissions precede validation and service resolution. */
final class CompanySettingsController
{
    public function show(Request $request): Response
    {
        Gate::authorize('company.settings.view');

        try {
            $data = app(CompanySettingsService::class)->load($request);
        } catch (DomainException) {
            abort(403, 'Company settings access denied.');
        } catch (RuntimeException) {
            abort(503, 'Company settings could not be verified.');
        }

        return response()->view('preview.company-settings', $data, 200, ['Cache-Control' => 'no-store']);
    }

    public function initialize(Request $request): JsonResponse
    {
        Gate::authorize('company.settings.manage');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:company_name,legal_name,phone,email,address,tax_registration_number'],
            ...$this->profileRules(),
        ])->validate();

        return $this->respond(function (CompanySettingsService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $result = $service->initialize(
                $request,
                $payload['company_name'],
                $payload['legal_name'] ?? null,
                $payload['phone'] ?? null,
                $payload['email'] ?? null,
                $payload['address'] ?? null,
                $payload['tax_registration_number'] ?? null,
            );

            return new JsonResponse([
                'data' => [
                    'profile' => $this->present($result['profile']),
                    'replayed' => $result['replayed'],
                ],
            ], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        });
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('company.settings.manage');
        $data = Validator::make([
            'payload' => $request->except('_token'),
        ], [
            'payload' => ['required', 'array:expected_version,company_name,legal_name,phone,email,address,tax_registration_number'],
            'payload.expected_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            ...$this->profileRules(),
        ])->validate();

        return $this->respond(function (CompanySettingsService $service) use ($request, $data): JsonResponse {
            $payload = $data['payload'];
            $profile = $service->update(
                $request,
                (int) $payload['expected_version'],
                $payload['company_name'],
                $payload['legal_name'] ?? null,
                $payload['phone'] ?? null,
                $payload['email'] ?? null,
                $payload['address'] ?? null,
                $payload['tax_registration_number'] ?? null,
            );

            return new JsonResponse([
                'data' => [
                    'profile' => $this->present($profile),
                ],
            ], 200, ['Cache-Control' => 'no-store']);
        });
    }

    /**
     * @return array<string, list<string>>
     */
    private function profileRules(): array
    {
        return [
            'payload.company_name' => ['bail', 'required', 'string', 'max:200', 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.legal_name' => ['nullable', 'string', 'max:200', 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.phone' => ['nullable', 'string', 'max:40', 'regex:'.CompanySettingsProfile::PHONE_PATTERN],
            'payload.email' => ['nullable', 'string', 'max:255', 'email'],
            'payload.address' => ['nullable', 'string', 'max:500', 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
            'payload.tax_registration_number' => ['nullable', 'string', 'max:80', 'regex:'.CompanySettingsProfile::TEXT_PATTERN],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(CompanySettingsProfile $profile): array
    {
        $snapshot = $profile->snapshot();
        unset($snapshot['content_hash']);
        $snapshot['updated_by'] = (string) $snapshot['updated_by'];

        return $snapshot;
    }

    private function respond(Closure $operation): JsonResponse
    {
        try {
            return $operation(app(CompanySettingsService::class));
        } catch (DomainException) {
            return new JsonResponse(
                ['message' => 'Company settings input, version or state is invalid.'],
                409,
                ['Cache-Control' => 'no-store'],
            );
        } catch (RuntimeException) {
            return new JsonResponse(
                ['message' => 'Company settings operation was not confirmed. Refresh and verify current state.'],
                503,
                ['Cache-Control' => 'no-store'],
            );
        }
    }
}
