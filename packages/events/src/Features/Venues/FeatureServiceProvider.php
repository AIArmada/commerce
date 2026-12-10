<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Events\Platform\SharedCatalogPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag(Extensions\VenuesDeleteCascadeExtension::class, \AIArmada\Events\Contracts\EventScopeCascadeDeleter::class);
        $app->tag(Extensions\VenuesCloneScopeExtension::class, \AIArmada\Events\Contracts\EventScopeCloner::class);

        $this->defaultModelConfig('venue', Venue::class);
        $this->defaultModelConfig('venue_space', VenueSpace::class);
        $this->defaultModelConfig('location', EventLocation::class);
        $this->defaultModelConfig('facility', FacilityType::class);
    }

    public function boot(): void
    {
        foreach ([ModelResolver::venueClass(), ModelResolver::venueSpaceClass()] as $model) {
            if (Gate::getPolicyFor($model) === null) {
                Gate::policy($model, SharedCatalogPolicy::class);
            }
        }
    }

    /**
     * @param  class-string  $model
     */
    private function defaultModelConfig(string $key, string $model): void
    {
        if (config('events.models.' . $key) !== null) {
            return;
        }

        config(['events.models.' . $key => $model]);
    }
}
