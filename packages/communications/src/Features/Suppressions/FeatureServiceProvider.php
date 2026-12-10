<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Suppressions;

use AIArmada\Communications\Features\Suppressions\Actions\CreateSuppressionAction;
use AIArmada\Communications\Features\Suppressions\Actions\LiftSuppressionAction;
use AIArmada\Communications\Features\Suppressions\Queries\SuppressionAuditModelResolver;
use AIArmada\Communications\Runtime\SuppressionAuditModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SuppressionAuditModel::class, SuppressionAuditModelResolver::class);
        $this->app->bind(CreateSuppressionAction::class);
        $this->app->bind(LiftSuppressionAction::class);
    }
}
