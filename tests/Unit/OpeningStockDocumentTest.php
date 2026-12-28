<?php

namespace Tests\Unit;

use App\OpeningStockDocument;
use App\OpeningStockState;
use DomainException;
use PHPUnit\Framework\TestCase;

/** Pure workflow objects: no Laravel boot, database, files, real evidence or approval. */
class OpeningStockDocumentTest extends TestCase
{
    public function test_submit_freezes_content_and_independent_approval_binds_that_content(): void
    {
        $draft = $this->draft();
        $submitted = $draft->submit(1, 1);
        $approved = $submitted->approve(2, 2);
        $this->assertSame(OpeningStockState::Draft, $draft->state);
        $this->assertSame(OpeningStockState::Submitted, $submitted->state);
        $this->assertSame(OpeningStockState::Approved, $approved->state);
        $this->assertSame(3, $approved->version);
        $this->assertSame(2, $approved->approvedBy);
        $this->assertSame($draft->contentHash(), $approved->approvedContentHash);
        $this->assertSame(['created', 'submitted', 'approved'], array_column($approved->events, 'action'));
        $this->assertSame('1.250000', $approved->lines[0]['quantity']);
        $this->assertNull($draft->approvedBy);
        foreach ([$submitted, $approved] as $document) {
            $this->rejects(fn () => $document->revise(3, $document->version, 2, '2026-07-01', 'Other', $this->lines('2')));
        }
    }

    public function test_creator_latest_editor_and_submitter_cannot_approve_their_own_work(): void
    {
        $edited = $this->draft()->revise(2, 1, 2, '2026-07-01', 'Synthetic evidence', $this->lines('2'));
        $submitted = $edited->submit(3, 2);
        foreach ([1, 2, 3] as $actor) {
            $this->rejects(fn () => $submitted->approve($actor, 3));
        }
        $approved = $submitted->approve(4, 3);
        $this->assertSame(4, $approved->approvedBy);
        $this->assertSame(4, $approved->version);
        $this->assertNull($submitted->approvedBy);
    }

    public function test_return_clears_approval_and_requires_resubmission_even_if_content_is_unchanged(): void
    {
        $approved = $this->draft()->submit(1, 1)->approve(2, 2);
        $returned = $approved->returnToDraft(2, 3, 'Synthetic evidence needs correction');
        $this->assertSame(OpeningStockState::Draft, $returned->state);
        $this->assertSame(4, $returned->version);
        $this->assertNull($returned->approvedBy);
        $this->assertNull($returned->approvedContentHash);
        $this->assertNull($returned->submittedBy);
        $this->assertSame($approved->contentHash(), $returned->contentHash());
        $this->assertSame('Synthetic evidence needs correction', $returned->events[3]['reason']);
        $this->assertSame(2, $approved->approvedBy);
        $this->rejects(fn () => $returned->approve(3, 4));
        $this->rejects(fn () => $returned->submit(1, 3));
        $resubmitted = $returned->submit(1, 4)->approve(3, 5);
        $this->assertSame(6, $resubmitted->version);
        $this->assertSame(3, $resubmitted->approvedBy);
        $this->assertCount(6, $resubmitted->events);
    }

    public function test_noop_edits_preserve_last_editor_version_and_events(): void
    {
        $draft = $this->draft();
        $same = $draft->revise(2, 1, 2, '2026-07-01', 'Synthetic evidence', $this->lines('1.250000'));
        $this->assertSame($draft, $same);
        $this->assertSame(1, $same->lastEditorId);
        $this->assertCount(1, $same->events);
        $changed = $draft->revise(2, 1, 2, '2026-07-02', 'Synthetic evidence', $this->lines());
        $this->assertNotSame($draft->contentHash(), $changed->contentHash());
        $this->assertSame(2, $changed->version);
        $this->assertSame(2, $changed->lastEditorId);
    }

    public function test_invalid_content_and_stale_actions_are_rejected(): void
    {
        foreach (['2026-02-30', '2026-2-01', '0000-01-01', "2026-07-01\0"] as $date) {
            $this->rejects(fn () => OpeningStockDocument::draft(1, 2, $date, 'Synthetic evidence', $this->lines()));
        }
        foreach (['', '   ', "\u{00A0}", str_repeat('x', 256), "reference\0value"] as $evidence) {
            $this->rejects(fn () => OpeningStockDocument::draft(1, 2, '2026-07-01', $evidence, $this->lines()));
        }
        foreach ([[], [...$this->lines(), ...$this->lines()], $this->lines('0'), $this->lines('1.0000001'),
            [['product_id' => '7', 'quantity' => '1']], [['product_id' => 7, 'quantity' => '1', 'cost' => '5']]] as $lines) {
            $this->rejects(fn () => OpeningStockDocument::draft(1, 2, '2026-07-01', 'Synthetic evidence', $lines));
        }
        $draft = $this->draft();
        $this->rejects(fn () => $draft->submit(0, 1));
        $this->rejects(fn () => $draft->submit(1, 2));
        $this->rejects(fn () => $draft->approve(2, 1));
        $this->rejects(fn () => $draft->returnToDraft(1, 1, 'Reason'));
        $submitted = $draft->submit(1, 1);
        $this->rejects(fn () => $submitted->returnToDraft(2, 2, ''));
        $this->rejects(fn () => $submitted->approve(2, 1));
    }

    private function draft(): OpeningStockDocument
    {
        return OpeningStockDocument::draft(1, 2, '2026-07-01', 'Synthetic evidence', $this->lines());
    }

    /** @return list<array{product_id: int, quantity: string}> */
    private function lines(string $quantity = '1.25'): array
    {
        return [['product_id' => 7, 'quantity' => $quantity]];
    }

    private function rejects(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid opening stock operation accepted.');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
    }
}
