<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Queries;

use AIArmada\Communications\Features\Aggregate\Api\AggregateApi;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;

final readonly class EloquentAggregateApi implements AggregateApi
{
    public function batchModelClass(): string
    {
        return CommunicationBatch::class;
    }

    public function threadModelClass(): string
    {
        return CommunicationThread::class;
    }
}
