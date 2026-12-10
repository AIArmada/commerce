<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Inbox;

use AIArmada\Communications\Features\Inbox\EntryPoints\Commands\PruneNotificationInboxesCommand;
use AIArmada\Communications\Features\Inbox\EntryPoints\Http\Livewire\InboxIndex;
use AIArmada\Communications\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Livewire\Livewire;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void {}

    public function boot(Application $app): void
    {
        if (class_exists(Livewire::class)) {
            Livewire::component('communications.inbox-index', InboxIndex::class);
        }

        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                PruneNotificationInboxesCommand::class,
            ]);
        });
    }
}
