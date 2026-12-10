<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Queries;

use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentIngestionApi implements IngestionApi
{
    /** @return class-string<Model> */
    public function trackedPropertyModelClass(): string
    {
        return TrackedProperty::class;
    }

    /** @return class-string<Model> */
    public function signalIdentityModelClass(): string
    {
        return SignalIdentity::class;
    }

    /** @return class-string<Model> */
    public function signalSessionModelClass(): string
    {
        return SignalSession::class;
    }

    /** @return class-string<Model> */
    public function signalEventModelClass(): string
    {
        return SignalEvent::class;
    }
}
