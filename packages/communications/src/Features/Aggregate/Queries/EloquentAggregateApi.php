<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Queries;

use AIArmada\Communications\Features\Aggregate\Api\AggregateApi;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationAttachment;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationContent;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationReference;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentAggregateApi implements AggregateApi
{
    /** @return class-string<Model> */
    public function batchModelClass(): string
    {
        return CommunicationBatch::class;
    }

    /** @return class-string<Model> */
    public function threadModelClass(): string
    {
        return CommunicationThread::class;
    }

    /** @return class-string<Model> */
    public function recipientModelClass(): string
    {
        return CommunicationRecipient::class;
    }

    /** @return class-string<Model> */
    public function contentModelClass(): string
    {
        return CommunicationContent::class;
    }

    /** @return class-string<Model> */
    public function referenceModelClass(): string
    {
        return CommunicationReference::class;
    }

    /** @return class-string<Model> */
    public function attachmentModelClass(): string
    {
        return CommunicationAttachment::class;
    }

    /** @return array<int, string> */
    public function recipientIdsForCommunication(string $communicationId, string $recipientType, string $recipientId, string $role): array
    {
        return CommunicationRecipient::query()
            ->forOwner()
            ->where('communication_id', $communicationId)
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('role', $role)
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->values()
            ->all();
    }
}
