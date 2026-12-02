<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Enums\ReminderStatus;
use AIArmada\Engagement\Enums\SubscriptionStatus;
use AIArmada\Engagement\Events\FollowCreated;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Events\ShareCompleted;
use AIArmada\Engagement\Events\ShareCreated;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Share;
use AIArmada\Engagement\Features\Reminders\Actions\ManageRemindersAction;
use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use AIArmada\Engagement\Features\Subscriptions\Actions\ManageSubscriptionsAction;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use AIArmada\Engagement\Tests\Fixtures\EngagementActor;
use AIArmada\Engagement\Tests\Fixtures\EngagementSubject;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

it('rejects unsaved actors and subjects before any engagement write', function (): void {
    $manager = app(ManageInteractionsAction::class);
    $actor = engagementActor();
    $unsavedSubject = new EngagementSubject;
    $unsavedSubject->setAttribute($unsavedSubject->getKeyName(), (string) Str::uuid());

    expect(fn () => $manager->follow($actor, $unsavedSubject))
        ->toThrow(InvalidArgumentException::class, 'must be persisted');

    $unsavedActor = new EngagementActor;
    $unsavedActor->setAttribute($unsavedActor->getKeyName(), (string) Str::uuid());
    $subject = engagementSubject();

    expect(fn () => $manager->respond($unsavedActor, $subject, 'interested'))
        ->toThrow(InvalidArgumentException::class, 'must be persisted')
        ->and(Follow::query()->count())->toBe(0);
});

it('journals the counter partition from the event owner instead of the ambient owner', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $actor = engagementActor();
    $subject = engagementSubject();

    $event = new FollowCreated(
        (string) Str::uuid(),
        $actor->getMorphClass(),
        (string) $actor->getKey(),
        $subject->getMorphClass(),
        (string) $subject->getKey(),
        $ownerA->getMorphClass(),
        (string) $ownerA->getKey(),
    );

    OwnerContext::withOwner($ownerB, fn () => app(UpdateEngagementCountersAction::class)->onFollowCreated($event));

    $ownerAValue = OwnerContext::withOwner($ownerA, fn (): int => app(UpdateEngagementCountersAction::class)
        ->value($subject, 'followers'));
    $ownerBValue = OwnerContext::withOwner($ownerB, fn (): int => app(UpdateEngagementCountersAction::class)
        ->value($subject, 'followers'));

    expect($ownerAValue)->toBe(1)
        ->and($ownerBValue)->toBe(0);
});

it('clears muted_at and does not emit a second removal when unfollowing a muted follow', function (): void {
    Event::fake([FollowRemoved::class]);

    $manager = app(ManageInteractionsAction::class);
    $actor = engagementActor();
    $subject = engagementSubject();

    $follow = $manager->follow($actor, $subject);
    $manager->muteFollow($actor, $subject);
    $manager->unfollow($actor, $subject);

    expect($follow->fresh()->status)->toBe(FollowStatus::Unfollowed)
        ->and($follow->fresh()->muted_at)->toBeNull()
        ->and($follow->fresh()->unfollowed_at)->not->toBeNull();

    Event::assertNotDispatched(FollowRemoved::class);
});

it('keeps subscription matching scoped to the active owner partition', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    $subscriber = engagementActor();
    $subject = engagementSubject();

    OwnerContext::withOwner($ownerA, fn () => app(ManageSubscriptionsAction::class)
        ->subscribe($subscriber, $subject, 'updates'));

    $matches = OwnerContext::withOwner($ownerB, fn (): array => iterator_to_array(
        app(ManageSubscriptionsAction::class)->matchingSubscriptions($subject, 'event_published'),
    ));

    expect($matches)->toBeEmpty();
});

it('requires persisted recipients and subjects for reminders', function (): void {
    $recipient = engagementActor();
    $unsaved = new EngagementSubject;
    $unsaved->setAttribute($unsaved->getKeyName(), (string) Str::uuid());

    expect(fn () => app(ManageRemindersAction::class)->setReminder($recipient, $unsaved, 'before_start', [
        'remind_at' => now()->addHour(),
    ]))->toThrow(InvalidArgumentException::class, 'must be persisted');
});

it('rejects cancelled follow creation and removal without emitting lifecycle events', function (): void {
    $manager = app(ManageInteractionsAction::class);
    $actor = engagementActor();
    $subject = engagementSubject();
    $other = engagementSubject();
    $follow = $manager->follow($actor, $subject);

    Event::fake([FollowCreated::class, FollowRemoved::class]);
    Follow::saving(static fn (): bool => false);

    expect(fn () => $manager->follow($actor, $other))->toThrow(RuntimeException::class, 'Follow creation was cancelled.')
        ->and(fn () => $manager->unfollow($actor, $subject))->toThrow(RuntimeException::class, 'Follow update was cancelled.');

    expect($follow->fresh()->status)->toBe(FollowStatus::Active)
        ->and(Follow::query()->count())->toBe(1);

    Event::assertNotDispatched(FollowCreated::class);
    Event::assertNotDispatched(FollowRemoved::class);
});

it('rejects cancelled subscription writes and preserves the active subscription', function (): void {
    $manager = app(ManageSubscriptionsAction::class);
    $actor = engagementActor();
    $subject = engagementSubject();
    $other = engagementSubject();
    $subscription = $manager->subscribe($actor, $subject);

    Subscription::saving(static fn (): bool => false);

    expect(fn () => $manager->subscribe($actor, $other))->toThrow(RuntimeException::class, 'Subscription creation was cancelled.')
        ->and(fn () => $manager->unsubscribe($actor, $subject))->toThrow(RuntimeException::class, 'Subscription update was cancelled.')
        ->and(fn () => $manager->muteSubscription($subscription))->toThrow(RuntimeException::class, 'Subscription update was cancelled.');

    expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(Subscription::query()->count())->toBe(1);
});

it('rejects cancelled reminder writes without changing the delivery state', function (): void {
    $manager = app(ManageRemindersAction::class);
    $actor = engagementActor();
    $subject = engagementSubject();
    $other = engagementSubject();
    $options = ['remind_at' => now()->addHour()];
    $reminder = $manager->setReminder($actor, $subject, 'event', $options);

    Reminder::saving(static fn (): bool => false);

    expect(fn () => $manager->setReminder($actor, $other, 'event', $options))->toThrow(RuntimeException::class, 'Reminder creation was cancelled.')
        ->and(fn () => $manager->cancelRecord($reminder))->toThrow(RuntimeException::class, 'Reminder update was cancelled.')
        ->and(fn () => $manager->markSent($reminder))->toThrow(RuntimeException::class, 'Reminder update was cancelled.')
        ->and(fn () => $manager->markFailed($reminder, 'failure'))->toThrow(RuntimeException::class, 'Reminder update was cancelled.');

    expect($reminder->fresh()->status)->toBe(ReminderStatus::Pending)
        ->and(Reminder::query()->count())->toBe(1);
});

it('does not emit share events when completion is cancelled', function (): void {
    $actor = engagementActor();
    $subject = engagementSubject();

    Event::fake([ShareCreated::class, ShareCompleted::class]);
    Share::updating(static fn (): bool => false);

    expect(fn () => app(ManageInteractionsAction::class)->share($actor, $subject))
        ->toThrow(RuntimeException::class, 'Share completion was cancelled.');

    expect(Share::query()->count())->toBe(0);
    Event::assertNotDispatched(ShareCreated::class);
    Event::assertNotDispatched(ShareCompleted::class);
});
