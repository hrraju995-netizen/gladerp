<?php

declare(strict_types=1);

namespace App;

use DomainException;
use InvalidArgumentException;
use JsonException;

/**
 * Immutable Fiscal Period Close / Reopen governance request backed by the
 * independent OrderApprovalWorkflow state machine.
 */
final readonly class FiscalPeriodLockRequestDocument
{
    private function __construct(
        public string $requestKey,
        public FiscalPeriodLockAction $action,
        public string $fiscalYearCode,
        public string $startDate,
        public string $endDate,
        public ?int $targetLockId,
        public string $reason,
        public OrderApprovalWorkflow $workflow,
    ) {}

    public static function draft(
        int $creatorId,
        string $requestKey,
        FiscalPeriodLockAction|string $action,
        string $startDate,
        string $endDate,
        ?int $targetLockId,
        string $reason,
    ): self {
        $normalized = self::normalizePayload(
            requestKey: $requestKey,
            action: $action,
            startDate: $startDate,
            endDate: $endDate,
            targetLockId: $targetLockId,
            reason: $reason,
        );

        $workflow = OrderApprovalWorkflow::draft(
            $creatorId,
            self::contentHash($normalized),
        );

        return new self(
            requestKey: $normalized['request_key'],
            action: $normalized['action'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            startDate: $normalized['start_date'],
            endDate: $normalized['end_date'],
            targetLockId: $normalized['target_lock_id'],
            reason: $normalized['reason'],
            workflow: $workflow,
        );
    }

    public function revise(
        int $actorId,
        int $expectedVersion,
        FiscalPeriodLockAction|string $action,
        string $startDate,
        string $endDate,
        ?int $targetLockId,
        string $reason,
    ): self {
        $normalized = self::normalizePayload(
            requestKey: $this->requestKey,
            action: $action,
            startDate: $startDate,
            endDate: $endDate,
            targetLockId: $targetLockId,
            reason: $reason,
        );

        $workflow = $this->workflow->revise(
            $actorId,
            $expectedVersion,
            self::contentHash($normalized),
        );

        return new self(
            requestKey: $normalized['request_key'],
            action: $normalized['action'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            startDate: $normalized['start_date'],
            endDate: $normalized['end_date'],
            targetLockId: $normalized['target_lock_id'],
            reason: $normalized['reason'],
            workflow: $workflow,
        );
    }

    public function submit(int $actorId, int $expectedVersion): self
    {
        return new self(
            requestKey: $this->requestKey,
            action: $this->action,
            fiscalYearCode: $this->fiscalYearCode,
            startDate: $this->startDate,
            endDate: $this->endDate,
            targetLockId: $this->targetLockId,
            reason: $this->reason,
            workflow: $this->workflow->submit($actorId, $expectedVersion),
        );
    }

    public function approve(int $actorId, int $expectedVersion): self
    {
        return new self(
            requestKey: $this->requestKey,
            action: $this->action,
            fiscalYearCode: $this->fiscalYearCode,
            startDate: $this->startDate,
            endDate: $this->endDate,
            targetLockId: $this->targetLockId,
            reason: $this->reason,
            workflow: $this->workflow->approve($actorId, $expectedVersion),
        );
    }

    public function returnToDraft(int $actorId, int $expectedVersion): self
    {
        return new self(
            requestKey: $this->requestKey,
            action: $this->action,
            fiscalYearCode: $this->fiscalYearCode,
            startDate: $this->startDate,
            endDate: $this->endDate,
            targetLockId: $this->targetLockId,
            reason: $this->reason,
            workflow: $this->workflow->returnToDraft($actorId, $expectedVersion),
        );
    }

    /**
     * @param  array{
     *     request_key?: mixed,
     *     action?: mixed,
     *     fiscal_year_code?: mixed,
     *     start_date?: mixed,
     *     end_date?: mixed,
     *     target_lock_id?: mixed,
     *     reason?: mixed,
     *     creator_id?: mixed,
     *     last_editor_id?: mixed,
     *     content_hash?: mixed,
     *     state?: mixed,
     *     version?: mixed,
     *     submitted_by?: mixed,
     *     approved_by?: mixed,
     *     approved_content_hash?: mixed,
     * }  $header
     */
    public static function restore(array $header): self
    {
        if (
            ! isset($header['request_key'])
            || ! is_string($header['request_key'])
            || ! isset($header['action'])
            || ! is_string($header['action'])
            || ! isset($header['start_date'])
            || ! is_string($header['start_date'])
            || ! isset($header['end_date'])
            || ! is_string($header['end_date'])
            || ! isset($header['reason'])
            || ! is_string($header['reason'])
        ) {
            throw new InvalidArgumentException('Fiscal period lock request header is incomplete.');
        }

        $targetLockId = null;
        if (array_key_exists('target_lock_id', $header) && $header['target_lock_id'] !== null) {
            if (! is_int($header['target_lock_id'])) {
                throw new InvalidArgumentException('Target fiscal period lock ID must be an integer or null.');
            }
            $targetLockId = $header['target_lock_id'];
        }

        $normalized = self::normalizePayload(
            requestKey: $header['request_key'],
            action: $header['action'],
            startDate: $header['start_date'],
            endDate: $header['end_date'],
            targetLockId: $targetLockId,
            reason: $header['reason'],
        );

        if (
            isset($header['fiscal_year_code'])
            && $header['fiscal_year_code'] !== $normalized['fiscal_year_code']
        ) {
            throw new InvalidArgumentException('Stored fiscal year code does not match period lock window.');
        }

        $workflow = OrderApprovalWorkflow::restoreFromDocument(
            $header,
            self::contentHash($normalized),
        );

        return new self(
            requestKey: $normalized['request_key'],
            action: $normalized['action'],
            fiscalYearCode: $normalized['fiscal_year_code'],
            startDate: $normalized['start_date'],
            endDate: $normalized['end_date'],
            targetLockId: $normalized['target_lock_id'],
            reason: $normalized['reason'],
            workflow: $workflow,
        );
    }

    /**
     * @return array{
     *     request_key: string,
     *     action: string,
     *     fiscal_year_code: string,
     *     start_date: string,
     *     end_date: string,
     *     target_lock_id: ?int,
     *     reason: string,
     *     workflow: array{
     *         creator_id: int,
     *         last_editor_id: int,
     *         content_hash: string,
     *         state: string,
     *         version: int,
     *         submitted_by: ?int,
     *         approved_by: ?int,
     *         approved_content_hash: ?string,
     *     },
     * }
     */
    public function snapshot(): array
    {
        return [
            'request_key' => $this->requestKey,
            'action' => $this->action->value,
            'fiscal_year_code' => $this->fiscalYearCode,
            'start_date' => $this->startDate,
            'end_date' => $this->endDate,
            'target_lock_id' => $this->targetLockId,
            'reason' => $this->reason,
            'workflow' => $this->workflow->snapshot(),
        ];
    }

    /**
     * @return array{
     *     request_key: string,
     *     action: FiscalPeriodLockAction,
     *     fiscal_year_code: string,
     *     start_date: string,
     *     end_date: string,
     *     target_lock_id: ?int,
     *     reason: string,
     * }
     */
    private static function normalizePayload(
        string $requestKey,
        FiscalPeriodLockAction|string $action,
        string $startDate,
        string $endDate,
        ?int $targetLockId,
        string $reason,
    ): array {
        if (preg_match(SupplierPaymentDocument::UUID_V4_PATTERN, $requestKey) !== 1) {
            throw new InvalidArgumentException('Fiscal period lock request_key must be a lowercase canonical UUID v4.');
        }

        $resolvedAction = $action instanceof FiscalPeriodLockAction
            ? $action
            : FiscalPeriodLockAction::tryFrom($action);
        if ($resolvedAction === null) {
            throw new InvalidArgumentException('Unsupported fiscal period lock action.');
        }

        try {
            $startPeriod = FiscalPeriod::forDate($startDate);
            $endPeriod = FiscalPeriod::forDate($endDate);
        } catch (DomainException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        if ($startPeriod->calendarDate > $endPeriod->calendarDate) {
            throw new InvalidArgumentException('Fiscal period lock start_date cannot follow end_date.');
        }

        if ($startPeriod->fiscalYearCode !== $endPeriod->fiscalYearCode) {
            throw new InvalidArgumentException('Fiscal period lock window cannot span multiple July-June fiscal years.');
        }

        if ($resolvedAction === FiscalPeriodLockAction::Lock && $targetLockId !== null) {
            throw new InvalidArgumentException('Lock requests cannot specify target_lock_id.');
        }

        if ($resolvedAction === FiscalPeriodLockAction::Reopen && ($targetLockId === null || $targetLockId < 1)) {
            throw new InvalidArgumentException('Reopen requests require a positive integer target_lock_id.');
        }

        if (! SupplierPaymentDocument::validReturnReason($reason)) {
            throw new InvalidArgumentException('Fiscal period governance reason must be 1 to 1000 visible non-control characters.');
        }

        return [
            'request_key' => $requestKey,
            'action' => $resolvedAction,
            'fiscal_year_code' => $startPeriod->fiscalYearCode,
            'start_date' => $startPeriod->calendarDate,
            'end_date' => $endPeriod->calendarDate,
            'target_lock_id' => $targetLockId,
            'reason' => $reason,
        ];
    }

    /**
     * @param  array{
     *     request_key: string,
     *     action: FiscalPeriodLockAction,
     *     fiscal_year_code: string,
     *     start_date: string,
     *     end_date: string,
     *     target_lock_id: ?int,
     *     reason: string,
     * }  $normalized
     */
    private static function contentHash(array $normalized): string
    {
        try {
            $encoded = json_encode([
                'request_key' => $normalized['request_key'],
                'action' => $normalized['action']->value,
                'fiscal_year_code' => $normalized['fiscal_year_code'],
                'start_date' => $normalized['start_date'],
                'end_date' => $normalized['end_date'],
                'target_lock_id' => $normalized['target_lock_id'],
                'reason' => $normalized['reason'],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to hash fiscal period lock request payload.', 0, $exception);
        }

        return hash('sha256', $encoded);
    }
}
