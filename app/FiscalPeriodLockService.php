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
 * Unrouted Fiscal Period Close & Reopen governance service controlling
 * `fiscal_period_locks` windows and immutable execution audit history.
 *
 * Execution fails closed until a FiscalPeriodControlAuthorization policy
 * implementation is explicitly bound.
 */
final class FiscalPeriodLockService
{
    public const string FISCAL_YEAR_PATTERN = '/\AFY([0-9]{4})-([0-9]{4})\z/';

    public function __construct(
        private Connection $connection,
        private Gate $gate,
        private ?FiscalPeriodControlAuthorization $controlAuthorization = null,
    ) {}

    /**
     * @return array{
     *     request_key: string,
     *     action: string,
     *     fiscal_year_code: string,
     *     start_date: string,
     *     end_date: string,
     *     target_lock_id: ?int,
     *     version: int,
     *     replayed: bool,
     * }
     */
    public function createRequest(
        Request $request,
        string $requestKey,
        FiscalPeriodLockAction|string $action,
        string $startDate,
        string $endDate,
        ?int $targetLockId,
        string $reason,
    ): array {
        $this->requireUuid($requestKey);
        FiscalPeriod::forDate($startDate);
        FiscalPeriod::forDate($endDate);

        return $this->inTransaction(
            $request,
            'accounting.period-locks.create',
            'Fiscal period lock request was not confirmed. Reconcile using the original request key.',
            function (int $actor) use ($requestKey, $action, $startDate, $endDate, $targetLockId, $reason): array {
                $draft = FiscalPeriodLockRequestDocument::draft(
                    creatorId: $actor,
                    requestKey: $requestKey,
                    action: $action,
                    startDate: $startDate,
                    endDate: $endDate,
                    targetLockId: $targetLockId,
                    reason: $reason,
                );

                if ($draft->action === FiscalPeriodLockAction::Reopen) {
                    $this->assertTargetLockMatches($draft);
                }

                $now = now('UTC');
                $snapshot = $draft->snapshot();
                $inserted = $this->connection->table('fiscal_period_lock_requests')->insertOrIgnore([
                    'request_key' => $draft->requestKey,
                    'action' => $draft->action->value,
                    'fiscal_year_code' => $draft->fiscalYearCode,
                    'start_date' => $draft->startDate,
                    'end_date' => $draft->endDate,
                    'target_lock_id' => $draft->targetLockId,
                    'reason' => $draft->reason,
                    'creation_hash' => $draft->workflow->contentHash,
                    'content_hash' => $draft->workflow->contentHash,
                    'approved_content_hash' => $draft->workflow->approvedContentHash,
                    'state' => $draft->workflow->state->value,
                    'version' => $draft->workflow->version,
                    'creator_id' => $draft->workflow->creatorId,
                    'last_editor_id' => $draft->workflow->lastEditorId,
                    'submitted_by' => $draft->workflow->submittedBy,
                    'approved_by' => $draft->workflow->approvedBy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $stored = $this->connection->table('fiscal_period_lock_requests')->useWritePdo()
                    ->where('request_key', $requestKey)->lockForUpdate()->first();
                if (
                    $stored === null
                    || $stored->action !== $draft->action->value
                    || $stored->fiscal_year_code !== $draft->fiscalYearCode
                    || $stored->start_date !== $draft->startDate
                    || $stored->end_date !== $draft->endDate
                    || $this->identity($stored->creator_id) !== $actor
                    || ! is_string($stored->creation_hash ?? null)
                    || ! hash_equals($draft->workflow->contentHash, $stored->creation_hash)
                ) {
                    throw new DomainException('Fiscal period lock request key conflicts with another document.');
                }

                if ($inserted === 0) {
                    $restored = $this->restoreRequest($stored);
                    if (
                        $restored->workflow->state !== OrderApprovalState::Draft
                        || $restored->workflow->version !== 1
                    ) {
                        throw new DomainException('Fiscal period lock replay requires reconciliation.');
                    }

                    return [
                        'request_key' => $requestKey,
                        'action' => $restored->action->value,
                        'fiscal_year_code' => $restored->fiscalYearCode,
                        'start_date' => $restored->startDate,
                        'end_date' => $restored->endDate,
                        'target_lock_id' => $restored->targetLockId,
                        'version' => $restored->workflow->version,
                        'replayed' => true,
                    ];
                }

                if ($inserted !== 1 || ! $this->connection->table('fiscal_period_lock_events')->insert([
                    'request_key' => $requestKey,
                    'actor_id' => $actor,
                    'action' => 'created',
                    'reason' => null,
                    'after_version' => 1,
                    'before_values' => null,
                    'after_values' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Fiscal period lock request persistence failed.');
                }

                return [
                    'request_key' => $requestKey,
                    'action' => $draft->action->value,
                    'fiscal_year_code' => $draft->fiscalYearCode,
                    'start_date' => $draft->startDate,
                    'end_date' => $draft->endDate,
                    'target_lock_id' => $draft->targetLockId,
                    'version' => $draft->workflow->version,
                    'replayed' => false,
                ];
            },
        );
    }

    public function reviseRequest(
        Request $request,
        string $requestKey,
        int $expectedVersion,
        FiscalPeriodLockAction|string $action,
        string $startDate,
        string $endDate,
        ?int $targetLockId,
        string $reason,
    ): FiscalPeriodLockRequestDocument {
        $this->requireUuid($requestKey);
        $this->requireVersion($expectedVersion, 'Invalid fiscal period lock revision request.');
        FiscalPeriod::forDate($startDate);
        FiscalPeriod::forDate($endDate);

        return $this->inTransaction(
            $request,
            'accounting.period-locks.edit',
            'Fiscal period lock revision was not confirmed. Check the request state before retrying.',
            function (int $actor) use ($requestKey, $expectedVersion, $action, $startDate, $endDate, $targetLockId, $reason): FiscalPeriodLockRequestDocument {
                $stored = $this->connection->table('fiscal_period_lock_requests')->useWritePdo()
                    ->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Fiscal period lock request unavailable.');
                }
                $this->requireUnexecuted($requestKey);
                $before = $this->restoreRequest($stored);

                $after = $before->revise(
                    actorId: $actor,
                    expectedVersion: $expectedVersion,
                    action: $action,
                    startDate: $startDate,
                    endDate: $endDate,
                    targetLockId: $targetLockId,
                    reason: $reason,
                );

                if ($after->action === FiscalPeriodLockAction::Reopen) {
                    $this->assertTargetLockMatches($after);
                }

                $now = now('UTC');
                $changed = $this->connection->table('fiscal_period_lock_requests')
                    ->where('request_key', $requestKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'action' => $after->action->value,
                        'fiscal_year_code' => $after->fiscalYearCode,
                        'start_date' => $after->startDate,
                        'end_date' => $after->endDate,
                        'target_lock_id' => $after->targetLockId,
                        'reason' => $after->reason,
                        'content_hash' => $after->workflow->contentHash,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'last_editor_id' => $after->workflow->lastEditorId,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'updated_at' => $now,
                    ]);

                if ($changed !== 1 || ! $this->connection->table('fiscal_period_lock_events')->insert([
                    'request_key' => $requestKey,
                    'actor_id' => $actor,
                    'action' => 'revised',
                    'reason' => null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Fiscal period lock revision persistence failed.');
                }

                return $after;
            },
        );
    }

    public function reviewRequest(
        Request $request,
        string $requestKey,
        int $expectedVersion,
        string $action,
        ?string $reason = null,
    ): FiscalPeriodLockRequestDocument {
        $this->requireUuid($requestKey);
        if (! in_array($action, ['submit', 'approve', 'return'], true)) {
            throw new DomainException('Unsupported fiscal period lock review action.');
        }
        $this->requireVersion($expectedVersion, 'Invalid fiscal period lock review request.');

        if ($action === 'return' && ! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new DomainException('Returning a fiscal period lock request requires a valid reason.');
        }
        if ($action !== 'return' && $reason !== null) {
            throw new DomainException('Only return reviews accept a reason.');
        }

        return $this->inTransaction(
            $request,
            'accounting.period-locks.'.$action,
            'Fiscal period lock review was not confirmed. Check the request state before retrying.',
            function (int $actor) use ($requestKey, $expectedVersion, $action, $reason): FiscalPeriodLockRequestDocument {
                $stored = $this->connection->table('fiscal_period_lock_requests')->useWritePdo()
                    ->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Fiscal period lock request unavailable.');
                }
                $this->requireUnexecuted($requestKey);
                $before = $this->restoreRequest($stored);

                $after = match ($action) {
                    'submit' => $before->submit($actor, $expectedVersion),
                    'approve' => $before->approve($actor, $expectedVersion),
                    'return' => $before->returnToDraft($actor, $expectedVersion),
                };

                $now = now('UTC');
                $changed = $this->connection->table('fiscal_period_lock_requests')
                    ->where('request_key', $requestKey)
                    ->where('version', $expectedVersion)
                    ->where('state', $before->workflow->state->value)
                    ->update([
                        'state' => $after->workflow->state->value,
                        'version' => $after->workflow->version,
                        'submitted_by' => $after->workflow->submittedBy,
                        'approved_by' => $after->workflow->approvedBy,
                        'approved_content_hash' => $after->workflow->approvedContentHash,
                        'updated_at' => $now,
                    ]);

                if ($changed !== 1 || ! $this->connection->table('fiscal_period_lock_events')->insert([
                    'request_key' => $requestKey,
                    'actor_id' => $actor,
                    'action' => $action,
                    'reason' => $action === 'return' ? $reason : null,
                    'after_version' => $after->workflow->version,
                    'before_values' => json_encode($before->snapshot(), JSON_THROW_ON_ERROR),
                    'after_values' => json_encode($after->snapshot(), JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                ])) {
                    throw new RuntimeException('Fiscal period lock review update failed.');
                }

                return $after;
            },
        );
    }

    /**
     * Execute an approved Lock or Reopen request against `fiscal_period_locks`.
     * Fails closed until a FiscalPeriodControlAuthorization policy is bound.
     *
     * @return array{
     *     request_key: string,
     *     action: string,
     *     fiscal_year_code: string,
     *     start_date: string,
     *     end_date: string,
     *     lock_id: string,
     *     replayed: bool,
     * }
     */
    public function executeRequest(
        Request $request,
        string $requestKey,
        int $expectedVersion,
    ): array {
        $this->requireUuid($requestKey);
        if ($expectedVersion < 3 || $expectedVersion > 2147483647) {
            throw new DomainException('Invalid fiscal period lock execution version.');
        }

        $this->authorizeGateOnly($request, 'accounting.period-locks.execute');
        if ($this->controlAuthorization === null) {
            throw new DomainException('Fiscal period lock execution is unavailable without approved period control policy.');
        }

        return $this->inTransaction(
            $request,
            'accounting.period-locks.execute',
            'Fiscal period lock execution was not confirmed. Reconcile using the original request key.',
            function (int $actor) use ($requestKey, $expectedVersion): array {
                $stored = $this->connection->table('fiscal_period_lock_requests')->useWritePdo()
                    ->where('request_key', $requestKey)->lockForUpdate()->first();
                if ($stored === null) {
                    throw new DomainException('Fiscal period lock request unavailable.');
                }

                $doc = $this->restoreRequest($stored);
                if (
                    $doc->workflow->state !== OrderApprovalState::Approved
                    || $doc->workflow->version !== $expectedVersion
                ) {
                    throw new DomainException('Execution requires the current approved fiscal period lock request.');
                }

                $executionHash = hash('sha256', json_encode([
                    'fiscal_period_lock_execution',
                    $requestKey,
                    $expectedVersion,
                    $doc->workflow->contentHash,
                    $doc->action->value,
                    $doc->fiscalYearCode,
                    $doc->startDate,
                    $doc->endDate,
                    $doc->targetLockId,
                ], JSON_THROW_ON_ERROR));

                $existing = $this->connection->table('fiscal_period_lock_executions')->useWritePdo()
                    ->where('request_key', $requestKey)->lockForUpdate()
                    ->first(['lock_id', 'execution_hash']);

                if ($existing !== null) {
                    if (
                        ! is_string($existing->execution_hash ?? null)
                        || ! hash_equals($executionHash, $existing->execution_hash)
                    ) {
                        throw new DomainException('Fiscal period lock request is already executed with different details.');
                    }

                    $existingLockId = $this->identity($existing->lock_id);
                    $this->controlAuthorization->authorize($doc, $actor);

                    return [
                        'request_key' => $requestKey,
                        'action' => $doc->action->value,
                        'fiscal_year_code' => $doc->fiscalYearCode,
                        'start_date' => $doc->startDate,
                        'end_date' => $doc->endDate,
                        'lock_id' => (string) $existingLockId,
                        'replayed' => true,
                    ];
                }

                $this->controlAuthorization->authorize($doc, $actor);

                $now = now('UTC');
                if ($doc->action === FiscalPeriodLockAction::Lock) {
                    $overlapping = $this->connection->table('fiscal_period_locks')->useWritePdo()
                        ->where('start_date', '<=', $doc->endDate)
                        ->where('end_date', '>=', $doc->startDate)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get(['id']);

                    if ($overlapping->isNotEmpty()) {
                        throw new DomainException('Fiscal period lock window overlaps an existing active lock.');
                    }

                    $lockId = $this->connection->table('fiscal_period_locks')->insertGetId([
                        'fiscal_year_code' => $doc->fiscalYearCode,
                        'start_date' => $doc->startDate,
                        'end_date' => $doc->endDate,
                        'reason' => $doc->reason,
                        'locked_by' => $actor,
                        'locked_at' => $now,
                    ]);
                    if (! is_int($lockId) || $lockId < 1) {
                        throw new RuntimeException('Invalid fiscal period lock identity returned.');
                    }
                } else {
                    $target = $this->connection->table('fiscal_period_locks')->useWritePdo()
                        ->where('id', $doc->targetLockId)
                        ->lockForUpdate()
                        ->first(['id', 'fiscal_year_code', 'start_date', 'end_date']);

                    if (
                        $target === null
                        || $target->fiscal_year_code !== $doc->fiscalYearCode
                        || $target->start_date !== $doc->startDate
                        || $target->end_date !== $doc->endDate
                    ) {
                        throw new DomainException('Target active fiscal period lock is unavailable or does not match reopen request.');
                    }

                    $deleted = $this->connection->table('fiscal_period_locks')
                        ->where('id', $doc->targetLockId)
                        ->delete();
                    if ($deleted !== 1) {
                        throw new RuntimeException('Active fiscal period lock removal failed.');
                    }

                    $lockId = (int) $doc->targetLockId;
                }

                if (! $this->connection->table('fiscal_period_lock_executions')->insert([
                    'request_key' => $requestKey,
                    'action' => $doc->action->value,
                    'fiscal_year_code' => $doc->fiscalYearCode,
                    'start_date' => $doc->startDate,
                    'end_date' => $doc->endDate,
                    'lock_id' => $lockId,
                    'execution_hash' => $executionHash,
                    'executed_by' => $actor,
                    'executed_at' => $now,
                ])) {
                    throw new RuntimeException('Fiscal period lock execution audit persistence failed.');
                }

                return [
                    'request_key' => $requestKey,
                    'action' => $doc->action->value,
                    'fiscal_year_code' => $doc->fiscalYearCode,
                    'start_date' => $doc->startDate,
                    'end_date' => $doc->endDate,
                    'lock_id' => (string) $lockId,
                    'replayed' => false,
                ];
            },
            true,
        );
    }

    /**
     * @return array{
     *     fiscal_year_code: string,
     *     active_lock_count: int,
     *     total_executions: int,
     *     lock_executions: int,
     *     reopen_executions: int,
     *     active_locks: list<array{
     *         id: int,
     *         fiscal_year_code: string,
     *         start_date: string,
     *         end_date: string,
     *         reason: string,
     *         locked_by: int,
     *         locked_at: string,
     *     }>,
     *     history: list<array{
     *         request_key: string,
     *         action: string,
     *         action_label: string,
     *         start_date: string,
     *         end_date: string,
     *         lock_id: int,
     *         reason: string,
     *         executed_by: int,
     *         executed_at: string,
     *     }>,
     * }
     */
    public function register(Request $request, string $fiscalYearCode): array
    {
        $normalizedFy = $this->validateFiscalYearCode($fiscalYearCode);

        return $this->inTransaction(
            $request,
            'accounting.period-locks.view',
            'Fiscal period lock register could not be verified.',
            function () use ($normalizedFy): array {
                $activeRows = $this->connection->table('fiscal_period_locks')->useWritePdo()
                    ->where('fiscal_year_code', $normalizedFy)
                    ->orderBy('start_date')
                    ->orderBy('id')
                    ->get(['id', 'fiscal_year_code', 'start_date', 'end_date', 'reason', 'locked_by', 'locked_at']);

                $activeLocks = [];
                foreach ($activeRows as $row) {
                    $activeLocks[] = [
                        'id' => $this->identity($row->id),
                        'fiscal_year_code' => $row->fiscal_year_code,
                        'start_date' => $row->start_date,
                        'end_date' => $row->end_date,
                        'reason' => $row->reason,
                        'locked_by' => $this->identity($row->locked_by),
                        'locked_at' => (string) $row->locked_at,
                    ];
                }

                $executionRows = $this->connection->table('fiscal_period_lock_executions as e')->useWritePdo()
                    ->join('fiscal_period_lock_requests as r', 'r.request_key', '=', 'e.request_key')
                    ->where('e.fiscal_year_code', $normalizedFy)
                    ->orderBy('e.executed_at')
                    ->orderBy('e.request_key')
                    ->get([
                        'e.request_key',
                        'e.action',
                        'e.start_date',
                        'e.end_date',
                        'e.lock_id',
                        'e.executed_by',
                        'e.executed_at',
                        'r.reason',
                    ]);

                $history = [];
                $lockExecutions = 0;
                $reopenExecutions = 0;

                foreach ($executionRows as $execRow) {
                    $resolvedAction = FiscalPeriodLockAction::tryFrom((string) $execRow->action);
                    if ($resolvedAction === null) {
                        throw new DomainException('Invalid fiscal period execution action recorded in history.');
                    }

                    if ($resolvedAction === FiscalPeriodLockAction::Lock) {
                        $lockExecutions++;
                    } else {
                        $reopenExecutions++;
                    }

                    $history[] = [
                        'request_key' => $execRow->request_key,
                        'action' => $resolvedAction->value,
                        'action_label' => $resolvedAction->label(),
                        'start_date' => $execRow->start_date,
                        'end_date' => $execRow->end_date,
                        'lock_id' => $this->identity($execRow->lock_id),
                        'reason' => $execRow->reason,
                        'executed_by' => $this->identity($execRow->executed_by),
                        'executed_at' => (string) $execRow->executed_at,
                    ];
                }

                return [
                    'fiscal_year_code' => $normalizedFy,
                    'active_lock_count' => count($activeLocks),
                    'total_executions' => count($history),
                    'lock_executions' => $lockExecutions,
                    'reopen_executions' => $reopenExecutions,
                    'active_locks' => $activeLocks,
                    'history' => $history,
                ];
            },
        );
    }

    private function assertTargetLockMatches(FiscalPeriodLockRequestDocument $doc): void
    {
        $target = $this->connection->table('fiscal_period_locks')->useWritePdo()
            ->where('id', $doc->targetLockId)
            ->sharedLock()
            ->first(['id', 'fiscal_year_code', 'start_date', 'end_date']);

        if (
            $target === null
            || $target->fiscal_year_code !== $doc->fiscalYearCode
            || $target->start_date !== $doc->startDate
            || $target->end_date !== $doc->endDate
        ) {
            throw new DomainException('Target active fiscal period lock is unavailable or does not match reopen request.');
        }
    }

    private function restoreRequest(object $stored): FiscalPeriodLockRequestDocument
    {
        return FiscalPeriodLockRequestDocument::restore([
            'request_key' => $stored->request_key,
            'action' => $stored->action,
            'fiscal_year_code' => $stored->fiscal_year_code,
            'start_date' => $stored->start_date,
            'end_date' => $stored->end_date,
            'target_lock_id' => $stored->target_lock_id === null ? null : $this->identity($stored->target_lock_id),
            'reason' => $stored->reason,
            'creator_id' => $this->identity($stored->creator_id),
            'last_editor_id' => $this->identity($stored->last_editor_id),
            'content_hash' => $stored->content_hash,
            'state' => $stored->state,
            'version' => $this->identity($stored->version),
            'submitted_by' => $stored->submitted_by === null ? null : $this->identity($stored->submitted_by),
            'approved_by' => $stored->approved_by === null ? null : $this->identity($stored->approved_by),
            'approved_content_hash' => $stored->approved_content_hash,
        ]);
    }

    private function requireUnexecuted(string $requestKey): void
    {
        $executed = $this->connection->table('fiscal_period_lock_executions')->useWritePdo()
            ->where('request_key', $requestKey)->lockForUpdate()->first(['request_key']);
        if ($executed !== null) {
            throw new DomainException('Executed fiscal period lock request cannot be revised or returned to draft.');
        }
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
            throw new DomainException('Fiscal period lock requires a dedicated PostgreSQL transaction.');
        }

        try {
            return $this->connection->transaction(function () use ($request, $ability, $actor, $operation): mixed {
                if (($this->connection->selectOne('SHOW transaction_isolation', [], false)->transaction_isolation ?? null) !== 'read committed') {
                    throw new DomainException('Fiscal period lock requires READ COMMITTED isolation.');
                }

                $user = $this->connection->table('users')->useWritePdo()
                    ->where('id', $actor)->where('account_state', 'active')->sharedLock()->first(['id']);
                if ($user === null || $this->authorize($request, $ability) !== $actor) {
                    throw new DomainException('Fiscal period lock access changed.');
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
            throw new DomainException('Authenticated fiscal period governance actor required.');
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
            throw new DomainException('Authenticated fiscal period governance actor required.');
        }

        $actor = $this->identity($user->getKey());

        if (
            ($user->getConnectionName() !== null && $user->getConnectionName() !== $this->connection->getName())
            || ! (new VerifiedMfaSession($this->connection))->allows($request)
        ) {
            throw new DomainException('Fiscal period lock requires current MFA verification.');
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
            throw new DomainException('Fiscal period lock requires current MFA verification.');
        }

        return $actor;
    }

    private function validateFiscalYearCode(string $fiscalYearCode): string
    {
        if (preg_match(self::FISCAL_YEAR_PATTERN, $fiscalYearCode, $matches) !== 1) {
            throw new DomainException('Invalid July-June fiscal year code.');
        }

        $startYear = (int) $matches[1];
        $endYear = (int) $matches[2];
        if ($startYear < 1900 || $endYear !== $startYear + 1) {
            throw new DomainException('Invalid July-June fiscal year range.');
        }

        return $fiscalYearCode;
    }

    private function requireVersion(int $version, string $message): void
    {
        if ($version < 1 || $version > 2147483647) {
            throw new DomainException($message);
        }
    }

    private function requireUuid(string ...$keys): void
    {
        foreach ($keys as $key) {
            if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $key) !== 1) {
                throw new DomainException('Invalid fiscal period lock UUID.');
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
            throw new DomainException('Invalid fiscal period lock record identity.');
        }

        return $id;
    }
}
