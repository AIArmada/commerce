<?php

declare(strict_types=1);

use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Events\BookmarkRemoved;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Events\ResponseCancelled;
use AIArmada\Engagement\Features\Counters\Actions\UpdateEngagementCountersAction;
use AIArmada\Engagement\Features\Counters\Models\EngagementCounter;
use AIArmada\Engagement\Features\Interactions\Actions\DeleteSubjectEngagementAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageActorEngagementLifecycleAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->manager = app(ManageInteractionsAction::class);
    $this->counters = app(UpdateEngagementCountersAction::class);
    $this->actor = engagementActor();
    $this->subject = engagementSubject();
});

it('updates cached counters inside manager write transactions', function (): void {
    $this->manager->follow($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'followers'))->toBe(1);

    $this->manager->muteFollow($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'followers'))->toBe(0);

    $this->manager->unmuteFollow($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'followers'))->toBe(1);

    $this->manager->unfollow($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'followers'))->toBe(0);
});

it('updates bookmark, response, and reaction counters after writes', function (): void {
    $this->manager->bookmark($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'bookmarks'))->toBe(1);

    $this->manager->removeBookmark($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'bookmarks'))->toBe(0);

    $this->manager->respond($this->actor, $this->subject, 'interested');
    expect($this->counters->value($this->subject, 'responses'))->toBe(1);

    $this->manager->cancelResponse($this->actor, $this->subject);
    expect($this->counters->value($this->subject, 'responses'))->toBe(0);

    $this->manager->react($this->actor, $this->subject, 'like');
    expect($this->counters->value($this->subject, 'reactions'))->toBe(1)
        ->and($this->counters->value($this->subject, 'reactions', 'like'))->toBe(1);

    $this->manager->removeReaction($this->actor, $this->subject, 'like');
    expect($this->counters->value($this->subject, 'reactions'))->toBe(0)
        ->and($this->counters->value($this->subject, 'reactions', 'like'))->toBe(0);
});

it('keeps reaction counters unchanged when removal is vetoed', function (): void {
    $this->manager->react($this->actor, $this->subject, 'like');
    Reaction::saving(static fn (): bool => false);

    expect(fn () => $this->manager->removeReaction($this->actor, $this->subject, 'like'))
        ->toThrow(RuntimeException::class, 'Reaction removal was cancelled.');

    expect($this->counters->value($this->subject, 'reactions'))->toBe(1);
});

it('rolls back follow creation when counter persistence is cancelled', function (): void {
    EngagementCounter::saving(static fn (): bool => false);

    expect(fn () => $this->manager->follow($this->actor, $this->subject))
        ->toThrow(RuntimeException::class, 'Engagement counter write was cancelled.');

    expect(Follow::query()->count())->toBe(0)
        ->and(EngagementCounter::query()->count())->toBe(0);
});

it('rolls back aggregate and keyed counters when a keyed reaction counter is cancelled', function (): void {
    EngagementCounter::saving(static fn (EngagementCounter $counter): ?bool => $counter->counter_key === 'like' ? false : null);

    expect(fn () => $this->manager->react($this->actor, $this->subject, 'like'))
        ->toThrow(RuntimeException::class, 'Engagement counter write was cancelled.');

    expect(Reaction::query()->count())->toBe(0)
        ->and(EngagementCounter::query()->count())->toBe(0);
});

it('updates cached counters when actor engagements are detached', function (): void {
    $selection = new ActorInteractionSelection(
        [$this->subject->getMorphClass()],
        [$this->subject->getMorphClass()],
        [$this->subject->getMorphClass()],
    );

    $this->manager->follow($this->actor, $this->subject);
    $this->manager->bookmark($this->actor, $this->subject);
    $this->manager->respond($this->actor, $this->subject, 'going');

    expect($this->counters->value($this->subject, 'followers'))->toBe(1)
        ->and($this->counters->value($this->subject, 'bookmarks'))->toBe(1)
        ->and($this->counters->value($this->subject, 'responses'))->toBe(1)
        ->and($this->counters->value($this->subject, 'responses', 'going'))->toBe(1);

    app(ManageActorEngagementLifecycleAction::class)->detach($this->actor, $selection);

    expect($this->counters->value($this->subject, 'followers'))->toBe(0)
        ->and($this->counters->value($this->subject, 'bookmarks'))->toBe(0)
        ->and($this->counters->value($this->subject, 'responses'))->toBe(0)
        ->and($this->counters->value($this->subject, 'responses', 'going'))->toBe(0);
});

it('updates cached counters when subject engagement is deleted', function (): void {
    $this->manager->bookmark($this->actor, $this->subject);
    $this->manager->respond($this->actor, $this->subject, 'going');

    app(DeleteSubjectEngagementAction::class)->execute($this->subject, BookmarkStatus::Active, 'going');

    expect($this->counters->value($this->subject, 'bookmarks'))->toBe(0)
        ->and($this->counters->value($this->subject, 'responses'))->toBe(0)
        ->and($this->counters->value($this->subject, 'responses', 'going'))->toBe(0);
});

it('does not emit actor removal events when the outer transaction rolls back', function (): void {
    Event::fake([BookmarkRemoved::class, FollowRemoved::class, ResponseCancelled::class]);

    $this->manager->follow($this->actor, $this->subject);
    $this->manager->bookmark($this->actor, $this->subject);
    $this->manager->respond($this->actor, $this->subject, 'going');

    $selection = new ActorInteractionSelection(
        [$this->subject->getMorphClass()],
        [$this->subject->getMorphClass()],
        [$this->subject->getMorphClass()],
    );

    expect(fn () => DB::transaction(function () use ($selection): void {
        app(ManageActorEngagementLifecycleAction::class)->detach($this->actor, $selection);

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    Event::assertNotDispatched(BookmarkRemoved::class);
    Event::assertNotDispatched(FollowRemoved::class);
    Event::assertNotDispatched(ResponseCancelled::class);
});

it('does not emit subject removal events when the transaction rolls back', function (): void {
    Event::fake([BookmarkRemoved::class, ResponseCancelled::class]);

    $this->manager->bookmark($this->actor, $this->subject);
    $this->manager->respond($this->actor, $this->subject, 'going');

    expect(fn () => DB::transaction(function (): void {
        app(DeleteSubjectEngagementAction::class)->execute($this->subject, BookmarkStatus::Active, 'going');

        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');

    Event::assertNotDispatched(BookmarkRemoved::class);
    Event::assertNotDispatched(ResponseCancelled::class);
});
