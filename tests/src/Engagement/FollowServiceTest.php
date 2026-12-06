<?php

declare(strict_types=1);

use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Events\FollowCreated;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Features\Interactions\Actions\ManageActorEngagementLifecycleAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageBookmarkCollectionItemsAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageFollowsAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollectionItem;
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

it('preserves follow identity and historical state across account restoration', function (): void {
    $selection = new ActorInteractionSelection([$this->subject->getMorphClass()], [], []);
    $lifecycle = app(ManageActorEngagementLifecycleAction::class);
    $first = $this->manager->followResult($this->actor, $this->subject);
    $second = $this->manager->followResult($this->actor, $this->subject);

    expect($first->created)->toBeTrue()
        ->and($second->created)->toBeFalse();

    $this->manager->muteFollow($this->actor, $this->subject);
    $snapshot = $lifecycle->snapshot($this->actor, $selection);
    $lifecycle->detach($this->actor, $selection);

    expect($first->record->fresh())->toBeNull();

    $lifecycle->restore($this->actor, $selection, $snapshot);
    $lifecycle->restore($this->actor, $selection, $snapshot);

    expect($first->record->fresh()->status)->toBe(FollowStatus::Muted)
        ->and($lifecycle->snapshot($this->actor, $selection)['follows'])->toHaveCount(1);
});

it('rejects malformed interaction snapshots before restoring rows', function (): void {
    $selection = new ActorInteractionSelection([$this->subject->getMorphClass()], [], []);
    $lifecycle = app(ManageActorEngagementLifecycleAction::class);
    $follow = $this->manager->follow($this->actor, $this->subject);
    $snapshot = $lifecycle->snapshot($this->actor, $selection);
    $lifecycle->detach($this->actor, $selection);

    $missing = $snapshot;
    unset($missing['collection_items']);

    expect(fn () => $lifecycle->restore($this->actor, $selection, $missing))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $lifecycle->restore($this->actor, $selection, [...$snapshot, 'responses' => ['invalid' => []]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $lifecycle->restore($this->actor, $selection, [...$snapshot, 'responses' => [null]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $lifecycle->restore($this->actor, $selection, [...$snapshot, 'unexpected' => []]))->toThrow(InvalidArgumentException::class)
        ->and($follow->fresh())->toBeNull();

    $lifecycle->restore($this->actor, $selection, $snapshot);

    expect($follow->fresh())->not->toBeNull();
});

it('does not query collection items for an empty bookmark detach', function (): void {
    $connection = (new BookmarkCollectionItem)->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        app(ManageBookmarkCollectionItemsAction::class)->detachForBookmarks([]);

        expect($connection->getQueryLog())->toBeEmpty();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});
