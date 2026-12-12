<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Reminders;

use AIArmada\Communications\CommunicationsServiceProvider;
use AIArmada\Engagement\Events\ReminderDue;
use AIArmada\Engagement\Features\Reminders\Actions\ManageRemindersAction;
use AIArmada\Engagement\Features\Reminders\Api\ReadsReminderState;
use AIArmada\Engagement\Features\Reminders\Api\WritesReminderRecords;
use AIArmada\Engagement\Features\Reminders\EntryPoints\Listeners\DispatchReminderThroughCommunications;
use AIArmada\Engagement\Features\Reminders\Queries\ReadReminderStateQuery;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(WritesReminderRecords::class, ManageRemindersAction::class);
        $app->bind(ReadsReminderState::class, ReadReminderStateQuery::class);

        if (\class_exists(CommunicationsServiceProvider::class)) {
            $app->make(Dispatcher::class)->listen(ReminderDue::class, DispatchReminderThroughCommunications::class);
        }
    }
}
