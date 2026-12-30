<?php

declare(strict_types=1);

namespace App;

use DateTimeInterface;
use Illuminate\Database\Connection;
use RuntimeException;

final class SalesJournalWriter
{
    public function __construct(private Connection $connection) {}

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
