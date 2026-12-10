<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Counters;

use AIArmada\Engagement\Events\BookmarkArchived;
use AIArmada\Engagement\Events\BookmarkCreated;
use AIArmada\Engagement\Events\BookmarkRemoved;
use AIArmada\Engagement\Events\FollowCreated;
use AIArmada\Engagement\Events\FollowMuted;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Events\FollowUnmuted;
use AIArmada\Engagement\Events\ReactionCreated;
use AIArmada\Engagement\Events\ReactionRemoved;
use AIArmada\Engagement\Events\ResponseCancelled;
use AIArmada\Engagement\Events\ResponseChanged;
use AIArmada\Engagement\Events\ResponseCreated;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Counters\Api\ReadsEngagementCounters;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ReadsEngagementCounters::class, UpdateEngagementCountersAction::class);
    }

    public function boot(): void
    {
        $app = $this->app;

        $service = $app->make(UpdateEngagementCountersAction::class);
        $dispatcher = $app->make(Dispatcher::class);

        $dispatcher->listen(FollowCreated::class, $service->onFollowCreated(...));
        $dispatcher->listen(FollowRemoved::class, $service->onFollowRemoved(...));
        $dispatcher->listen(FollowMuted::class, $service->onFollowMuted(...));
        $dispatcher->listen(FollowUnmuted::class, $service->onFollowUnmuted(...));
        $dispatcher->listen(BookmarkCreated::class, $service->onBookmarkCreated(...));
        $dispatcher->listen(BookmarkRemoved::class, $service->onBookmarkRemoved(...));
        $dispatcher->listen(BookmarkArchived::class, $service->onBookmarkArchived(...));
        $dispatcher->listen(ReactionCreated::class, $service->onReactionCreated(...));
        $dispatcher->listen(ReactionRemoved::class, $service->onReactionRemoved(...));
        $dispatcher->listen(ResponseCreated::class, $service->onResponseCreated(...));
        $dispatcher->listen(ResponseChanged::class, $service->onResponseChanged(...));
        $dispatcher->listen(ResponseCancelled::class, $service->onResponseCancelled(...));
    }
}
