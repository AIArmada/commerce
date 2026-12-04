<?php

declare(strict_types=1);

use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Features\Interactions\Models\Share;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;

it('creates engagement models via factories', function (): void {
    $follow = Follow::factory()->create([
        'follower_type' => 'user',
        'follower_id' => '11111111-1111-4111-8111-000000000001',
        'followable_type' => 'speaker',
        'followable_id' => '11111111-1111-4111-8111-000000000002',
    ]);
    expect($follow->exists)->toBeTrue();

    $bookmark = Bookmark::factory()->create([
        'bookmarker_type' => 'user',
        'bookmarker_id' => '11111111-1111-4111-8111-000000000001',
        'bookmarkable_type' => 'event',
        'bookmarkable_id' => '11111111-1111-4111-8111-000000000003',
    ]);
    expect($bookmark->exists)->toBeTrue();

    $response = Response::factory()->create([
        'responder_type' => 'user',
        'responder_id' => '11111111-1111-4111-8111-000000000001',
        'respondable_type' => 'event_occurrence',
        'respondable_id' => '11111111-1111-4111-8111-000000000004',
    ]);
    expect($response->exists)->toBeTrue();

    $subscription = Subscription::factory()->create([
        'subscriber_type' => 'user',
        'subscriber_id' => '11111111-1111-4111-8111-000000000001',
        'subscribable_type' => 'event_occurrence',
        'subscribable_id' => '11111111-1111-4111-8111-000000000004',
    ]);
    expect($subscription->exists)->toBeTrue();

    $reminder = Reminder::factory()->create([
        'remindable_type' => 'event_occurrence',
        'remindable_id' => '11111111-1111-4111-8111-000000000004',
        'recipient_type' => 'user',
        'recipient_id' => '11111111-1111-4111-8111-000000000001',
    ]);
    expect($reminder->exists)->toBeTrue();

    $share = Share::factory()->create([
        'shareable_type' => 'event',
        'shareable_id' => '11111111-1111-4111-8111-000000000003',
    ]);
    expect($share->exists)->toBeTrue();
});
