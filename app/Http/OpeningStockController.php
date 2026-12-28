<?php

namespace App\Http;

use App\OpeningStockInput;
use App\OpeningStockService;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/** Inactive route bundle; authorization precedes service resolution. */
final class OpeningStockController
{
    public function workspace(): Response
    {
        Gate::authorize('stock.openings.view');

        return response()->view('preview.opening-stock', [], 200, ['Cache-Control' => 'no-store']);
    }

    public function show(Request $request, string $document): JsonResponse
    {
        Gate::authorize('stock.openings.view');
        $id = OpeningStockInput::identity($document);

        return $this->respond(fn (OpeningStockService $service): array => $service->load($request, $id));
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('stock.openings.view');
        $input = $request->validate(OpeningStockInput::browseRules());
        $before = isset($input['before']) ? OpeningStockInput::identity($input['before']) : null;
        $warehouse = isset($input['warehouse_id']) ? OpeningStockInput::identity($input['warehouse_id']) : null;
        try {
            $result = app(OpeningStockService::class)->browse($request, $input['state'] ?? 'all', $before,
                $warehouse, $input['date_from'] ?? null, $input['date_to'] ?? null);

            return new JsonResponse($result, 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Document list access or input is invalid.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Document list is unavailable.'], 503, ['Cache-Control' => 'no-store']);
        }
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('stock.openings.create');
        $data = $request->validate([...OpeningStockInput::details(),
            'request_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
        ]);
        $warehouse = OpeningStockInput::identity($data['warehouse_id']);
        $lines = OpeningStockInput::lines($data['lines']);

        return $this->respond(fn (OpeningStockService $service): array => $service->create($request, $warehouse,
            $data['effective_date'], $data['evidence_reference'], $lines, $data['request_key']), true);
    }

    public function update(Request $request, string $document): JsonResponse
    {
        Gate::authorize('stock.openings.edit');
        $data = $request->validate([...OpeningStockInput::details(), 'expected_version' => $this->versionRules()]);
        $id = OpeningStockInput::identity($document);
        $warehouse = OpeningStockInput::identity($data['warehouse_id']);
        $lines = OpeningStockInput::lines($data['lines']);

        return $this->respond(fn (OpeningStockService $service): array => $service->revise($request, $id,
            (int) $data['expected_version'], $warehouse, $data['effective_date'], $data['evidence_reference'], $lines));
    }

    public function submit(Request $request, string $document): JsonResponse
    {
        return $this->transition($request, $document, 'submit');
    }

    public function approve(Request $request, string $document): JsonResponse
    {
        return $this->transition($request, $document, 'approve');
    }

    public function returnToDraft(Request $request, string $document): JsonResponse
    {
        return $this->transition($request, $document, 'return');
    }

    public function post(Request $request, string $document): JsonResponse
    {
        Gate::authorize('stock.openings.post');
        $data = $request->validate(['expected_version' => ['required', 'integer', 'min:3', 'max:2147483647']]);
        $id = OpeningStockInput::identity($document);

        return $this->respond(fn (OpeningStockService $service): array => $service->post(
            $request,
            $id,
            (int) $data['expected_version'],
        ), true);
    }

    private function transition(Request $request, string $document, string $action): JsonResponse
    {
        Gate::authorize('stock.openings.'.$action);
        $rules = ['expected_version' => $this->versionRules()];
        if ($action === 'return') {
            $rules['reason'] = ['required', 'string', 'max:500', 'regex:/(*UCP)\S/u'];
        }
        $data = $request->validate($rules);
        $id = OpeningStockInput::identity($document);

        return $this->respond(fn (OpeningStockService $service): array => match ($action) {
            'submit' => $service->submit($request, $id, (int) $data['expected_version']),
            'approve' => $service->approve($request, $id, (int) $data['expected_version']),
            'return' => $service->returnToDraft($request, $id, (int) $data['expected_version'], $data['reason']),
        });
    }

    /** @return list<string> */
    private function versionRules(): array
    {
        return ['required', 'integer', 'min:1', 'max:2147483647'];
    }

    private function respond(Closure $operation, bool $creating = false): JsonResponse
    {
        try {
            $result = $operation(app(OpeningStockService::class));
            $snapshot = $result['document']->snapshot();
            unset($snapshot['content_hash'], $snapshot['approved_content_hash']);
            foreach (['creator_id', 'last_editor_id', 'warehouse_id', 'submitted_by', 'approved_by'] as $field) {
                $snapshot[$field] = $snapshot[$field] === null ? null : (string) $snapshot[$field];
            }
            $snapshot['lines'] = array_map(static fn (array $line): array => [...$line, 'product_id' => (string) $line['product_id']], $snapshot['lines']);

            $payload = ['data' => ['id' => $result['id'], ...$snapshot], 'replayed' => $result['replayed'] ?? false];
            if (array_key_exists('posted', $result)) {
                $payload['posted'] = (bool) $result['posted'];
                $payload['entries_count'] = (int) ($result['entries_count'] ?? 0);
            }

            return new JsonResponse($payload, $creating && ! ($result['replayed'] ?? false) ? 201 : 200, ['Cache-Control' => 'no-store']);
        } catch (DomainException) {
            return new JsonResponse(['message' => 'Document state or input is invalid. Reload before continuing.'], 409, ['Cache-Control' => 'no-store']);
        } catch (RuntimeException) {
            return new JsonResponse(['message' => 'Operation not confirmed. Reconcile before retrying.'], 503, ['Cache-Control' => 'no-store']);
        }
    }
}
