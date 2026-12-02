<?php

declare(strict_types=1);

namespace AIArmada\FilamentPricing\Policies\Concerns;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Eloquent\Model;

trait HandlesPricingOwnerScoping
{
    private function canAccess(Model $model): bool
    {
        $config = OwnerScopeConfigFactory::forModelClass($model::class);

        if (! $config->enabled) {
            return true;
        }

        $owner = OwnerContext::resolveConfigured($config);

        if ($owner === null) {
            return OwnerContext::isExplicitGlobal() && $this->isGlobalModel($model);
        }

        if ($this->belongsToOwner($model, $owner)) {
            return true;
        }

        return ! OwnerScopeOverride::suppressIncludeGlobal() && $config->includeGlobal
            && $this->isGlobalModel($model);
    }

    private function canMutate(Model $model): bool
    {
        $config = OwnerScopeConfigFactory::forModelClass($model::class);

        if (! $config->enabled) {
            return true;
        }

        $owner = OwnerContext::resolveConfigured($config);

        return $owner === null
            ? OwnerContext::isExplicitGlobal() && $this->isGlobalModel($model)
            : $this->belongsToOwner($model, $owner);
    }

    private function belongsToOwner(Model $model, Model $owner): bool
    {
        if (! method_exists($model, 'belongsToOwner')) {
            return false;
        }

        /** @var bool $belongs */
        $belongs = $model->belongsToOwner($owner);

        return $belongs;
    }

    private function isGlobalModel(Model $model): bool
    {
        if (! method_exists($model, 'isGlobal')) {
            return false;
        }

        /** @var bool $isGlobal */
        $isGlobal = $model->isGlobal();

        $config = OwnerScopeConfigFactory::forModelClass($model::class);

        return $isGlobal && $model->getAttribute($config->ownerTypeColumn) === null && $model->getAttribute($config->ownerIdColumn) === null;
    }
}
