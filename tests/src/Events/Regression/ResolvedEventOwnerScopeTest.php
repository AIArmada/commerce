<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventItinerary;
use AIArmada\Events\Features\Catalog\Models\EventItineraryItem;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesRule;
use AIArmada\Events\Features\Catalog\Models\EventTemplate;
use AIArmada\Events\Features\Catalog\Models\EventTemplateItem;
use AIArmada\Events\Features\Catalog\Policies\EventPolicy;
use AIArmada\Events\Features\Catalog\Policies\EventTemplatePolicy;
use AIArmada\Events\Features\Catalog\Queries\EventQueryService;
use AIArmada\Events\Features\Governance\Models\EventReport;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\Events\Features\Governance\Models\EventSubmissionAttachment;
use AIArmada\Events\Features\Registrations\Models\EventRegistration;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\Queries\OwnerScopedEventAdministrationStats;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

final class OwnerScopeDisabledEvent extends Event
{
    protected static bool $ownerScopeEnabled = false;
}

final class OwnerScopeCustomColumnsEvent extends Event
{
    protected static string $ownerScopeOwnerTypeColumn = 'host_owner_type';

    protected static string $ownerScopeOwnerIdColumn = 'host_owner_id';

    protected static bool $ownerScopeIncludeGlobal = false;
}

it('honors the configured event model disabling owner scoping throughout the event graph', function (): void {
    config()->set([
        'commerce-support.owner.enabled' => true,
        'events.owner.enabled' => true,
        'events.models.event' => OwnerScopeDisabledEvent::class,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $actor = User::factory()->create();
    $event = OwnerScopeDisabledEvent::query()->create(Event::factory()->raw());
    $occurrence = EventOccurrence::factory()->create([
        'event_id' => $event->id,
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $access = EventAccessPolicy::factory()->create(['event_id' => $event->id]);
    $registration = EventRegistration::factory()->create(['event_id' => $event->id]);
    $report = EventReport::factory()->create([
        'event_id' => $event->id,
        'reportable_type' => $event->getMorphClass(),
        'reportable_id' => $event->getKey(),
    ]);
    $submission = EventSubmission::factory()->create(['event_id' => $event->id]);
    $standalone = EventSubmission::factory()->create();
    $attachment = EventSubmissionAttachment::factory()->create(['event_submission_id' => $submission->id]);

    expect(OwnerScopeDisabledEvent::query()->findOrFail($event->id))->toBeInstanceOf(OwnerScopeDisabledEvent::class)
        ->and(EventWriteGuard::findOrFail($event->id)->is($event))->toBeTrue()
        ->and(EventOccurrence::query()->whereKey($occurrence->id)->exists())->toBeTrue()
        ->and(EventAccessPolicy::query()->whereKey($access->id)->exists())->toBeTrue()
        ->and($access->event()->getRelated())->toBeInstanceOf(OwnerScopeDisabledEvent::class)
        ->and(EventRegistration::query()->whereKey($registration->id)->exists())->toBeTrue()
        ->and(EventReport::query()->whereKey($report->id)->exists())->toBeTrue()
        ->and(EventSubmission::query()->whereKey([$submission->id, $standalone->id])->count())->toBe(2)
        ->and(EventSubmissionAttachment::query()->whereKey($attachment->id)->exists())->toBeTrue()
        ->and((new EventPolicy)->create($actor))->toBeTrue()
        ->and((new EventPolicy)->update($actor, $event))->toBeTrue();

    $stats = app(OwnerScopedEventAdministrationStats::class)->read();

    expect($stats->totalEvents)->toBe(1)
        ->and($stats->upcomingOccurrences)->toBe(1)
        ->and($stats->totalRegistrations)->toBe(1)
        ->and($stats->totalAttendances)->toBe(0)
        ->and($report->delete())->toBeTrue()
        ->and($standalone->delete())->toBeTrue();
});

it('keeps independent templates, series and itineraries owner scoped when event scoping is disabled', function (): void {
    config()->set([
        'commerce-support.owner.enabled' => true,
        'events.owner.enabled' => true,
        'events.owner.include_global' => false,
        'events.models.event' => OwnerScopeDisabledEvent::class,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    [$template, $item, $rule, $itineraryItem] = OwnerContext::withOwner($owner, function (): array {
        $template = EventTemplate::factory()->create();
        $series = EventSeries::factory()->create();
        $event = OwnerScopeDisabledEvent::query()->create(Event::factory()->raw());
        $itinerary = EventItinerary::factory()->create(['event_id' => $event->id]);

        return [
            $template,
            EventTemplateItem::factory()->create(['event_template_id' => $template->id]),
            EventSeriesRule::factory()->create(['event_series_id' => $series->id]),
            EventItineraryItem::factory()->create(['event_itinerary_id' => $itinerary->id, 'event_id' => $event->id]),
        ];
    });

    expect((new EventTemplatePolicy)->create($owner))->toBeFalse()
        ->and((new EventTemplatePolicy)->update($outsider, $template))->toBeFalse()
        ->and(fn () => EventTemplateItem::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => EventSeriesRule::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => EventItineraryItem::query()->count())->toThrow(NoCurrentOwnerException::class);

    OwnerContext::withOwner($owner, function () use ($owner, $template, $item, $rule, $itineraryItem): void {
        expect((new EventTemplatePolicy)->create($owner))->toBeTrue()
            ->and((new EventTemplatePolicy)->update($owner, $template))->toBeTrue()
            ->and(EventTemplateItem::query()->whereKey($item->id)->exists())->toBeTrue()
            ->and(EventSeriesRule::query()->whereKey($rule->id)->exists())->toBeTrue()
            ->and(EventItineraryItem::query()->whereKey($itineraryItem->id)->exists())->toBeTrue();
    });

    OwnerContext::withOwner($outsider, function () use ($item, $rule, $itineraryItem): void {
        expect(EventTemplateItem::query()->whereKey($item->id)->exists())->toBeFalse()
            ->and(EventSeriesRule::query()->whereKey($rule->id)->exists())->toBeFalse()
            ->and(EventItineraryItem::query()->whereKey($itineraryItem->id)->exists())->toBeFalse();
    });
});

it('keeps the default event model and its graph fail closed without an owner', function (?bool $packageEnabled, bool $globalEnabled): void {
    config()->set([
        'commerce-support.owner.enabled' => $globalEnabled,
        'events.owner.enabled' => $packageEnabled,
        'events.models.event' => Event::class,
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
    $actor = User::factory()->create();

    expect(fn () => Event::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => EventOccurrence::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => EventReport::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => EventSubmission::query()->count())->toThrow(NoCurrentOwnerException::class)
        ->and(fn () => app(OwnerScopedEventAdministrationStats::class)->read())->toThrow(NoCurrentOwnerException::class)
        ->and((new EventPolicy)->create($actor))->toBeFalse();
})->with([[true, false], [null, true]]);

it('uses configured event owner columns in child relations and owner queries and honors include-global overrides', function (): void {
    config()->set([
        'commerce-support.owner.enabled' => true,
        'events.owner.enabled' => true,
        'events.owner.include_global' => true,
        'events.models.event' => OwnerScopeCustomColumnsEvent::class,
    ]);
    Schema::table((new OwnerScopeCustomColumnsEvent)->getTable(), function (Blueprint $table): void {
        $table->string('host_owner_type')->nullable();
        $table->string('host_owner_id')->nullable();
    });

    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    [$event, $access] = OwnerContext::withOwner($owner, function (): array {
        $event = OwnerScopeCustomColumnsEvent::query()->create(Event::factory()->raw());

        return [$event, EventAccessPolicy::factory()->create(['event_id' => $event->id])];
    });

    OwnerContext::withOwner(null, function (): void {
        EventSubmission::factory()->create();
    });

    OwnerContext::withOwner($owner, function () use ($owner, $event, $access): void {
        $submission = EventSubmission::factory()->create([
            'target_type' => $owner->getMorphClass(),
            'target_id' => $owner->getKey(),
        ]);

        expect(EventAccessPolicy::query()->whereKey($access->id)->exists())->toBeTrue()
            ->and(EventWriteGuard::findOrFail($event->id)->is($event))->toBeTrue()
            ->and(app(EventQueryService::class)->findByOwner($owner)->modelKeys())->toBe([$event->id])
            ->and(EventSubmission::query()->pluck('id')->all())->toBe([$submission->id]);
    });

    OwnerContext::withOwner($outsider, function () use ($access): void {
        expect(EventAccessPolicy::query()->whereKey($access->id)->exists())->toBeFalse();
    });
});
