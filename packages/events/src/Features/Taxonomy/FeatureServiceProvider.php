<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy;

use AIArmada\Events\Contracts\EventClassificationResolver;
use AIArmada\Events\Contracts\EventScopeCascadeDeleter;
use AIArmada\Events\Contracts\EventScopeCloner;
use AIArmada\Events\Contracts\EventTaxonomyHierarchy;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Taxonomy\Queries\DefaultEventClassificationResolver;
use AIArmada\Events\Features\Taxonomy\Queries\EventTaxonomyHierarchyService;
use AIArmada\Events\Platform\SharedCatalogPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->tag(Extensions\TaxonomyDeleteCascadeExtension::class, EventScopeCascadeDeleter::class);
        $app->tag(Extensions\TaxonomyCloneScopeExtension::class, EventScopeCloner::class);

        if (config('events.models.classification') === null) {
            config(['events.models.classification' => EventClassification::class]);
        }

        $app->singleton(EventTaxonomyHierarchy::class, EventTaxonomyHierarchyService::class);

        if (config('events.classifications.resolver') === null) {
            $app->bind(EventClassificationResolver::class, DefaultEventClassificationResolver::class);
        }
    }

    public function boot(): void
    {
        foreach ([EventTaxonomy::class, EventTerm::class] as $model) {
            if (Gate::getPolicyFor($model) === null) {
                Gate::policy($model, SharedCatalogPolicy::class);
            }
        }

        EventTaxonomy::saved(EventTaxonomyHierarchyService::flushRequestCache(...));
        EventTaxonomy::deleted(EventTaxonomyHierarchyService::flushRequestCache(...));
        EventTerm::saved(EventTaxonomyHierarchyService::flushRequestCache(...));
        EventTerm::deleted(EventTaxonomyHierarchyService::flushRequestCache(...));
    }
}
