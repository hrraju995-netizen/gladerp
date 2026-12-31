<?php

declare(strict_types=1);

namespace App;

use Brick\Math\BigDecimal;
use DomainException;

/**
 * Quantity and stock-ledger projection for approved Purchase Returns (Issue / purchase_return)
 * and Sales Returns (Receipt / sales_return), enforcing exact replay verification without
 * double-counting returned quantities.
 */
final readonly class TradeReturnPostingPlan
{
    /**
     * @param  list<StockPostingRequest>  $entries
     * @param  array<string, string>  $remainingReturnableByLine
     */
    private function __construct(
        public array $entries,
        public array $remainingReturnableByLine,
        public bool $replayed,
        public ?int $journalEntryId = null,
        public ?string $cogsReversedBdt = null,
        public ?array $creditNote = null,
        public ?array $debitNote = null,
    ) {}

    /** @param array{credit_note_key:string,journal_entry_id:string,amount_bdt:string,invoices:array<string,string>}|null $note */
    public function withCreditNote(?array $note): self
    {
        return new self($this->entries, $this->remainingReturnableByLine, $this->replayed, $this->journalEntryId, $this->cogsReversedBdt, $note);
    }

    public function withDebitNote(PostedJournalEntry $journal, int $id): self
    {
        $bills = [];
        foreach ($journal->lines as $line) {
            if ($line['bill_key'] !== null) {
                $bills[$line['bill_key']] = $line['amount_bdt'];
            }
        }
        if (! $bills || $id < 1) {
            throw new DomainException('Missing debit note allocations.');
        }

        return new self($this->entries, $this->remainingReturnableByLine, $this->replayed, debitNote: [
            'debit_note_key' => $journal->entryKey, 'journal_entry_id' => (string) $id, 'bills' => $bills,
            'amount_bdt' => (string) BigDecimal::sum(...array_values($bills))->toScale(2),
        ]);
    }

    public function withJournal(int $entryId, string $amount): self
    {
        return new self($this->entries, $this->remainingReturnableByLine, $this->replayed, $entryId, $amount);
    }

    public static function movementKindFor(TradeOrderKind $orderKind): StockMovementKind
    {
        return match ($orderKind) {
            TradeOrderKind::Purchase => StockMovementKind::Issue,
            TradeOrderKind::Sales => StockMovementKind::Receipt,
        };
    }

    public static function sourceTypeFor(TradeOrderKind $orderKind): string
    {
        return match ($orderKind) {
            TradeOrderKind::Purchase => 'purchase_return',
            TradeOrderKind::Sales => 'sales_return',
        };
    }

    /**
     * @param  list<array{order_line_key: string, product_id: int, quantity: string}>  $fulfilledLines
     * @param  array<string, string>  $alreadyReturnedByLine  Effective posted return totals including any prior posting of this return.
     * @param  array<string, string>  $postedHashes  Complete line-key/fingerprint map for this return's ledger identity.
     */
    public static function prepare(
        TradeReturnDocument $return,
        int $expectedVersion,
        int $actorId,
        array $fulfilledLines,
        array $alreadyReturnedByLine,
        array $postedHashes,
    ): self {
        if ($actorId < 1
            || $return->workflow->state !== OrderApprovalState::Approved
            || $return->workflow->version !== $expectedVersion) {
            throw new DomainException('Posting requires the current approved Trade Return.');
        }

        $replayed = $postedHashes !== [];
        if ($replayed && count($postedHashes) !== count($return->lines)) {
            throw new DomainException('Incomplete trade return posting requires reconciliation.');
        }

        $kind = self::movementKindFor($return->orderKind);
        $sourceType = self::sourceTypeFor($return->orderKind);
        $entries = [];

        foreach ($return->lines as $line) {
            $key = $line['order_line_key'];
            $entry = new StockPostingRequest(
                $kind,
                $actorId,
                $line['product_id'],
                $return->warehouseId,
                $sourceType,
                $return->returnKey,
                $key,
                $line['quantity'],
                null,
                null,
            );
            if ($replayed) {
                if (! is_string($postedHashes[$key] ?? null) || ! hash_equals($entry->fingerprint(), $postedHashes[$key])) {
                    throw new DomainException('Conflicting trade return posting requires reconciliation.');
                }
                $alreadyReturnedByLine[$key] = StockQuantity::from($alreadyReturnedByLine[$key] ?? null, 18)
                    ->minus($entry->quantity)->decimal();
            } else {
                $entries[] = $entry;
            }
        }

        return new self(
            $entries,
            $return->remainingReturnableByLine($fulfilledLines, $alreadyReturnedByLine),
            $replayed,
        );
    }
}
