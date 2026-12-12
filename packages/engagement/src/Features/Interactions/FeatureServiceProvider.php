<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions;

use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Api\ReadsInteractionCounts;
use AIArmada\Engagement\Features\Interactions\Api\ReadsInteractionState;
use AIArmada\Engagement\Features\Interactions\Api\WritesInteractionRecords;
use AIArmada\Engagement\Features\Interactions\Queries\ReadInteractionCountsQuery;
use AIArmada\Engagement\Features\Interactions\Queries\ReadInteractionStateQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(WritesInteractionRecords::class, ManageInteractionsAction::class);
        $app->bind(ReadsInteractionState::class, ReadInteractionStateQuery::class);
        $app->bind(ReadsInteractionCounts::class, ReadInteractionCountsQuery::class);
    }
}
