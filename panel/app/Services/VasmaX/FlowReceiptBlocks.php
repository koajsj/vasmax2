<?php

namespace App\Services\VasmaX;

use Illuminate\Support\Facades\DB;

final class FlowReceiptBlocks
{
    private const BLOCK_SIZE = 1024;
    private const HASH_BYTES = 32;
    private const RECEIPTS = 'v2_vasmax_flow_event_receipts';
    private const BLOCKS = 'v2_vasmax_flow_receipt_blocks';

    /** The signed request holds the node's accounting locks. */
    public function pack(object $journal, int $acknowledged): int
    {
        $rowId = (int) $journal->id;
        $packed = (int) $journal->packed_sequence;
        abort_if($acknowledged > (int) $journal->last_sequence, 409, 'Flow WAL is ahead of panel accounting');
        $last = $packed + self::BLOCK_SIZE;
        if ($last > $acknowledged) {
            return $packed;
        }

        $first = $packed + 1;
        $source = DB::table(self::RECEIPTS)->where('journal_row_id', $rowId)->whereBetween('sequence', [$first, $last]);
        $rows = (clone $source)->orderBy('sequence')->lockForUpdate()->get(['sequence', 'payload_hash']);
        abort_unless($rows->count() === self::BLOCK_SIZE, 409, 'Incomplete FlowJournal receipt block');

        $hashes = '';
        foreach ($rows as $offset => $row) {
            abort_unless((int) $row->sequence === $first + $offset
                && preg_match('/\A[0-9a-f]{64}\z/', $row->payload_hash), 409, 'Invalid FlowJournal receipt block');
            $hashes .= hex2bin($row->payload_hash);
        }

        $key = ['journal_row_id' => $rowId, 'first_sequence' => $first];
        $checksum = $this->checksum($rowId, $first, $hashes);
        DB::table(self::BLOCKS)->insert($key + ['hashes' => base64_encode($hashes), 'checksum' => $checksum]);
        abort_unless(hash_equals($hashes, $this->readBlock($rowId, $first)), 409, 'FlowJournal receipt block verification failed');
        abort_unless($source->delete() === self::BLOCK_SIZE, 409, 'Incomplete FlowJournal receipt compaction');
        DB::table('v2_vasmax_flow_journals')->where('id', $rowId)->update(['packed_sequence' => $last]);

        return $last;
    }

    public function replayHashes(int $rowId, int $first, int $last, int $packed): array
    {
        if ($last < $first) {
            return [];
        }

        $hashes = [];
        $packedLast = min($last, $packed);
        for ($sequence = $first; $sequence <= $packedLast;) {
            $blockFirst = intdiv($sequence - 1, self::BLOCK_SIZE) * self::BLOCK_SIZE + 1;
            $block = $this->readBlock($rowId, $blockFirst);
            $blockLast = min($packedLast, $blockFirst + self::BLOCK_SIZE - 1);
            for (; $sequence <= $blockLast; ++$sequence) {
                $hashes[$sequence] = bin2hex(substr($block, ($sequence - $blockFirst) * self::HASH_BYTES, self::HASH_BYTES));
            }
        }
        if ($last > $packed) {
            $hashes += DB::table(self::RECEIPTS)->where('journal_row_id', $rowId)
                ->whereBetween('sequence', [max($first, $packed + 1), $last])->pluck('payload_hash', 'sequence')->all();
        }
        return $hashes;
    }

    public function store(array $receipts): void
    {
        DB::table(self::RECEIPTS)->insert($receipts);
    }

    private function readBlock(int $rowId, int $first): string
    {
        $row = DB::table(self::BLOCKS)->where(['journal_row_id' => $rowId, 'first_sequence' => $first])->first();
        $hashes = $row === null ? null : base64_decode($row->hashes, true);
        abort_unless(is_string($hashes) && strlen($hashes) === self::BLOCK_SIZE * self::HASH_BYTES
            && hash_equals($row->checksum, $this->checksum($rowId, $first, $hashes)), 409, 'Missing or damaged FlowJournal receipt block');
        return $hashes;
    }

    private function checksum(int $rowId, int $first, string $hashes): string
    {
        return hash('sha256', $rowId . ':' . $first . ':' . $hashes);
    }
}
