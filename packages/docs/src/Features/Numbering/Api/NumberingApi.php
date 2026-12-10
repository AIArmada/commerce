<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Numbering\Api;

interface NumberingApi
{
    public function sequenceModelClass(): string;

    /** @param array<string, mixed> $data */
    public function createSequence(array $data): string;

    /** @param array<string, mixed> $data */
    public function updateSequence(string $sequenceId, array $data): void;

    /** @param list<string> $sequenceIds */
    public function deleteSequences(array $sequenceIds): void;

    public function previewNextNumber(string $sequenceId): string;
}
