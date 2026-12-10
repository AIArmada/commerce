<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Api;

interface AggregateApi
{
    /** @return class-string */
    public function batchModelClass(): string;

    /** @return class-string */
    public function threadModelClass(): string;

    /** @return class-string */
    public function recipientModelClass(): string;

    /** @return class-string */
    public function contentModelClass(): string;

    /** @return class-string */
    public function referenceModelClass(): string;

    /** @return class-string */
    public function attachmentModelClass(): string;

    /** @return array<int, string> */
    public function recipientIdsForCommunication(string $communicationId, string $recipientType, string $recipientId, string $role): array;
}
