<?php

declare(strict_types=1);

namespace AIArmada\Growth\Queries;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Signals\Features\Ingestion\Api\IngestionApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class SignalEventQuery
{
    public function __construct(
        private ScopeSignalQueryToOwner $scopeSignalQueryToOwner,
        private IngestionApi $ingestionApi,
    ) {}

    /**
     * @return Builder<Model>
     */
    public function forExperiment(Experiment $experiment): Builder
    {
        /** @var class-string<Model> $signalEventModelClass */
        $signalEventModelClass = $this->ingestionApi->signalEventModelClass();
        $query = $signalEventModelClass::query()->where('tracked_property_id', $experiment->tracked_property_id);

        if (! OwnerScopeConfigFactory::forModelClass($signalEventModelClass)->enabled && ! Experiment::ownerScopeConfig()->enabled) {
            return $query;
        }

        $trackedProperty = $experiment->trackedProperty;

        if (! $trackedProperty instanceof Model) {
            return $query->whereKey([]);
        }

        $ownerType = $trackedProperty->getAttribute('owner_type');
        $ownerId = $trackedProperty->getAttribute('owner_id');
        $owner = OwnerContext::fromTypeAndId(
            is_string($ownerType) || is_int($ownerType) ? (string) $ownerType : null,
            is_string($ownerId) || is_int($ownerId) ? (string) $ownerId : null,
        );

        return $this->scopeSignalQueryToOwner->handle(
            $query,
            $owner,
            includeGlobal: false,
        );
    }
}
