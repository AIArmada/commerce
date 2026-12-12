<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Inbox;

use AIArmada\Communications\Features\Inbox\EntryPoints\Commands\PruneNotificationInboxesCommand;
use AIArmada\Communications\Features\Inbox\EntryPoints\Http\Livewire\InboxIndex;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

final class FeatureServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PruneNotificationInboxesCommand::class,
            ]);
        }

        if (class_exists(Livewire::class)) {
            Livewire::component('communications.inbox-index', InboxIndex::class);
        }
    }
}
