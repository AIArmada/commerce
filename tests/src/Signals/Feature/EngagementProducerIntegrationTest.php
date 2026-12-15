<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsEngagementTestCase;
use AIArmada\Engagement\Events\BookmarkCreated;
use AIArmada\Engagement\Features\Interactions\Actions\ManageBookmarksAction;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Tests\Fixtures\EngagementActor;
use AIArmada\Engagement\Tests\Fixtures\EngagementSubject;
use AIArmada\Signals\Features\Ingestion\Actions\CommerceSignalsRecorder;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(SignalsEngagementTestCase::class);

it('records an actual bookmark producer only with property consent and preserves the source transaction', function (): void {
    $property = TrackedProperty::query()->create(['name' => 'Engagement producer', 'slug' => 'engagement-producer']);
    $actor = EngagementActor::query()->create(['name' => 'Actor', 'email' => 'signals-bookmarker@example.test', 'password' => 'secret']);
    $subject = EngagementSubject::query()->create(['name' => 'Subject', 'email' => 'signals-bookmark-subject@example.test', 'password' => 'secret']);
    $other = EngagementSubject::query()->create(['name' => 'Other subject', 'email' => 'signals-bookmark-other@example.test', 'password' => 'secret']);
    $manager = app(ManageBookmarksAction::class);
    $consent = app(ManageSignalConsent::class);

    $first = $manager->bookmark($actor, $subject);
    expect($first->exists)->toBeTrue()
        ->and(Bookmark::query()->forOwner()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $token = $consent->grant($property->id, 'bookmark-subject', ['analytics'], CarbonImmutable::now()->addDay());
    request()->attributes->set('signals.consent_token', $token);

    expect(fn () => DB::transaction(function () use ($manager, $actor, $other, $property): void {
        $bookmark = $manager->bookmark($actor, $other);
        expect($bookmark->exists)->toBeTrue()
            ->and(SignalInbox::query()->withoutOwnerScope()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);

        throw new RuntimeException('rollback bookmark and signal');
    }))->toThrow(RuntimeException::class, 'rollback bookmark and signal');

    expect(Bookmark::query()->forOwner()->count())->toBe(1)
        ->and($property->events()->count())->toBe(0);

    $observations = [];
    Event::listen(BookmarkCreated::class, static function (BookmarkCreated $event) use (&$observations): void {
        $observations[] = $event;
    });
    $bookmark = $manager->bookmark($actor, $other);
    expect($manager->bookmark($actor, $other)->id)->toBe($bookmark->id)
        ->and(Bookmark::query()->forOwner()->count())->toBe(2);
    app(ProcessSignalInbox::class)->run();

    $signal = $property->events()->where('event_name', 'engagement.bookmark.created')->sole();
    expect($observations)->toHaveCount(1)
        ->and($signal->source_event_id)->toBe(hash('sha256', $observations[0]->occurrenceId))
        ->and($signal->occurred_at->getTimestamp())->toBe($bookmark->bookmarked_at->getTimestamp())
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->owner_type)->toBe($property->owner_type)
        ->and($signal->revenue_minor)->toBe(0)
        ->and($signal->properties)->toBeNull();

    $recorder = app(CommerceSignalsRecorder::class);
    $recorder->recordDomainLifecycle($observations[0]);

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->count())->toBe(1);
    $manager->archiveBookmark($actor, $other);
    $manager->bookmark($actor, $other);

    app(ProcessSignalInbox::class)->run();

    expect($manager->bookmark($actor, $other)->id)->toBe($bookmark->id)
        ->and($observations)->toHaveCount(2)
        ->and($observations[1]->occurrenceId)->not->toBe($observations[0]->occurrenceId)
        ->and($property->events()->count())->toBe(2);
    $recorder->recordDomainLifecycle($observations[1]);
    expect($property->events()->count())->toBe(2);

    $consent->withdraw($property->id, 'bookmark-subject');
    $third = EngagementSubject::query()->create(['name' => 'Third subject', 'email' => 'signals-bookmark-third@example.test', 'password' => 'secret']);
    expect($manager->bookmark($actor, $third)->exists)->toBeTrue()
        ->and(Bookmark::query()->forOwner()->count())->toBe(3)
        ->and($property->events()->where('event_name', 'engagement.bookmark.created')->count())->toBe(2);
});
