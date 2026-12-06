<?php

declare(strict_types=1);

use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Events\FollowCreated;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Features\Interactions\Actions\ManageFollowsAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->manager = app(ManageInteractionsAction::class);
    $this->actor = engagementActor();
    $this->subject = engagementSubject();
});

it('prevents duplicate active follows', function (): void {
    Event::fake([FollowCreated::class]);

    $first = $this->manager->follow($this->actor, $this->subject);
    $second = $this->manager->follow($this->actor, $this->subject);

    expect($first->status)->toBe(FollowStatus::Active)
        ->and($second->status)->toBe(FollowStatus::Active)
        ->and($second->is($first))->toBeTrue();
    Event::assertDispatchedTimes(FollowCreated::class, 1);
});

it('unfollows without deleting', function (): void {
    $follow = $this->manager->follow($this->actor, $this->subject);
    expect($this->manager->unfollow($this->actor, $this->subject)?->wasActive)->toBeTrue()
        ->and($this->manager->unfollow($this->actor, $this->subject))->toBeNull();

    expect($follow->fresh()->status)->toBe(FollowStatus::Unfollowed);
});

it('unfollows a muted follow without decrementing active follower counts twice', function (): void {
    $manager = app(ManageFollowsAction::class);
    $actor = engagementActor();
    $subject = engagementSubject();
    $follow = $manager->follow($actor, $subject);
    $manager->muteFollow($actor, $subject);

    Event::fake([FollowRemoved::class]);

    expect($manager->unfollow($actor, $subject)?->wasActive)->toBeFalse()
        ->and($manager->unfollow($actor, $subject))->toBeNull();

    expect($follow->fresh()->status)->toBe(FollowStatus::Unfollowed);

    Event::assertNotDispatched(FollowRemoved::class);
});
