<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting;

use AIArmada\Communications\Features\RecipientRouting\Queries\PreferenceAuditModelResolver;
use AIArmada\Communications\Runtime\PreferenceAuditModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PreferenceAuditModel::class, PreferenceAuditModelResolver::class);
    }
}
