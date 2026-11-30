<?php

declare(strict_types=1);

use AIArmada\Engagement\Notifications\EngagementReminderNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

test('EngagementReminderNotification → it delegates queuing to managed notification delivery', function (): void {
    $notification = new EngagementReminderNotification;

    expect($notification)->not->toBeInstanceOf(ShouldQueue::class);
});
