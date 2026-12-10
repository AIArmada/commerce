<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Tracking\Queries;

use AIArmada\Communications\Features\Tracking\Api\TrackingApi;
use AIArmada\Communications\Features\Tracking\Models\CommunicationTrackingToken;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentTrackingApi implements TrackingApi
{
    /** @return class-string<Model> */
    public function tokenModelClass(): string
    {
        return CommunicationTrackingToken::class;
    }
}
