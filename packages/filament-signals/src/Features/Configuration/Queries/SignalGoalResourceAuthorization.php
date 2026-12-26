<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Configuration\Queries;

use AIArmada\FilamentSignals\Features\Configuration\Api\SignalGoalResourceAccess;
use AIArmada\FilamentSignals\Features\Configuration\EntryPoints\Filament\Resources\SignalGoalResource;

final class SignalGoalResourceAuthorization implements SignalGoalResourceAccess
{
    public function canCreate(): bool
    {
        return (bool) config('filament-signals.features.goals', true)
            && SignalGoalResource::canCreate();
    }

    public function createUrl(?string $propertyId): ?string
    {
        return $this->canCreate()
            ? SignalGoalResource::getUrl('create', ['property' => $propertyId])
            : null;
    }
}
