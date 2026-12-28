<?php

namespace Tests\Unit;

use App\OrderApprovalState;
use App\OrderApprovalWorkflow;
use Closure;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Synthetic fingerprints and identities only; no application boot or database. */
class OrderApprovalWorkflowTest extends TestCase
{
    public function test_creator_editor_and_submitter_cannot_approve_frozen_contents(): void
    {
        $draft = OrderApprovalWorkflow::draft(1, hash('sha256', 'synthetic original'));
        $edited = $draft->revise(2, 1, hash('sha256', 'synthetic revision'));
        $submitted = $edited->submit(3, 2);
        foreach ([1, 2, 3] as $actor) {
            $this->rejects(fn () => $submitted->approve($actor, 3));
        }
        $approved = $submitted->approve(4, 3);
        $this->assertSame(OrderApprovalState::Approved, $approved->state);
        $this->assertSame(4, $approved->approvedBy);
        $this->assertSame(4, $approved->version);
        $this->assertSame($edited->contentHash, $approved->approvedContentHash);
        $this->assertSame(['created', 'revised', 'submitted', 'approved'], array_column($approved->events, 'action'));
        $this->assertSame(OrderApprovalState::Draft, $draft->state);
        $this->assertNull($submitted->approvedBy);
        foreach ([$submitted, $approved] as $frozen) {
            $this->rejects(fn () => $frozen->revise(5, $frozen->version, hash('sha256', 'changed')));
            $this->rejects(fn () => $frozen->submit(5, $frozen->version));
        }
    }

    public function test_return_invalidates_approval_even_when_contents_are_unchanged(): void
    {
        $approved = OrderApprovalWorkflow::draft(1, hash('sha256', 'synthetic'))->submit(2, 1)->approve(3, 2);
        $returned = $approved->returnToDraft(4, 3);
        $this->assertSame(OrderApprovalState::Draft, $returned->state);
        $this->assertNull($returned->submittedBy);
        $this->assertNull($returned->approvedBy);
        $this->assertNull($returned->approvedContentHash);
        $this->assertSame($approved->contentHash, $returned->contentHash);
        $this->assertSame(1, $returned->lastEditorId);
        $this->rejects(fn () => $returned->approve(5, 4));
        $resubmitted = $returned->submit(4, 4);
        $this->rejects(fn () => $resubmitted->approve(4, 5));
        $this->assertSame(6, $resubmitted->approve(5, 5)->version);
        $this->assertSame(3, $approved->approvedBy);
    }

    public function test_noop_revision_does_not_replace_last_editor_or_audit_history(): void
    {
        $draft = OrderApprovalWorkflow::draft(1, hash('sha256', 'synthetic'));
        $same = $draft->revise(2, 1, $draft->contentHash);
        $this->assertSame($draft, $same);
        $this->assertSame(1, $same->lastEditorId);
        $this->assertCount(1, $same->events);
        $this->rejects(fn () => $same->revise(2, 2, $same->contentHash));
    }

    public function test_invalid_identity_fingerprint_and_stale_transitions_fail_closed(): void
    {
        foreach (['', str_repeat('a', 63), str_repeat('A', 64), str_repeat('g', 64), str_repeat('a', 64)."\n"] as $hash) {
            $this->rejects(fn () => OrderApprovalWorkflow::draft(1, $hash));
        }
        $hash = hash('sha256', 'synthetic');
        foreach ([0, -1] as $actor) {
            $this->rejects(fn () => OrderApprovalWorkflow::draft($actor, $hash));
        }
        $draft = OrderApprovalWorkflow::draft(1, $hash);
        $this->rejects(fn () => $draft->approve(2, 1));
        $this->rejects(fn () => $draft->returnToDraft(2, 1));
        $this->rejects(fn () => $draft->submit(0, 1));
        $this->rejects(fn () => $draft->submit(2, 0));
        $submitted = $draft->submit(2, 1);
        $this->rejects(fn () => $submitted->approve(3, 1));
        $this->rejects(fn () => $submitted->returnToDraft(3, 1));
        $returned = $submitted->returnToDraft(3, 2);
        $this->assertNull($returned->submittedBy);
        $this->assertSame(3, $returned->version);
    }

    public function test_restoration_preserves_state_without_replaying_historical_events(): void
    {
        $draft = OrderApprovalWorkflow::draft(1, hash('sha256', 'synthetic'));
        $submitted = $draft->submit(2, 1);
        $approved = $submitted->approve(3, 2);
        foreach ([$draft, $submitted, $approved, $approved->returnToDraft(4, 3)] as $original) {
            $restored = OrderApprovalWorkflow::restore($original->snapshot(), $original->contentHash);
            $this->assertSame($original->snapshot(), $restored->snapshot());
            $this->assertSame([], $restored->events);
        }
        $restored = OrderApprovalWorkflow::restore($approved->snapshot(), $approved->contentHash);
        $returned = $restored->returnToDraft(4, 3);
        $this->assertCount(1, $returned->events);
        $this->assertSame('returned', $returned->events[0]['action']);
        $this->assertSame(4, $returned->events[0]['version']);
        $this->assertSame(3, $restored->approvedBy);
    }

    public function test_inconsistent_snapshot_fields_and_content_are_rejected(): void
    {
        $hash = hash('sha256', 'synthetic');
        $approved = OrderApprovalWorkflow::draft(1, $hash)->revise(2, 1, hash('sha256', 'revised'))->submit(3, 2)->approve(4, 3);
        $snapshot = $approved->snapshot();
        foreach ([['creator_id' => 0], ['last_editor_id' => '2'], ['version' => '4'], ['version' => 0],
            ['version' => 2147483648], ['version' => 2], ['state' => 'unknown'], ['state' => 'draft'],
            ['submitted_by' => null], ['submitted_by' => '3'], ['approved_by' => 1], ['approved_by' => 2],
            ['approved_by' => 3], ['approved_by' => null], ['approved_content_hash' => null],
            ['approved_content_hash' => $hash], ['content_hash' => $hash], ['events' => []]] as $changes) {
            $this->rejects(fn () => OrderApprovalWorkflow::restore(array_replace($snapshot, $changes), $approved->contentHash));
        }
        $missing = $snapshot;
        unset($missing['approved_by']);
        $this->rejects(fn () => OrderApprovalWorkflow::restore($missing, $approved->contentHash));
        $this->rejects(fn () => OrderApprovalWorkflow::restore($snapshot, $hash));
        $draft = OrderApprovalWorkflow::draft(1, $hash)->snapshot();
        $this->rejects(fn () => OrderApprovalWorkflow::restore([...$draft, 'last_editor_id' => 2], $hash));
        $this->rejects(fn () => OrderApprovalWorkflow::restore([...$draft, 'state' => 'submitted', 'submitted_by' => 2], $hash));
    }

    public function test_version_exhaustion_rejects_state_changes_without_overflow(): void
    {
        $draft = OrderApprovalWorkflow::draft(1, hash('sha256', 'synthetic'));
        $submitted = $draft->submit(2, 1);
        $approved = $submitted->approve(3, 2);
        foreach ([$draft, $submitted, $approved] as $original) {
            $restored = OrderApprovalWorkflow::restore([...$original->snapshot(), 'version' => 2147483647], $original->contentHash);
            if ($restored->state === OrderApprovalState::Draft) {
                $this->assertSame($restored, $restored->revise(2, 2147483647, $restored->contentHash));
                $this->rejects(fn () => $restored->revise(2, 2147483647, hash('sha256', 'changed')));
                $this->rejects(fn () => $restored->submit(2, 2147483647));
            } else {
                $this->rejects(fn () => $restored->returnToDraft(4, 2147483647));
                if ($restored->state === OrderApprovalState::Submitted) {
                    $this->rejects(fn () => $restored->approve(3, 2147483647));
                }
            }
            $this->assertSame(2147483647, $restored->version);
            $this->assertSame([], $restored->events);
        }
    }

    private function rejects(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid order transition accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
