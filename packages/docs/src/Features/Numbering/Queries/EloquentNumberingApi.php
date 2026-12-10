<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Numbering\Queries;

use AIArmada\Docs\Features\Numbering\Actions\ManageDocSequences;
use AIArmada\Docs\Features\Numbering\Api\NumberingApi;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;

final readonly class EloquentNumberingApi implements NumberingApi
{
    public function __construct(
        private ManageDocSequences $sequences,
    ) {}

    public function sequenceModelClass(): string
    {
        return DocSequence::class;
    }

    public function createSequence(array $data): string
    {
        return $this->sequences->create($data);
    }

    public function updateSequence(string $sequenceId, array $data): void
    {
        $this->sequences->update($sequenceId, $data);
    }

    public function deleteSequences(array $sequenceIds): void
    {
        $this->sequences->remove($sequenceIds);
    }

    public function previewNextNumber(string $sequenceId): string
    {
        return DocSequence::query()->findOrFail($sequenceId)->previewNextNumber();
    }
}
