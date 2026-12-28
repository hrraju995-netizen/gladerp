<?php

declare(strict_types=1);

namespace App\Http;

use App\AuditEventStream;
use App\AuditHistoryService;
use App\TradeOrderInput;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/** Inactive route bundle; audit.history.view permission precedes validation and service resolution. */
final class AuditHistoryController
{
    public function stream(Request $request, string $stream): Response
    {
        Gate::authorize('audit.history.view');
        $resolvedStream = AuditEventStream::tryFrom($stream);
        abort_if($resolvedStream === null, 404);

        $data = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'entity_key' => $resolvedStream->isSingletonEntity()
                ? ['nullable', 'string', 'in:1']
                : ['nullable', ...array_values(array_diff(TradeOrderInput::keyRules(), ['required']))],
            'actor_id' => ['nullable', 'integer', 'min:1'],
            'from_date' => ['nullable', 'string', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'string', 'date_format:Y-m-d'],
        ])->validate();

        try {
            $report = app(AuditHistoryService::class)->browseStream(
                $request,
                $resolvedStream,
                (int) ($data['page'] ?? 1),
                $data['entity_key'] ?? null,
                isset($data['actor_id']) ? (int) $data['actor_id'] : null,
                $data['from_date'] ?? null,
                $data['to_date'] ?? null,
            );
        } catch (DomainException) {
            abort(422, 'Audit history stream unavailable.');
        } catch (RuntimeException) {
            abort(503, 'Audit history could not be verified.');
        }

        return response()->view('preview.audit-history', $report, 200, ['Cache-Control' => 'no-store']);
    }
}
