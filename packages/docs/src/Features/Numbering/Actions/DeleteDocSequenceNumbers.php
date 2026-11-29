<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Numbering\Actions;

use AIArmada\Docs\Features\Numbering\Models\SequenceNumber;

final readonly class DeleteDocSequenceNumbers
{
    public function execute(string $sequenceId): void
    {
        SequenceNumber::query()
            ->withoutOwnerScope()
            ->where('doc_sequence_id', $sequenceId)
            ->delete();
    }
}
