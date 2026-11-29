<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\ManageEventAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Venues\Models\Venue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class FormExtensionEvent extends Event
{
    protected $fillable = [
        'title', 'slug', 'summary', 'description',
        'type', 'schedule_kind', 'status', 'visibility', 'delivery_mode',
        'timezone', 'default_venue_id',
        'pricing_mode', 'registration_mode', 'issue_passes_for_free',
        'status_reason', 'metadata',
        'owner_type', 'owner_id', 'published_at', 'host_note',
    ];
}

final class FormExtensionOccurrence extends EventOccurrence
{
    protected $fillable = [
        'event_id',
        'title', 'slug',
        'starts_at', 'ends_at', 'timezone',
        'status', 'visibility', 'delivery_mode', 'capacity', 'is_featured',
        'pricing_mode', 'registration_mode', 'issue_passes_for_free',
        'published_at', 'delayed_at', 'postponed_at', 'rescheduled_at',
        'cancelled_at', 'completed_at', 'archived_at',
        'rescheduled_from_occurrence_id', 'rescheduled_to_occurrence_id',
        'status_reason', 'metadata', 'host_note',
    ];
}

beforeEach(function (): void {
    config()->set('events.features.owner.enabled', false);

    Schema::table((new FormExtensionEvent)->getTable(), function (Blueprint $table): void {
        $table->string('host_note')->nullable();
    });

    Schema::table((new FormExtensionOccurrence)->getTable(), function (Blueprint $table): void {
        $table->string('host_note')->nullable();
    });

    config()->set('events.models.event', FormExtensionEvent::class);
    config()->set('events.models.occurrence', FormExtensionOccurrence::class);
});

it('persists supported event extension attributes without exposing owner or lifecycle fields', function (): void {
    config()->set('events.features.owner.enabled', true);
    $owner = User::factory()->create();
    $outsider = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner, $outsider): void {
        $venue = OwnerContext::withOwner(null, fn (): Venue => Venue::factory()->create());
        $action = app(ManageEventAction::class);

        $event = $action->save(null, [
            'title' => 'Extension Event',
            'slug' => 'extension-event',
            'host_note' => 'created by host extension',
            'default_venue_id' => $venue->id,
        ], $owner);

        expect($event)->toBeInstanceOf(FormExtensionEvent::class)
            ->and($event->host_note)->toBe('created by host extension')
            ->and($event->default_venue_id)->toBe($venue->id);

        $updated = $action->save($event->id, [
            'host_note' => 'updated by host extension',
            'owner_id' => $outsider->id,
            'status' => 'published',
            'published_at' => now(),
        ], $owner);

        expect($updated->host_note)->toBe('updated by host extension')
            ->and((string) $updated->owner_id)->toBe((string) $owner->id)
            ->and($updated->status->getValue())->toBe('draft')
            ->and($updated->published_at)->toBeNull();
    });
});

it('rejects event extension attributes that reference a missing venue', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        expect(fn () => app(ManageEventAction::class)->save(null, [
            'title' => 'Invalid Venue Event',
            'slug' => 'invalid-venue-event',
            'default_venue_id' => (string) Str::uuid(),
        ], $owner))->toThrow(ValidationException::class);

        expect(Event::query()->where('slug', 'invalid-venue-event')->exists())->toBeFalse();
    });
});

it('enforces required and unique event identity through the domain action', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $action = app(ManageEventAction::class);

        expect(fn () => $action->save(null, ['title' => 'Missing Slug'], $owner))
            ->toThrow(ValidationException::class);

        $action->save(null, ['title' => 'Unique Event', 'slug' => 'unique-event'], $owner);

        expect(fn () => $action->save(null, ['title' => 'Duplicate Event', 'slug' => 'unique-event'], $owner))
            ->toThrow(ValidationException::class);
    });
});

it('persists supported occurrence extension attributes while protecting scope and lifecycle fields', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function (): void {
        $event = FormExtensionEvent::query()->create([
            'title' => 'Parent Event',
            'slug' => 'parent-event',
            'status' => 'draft',
            'visibility' => 'public',
        ]);
        $other = FormExtensionEvent::query()->create([
            'title' => 'Other Event',
            'slug' => 'other-event',
            'status' => 'draft',
            'visibility' => 'public',
        ]);

        $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
            'title' => 'Extension Occurrence',
            'host_note' => 'created by host extension',
            'is_featured' => true,
            'event_id' => $other->id,
            'published_at' => now(),
            'status_reason' => 'forged',
        ]);

        expect($occurrence)->toBeInstanceOf(FormExtensionOccurrence::class)
            ->and($occurrence->host_note)->toBe('created by host extension')
            ->and($occurrence->is_featured)->toBeTrue()
            ->and($occurrence->event_id)->toBe($event->id)
            ->and($occurrence->status->getValue())->toBe(EventOccurrence::SCHEDULED)
            ->and($occurrence->published_at)->toBeNull()
            ->and($occurrence->status_reason)->toBeNull();

        $publishedAt = $occurrence->published_at;

        $updated = app(UpdateEventOccurrenceAction::class)->handle($occurrence, [
            'host_note' => 'updated by host extension',
            'event_id' => $other->id,
            'published_at' => now(),
            'status_reason' => 'forged',
        ])['occurrence'];

        expect($updated->host_note)->toBe('updated by host extension')
            ->and($updated->event_id)->toBe($event->id)
            ->and($updated->published_at)->toBe($publishedAt)
            ->and($updated->status_reason)->toBeNull();
    });
});

it('persists and merges EventTerm metadata extension attributes', function (): void {
    $actor = User::factory()->create();
    Gate::define('manageSharedEventCatalog', fn (User $user): bool => $user->is($actor));

    $taxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $action = app(ManageEventTermAction::class);

    $term = $action->save($taxonomy->id, null, [
        'code' => 'metadata-term',
        'name' => 'Metadata Term',
        'metadata' => ['extension' => ['first' => 'value']],
    ], $actor);

    expect($term->metadata)->toBe(['extension' => ['first' => 'value']]);

    $updated = $action->save($taxonomy->id, $term->id, [
        'metadata' => ['extension' => ['second' => 'value']],
    ], $actor);

    expect($updated->metadata)->toBe(['extension' => ['first' => 'value', 'second' => 'value']]);
});
