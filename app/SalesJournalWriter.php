<?php

declare(strict_types=1);

namespace App;

use DateTimeInterface;
use DomainException;
use Illuminate\Database\Connection;
use RuntimeException;

final class SalesJournalWriter
{
    public function __construct(private Connection $connection) {}

    public function original(object $row): PostedJournalEntry
    {
        $lines = [];
        foreach ($this->connection->table('journal_entry_lines')->useWritePdo()
            ->where('journal_entry_id', $row->id)->orderBy('line_number')->sharedLock()->get() as $line) {
            if ((int) $line->line_number !== count($lines) + 1) {
                throw new DomainException('Invalid journal sequence.');
            }
            $lines[] = (array) $line;
        }
        $journal = PostedJournalEntry::posting((int) $row->id, $row->entry_key, $row->source_type, $row->source_id,
            $row->posting_date, (int) $row->posted_by, $lines);
        if ($row->balanced_total_bdt !== $journal->balancedTotalBdt || ! hash_equals($row->request_hash, $journal->fingerprint())) {
            throw new DomainException('Sales journal requires reconciliation.');
        }

        return $journal;
    }

    public function insert(PostedJournalEntry $journal, DateTimeInterface $timestamp): int
    {
        if ($this->connection->transactionLevel() < 1) {
            throw new RuntimeException('Sales journals require a posting transaction.');
        }
        $entryId = $this->connection->table('journal_entries')->insertGetId([
            'entry_key' => $journal->entryKey,
            'kind' => $journal->kind,
            ...($journal->kind === 'reversal' ? [
                'reverses_entry_id' => $journal->reversesEntryId,
                'reversal_reason' => $journal->reversalReason,
            ] : []),
            'source_type' => $journal->sourceType,
            'source_id' => $journal->sourceId,
            'posting_date' => $journal->postingDate,
            'balanced_total_bdt' => $journal->balancedTotalBdt,
            'request_hash' => $journal->fingerprint(),
            'posted_by' => $journal->postedBy,
            'posted_at' => $timestamp->format('Y-m-d H:i:sP'),
        ]);
        $lines = [];
        foreach ($journal->lines as $line) {
            $lines[] = ['journal_entry_id' => $entryId, ...$line];
        }
        if ($entryId < 1 || ! $this->connection->table('journal_entry_lines')->insert($lines)) {
            throw new RuntimeException('Sales journal could not be saved.');
        }

        return $entryId;
    }
}
