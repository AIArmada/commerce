<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventSearchIndexer;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAudience;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Search\EntryPoints\Jobs\BuildEventSearchDocumentJob;
use AIArmada\Events\Features\Search\Models\EventSearchDocument;
use AIArmada\Events\Features\Search\Queries\EloquentEventSearchEngine;
use AIArmada\Events\Features\Taxonomy\Actions\AppendSubmissionClassificationsAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTaxonomyAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Venues\Actions\SyncEventLocationsAction;
use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config()->set('events.owner.enabled', false);
    config()->set('events.owner.include_global', false);
    config()->set('events.sync.build_search_documents', false);
    config()->set('events.sync.classifications_to_facets', true);
    config()->set('events.sync.audiences_to_facets', true);
    config()->set('events.attribute_sync.taxonomy_codes', null);
    config()->set('events.attribute_sync.audience_types', null);
    config()->set('events.search.queue_indexing', false);
});

function auditD34Event(array $attributes = []): Event
{
    return Event::factory()->create(array_merge([
        'title' => 'Audit D34 Event',
        'summary' => 'Audit D34 Summary',
        'description' => 'Audit D34 Description',
    ], $attributes));
}

function auditD34Occurrence(Event $event, array $attributes = []): EventOccurrence
{
    return EventOccurrence::query()->create(array_merge([
        'event_id' => $event->id,
        'title' => 'Audit D34 Occurrence',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
    ], $attributes));
}

function auditD34Session(EventOccurrence $occurrence, array $attributes = []): EventSession
{
    return EventSession::query()->create(array_merge([
        'event_id' => $occurrence->event_id,
        'event_occurrence_id' => $occurrence->id,
        'title' => 'Audit D34 Session',
        'summary' => 'Audit D34 Session Summary',
        'description' => 'Audit D34 Session Description',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'status' => 'scheduled',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'sort_order' => 1,
    ], $attributes));
}

it('reindexes hidden event children when the parent becomes visible again', function (): void {
    config()->set('events.sync.build_search_documents', true);
    $event = auditD34Event();
    $occurrence = auditD34Occurrence($event);
    $session = auditD34Session($occurrence);
    $indexer = app(EventSearchIndexer::class);

    $indexer->index($event);
    $indexer->index($occurrence);
    $indexer->index($session);

    expect(EventSearchDocument::query()->where('event_id', $event->id)->count())->toBe(3);

    $event->update(['visibility' => 'hidden']);

    expect(EventSearchDocument::query()->where('event_id', $event->id)->count())->toBe(0);

    $event->update(['visibility' => 'public']);

    expect(EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->exists())->toBeTrue()
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->exists())->toBeTrue()
        ->and(EventSearchDocument::query()->where('event_session_id', $session->id)->exists())->toBeTrue();
});

it('reindexes hidden occurrence sessions when the occurrence becomes visible again', function (): void {
    config()->set('events.sync.build_search_documents', true);
    $event = auditD34Event();
    $occurrence = auditD34Occurrence($event);
    $session = auditD34Session($occurrence);
    $indexer = app(EventSearchIndexer::class);

    $indexer->index($event);
    $indexer->index($occurrence);
    $indexer->index($session);

    $occurrence->update(['visibility' => 'hidden']);

    expect(EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->exists())->toBeTrue()
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->exists())->toBeFalse()
        ->and(EventSearchDocument::query()->where('event_session_id', $session->id)->exists())->toBeFalse();

    $occurrence->update(['visibility' => 'public']);

    expect(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->exists())->toBeTrue()
        ->and(EventSearchDocument::query()->where('event_session_id', $session->id)->exists())->toBeTrue();
});

it('rolls back venue delete dependents when a venue facility vetoes deletion', function (): void {
    $venue = Venue::factory()->create();
    $type = FacilityType::factory()->create();
    $first = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);
    $second = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);
    $facilities = VenueFacility::query()->where('venue_id', $venue->id)->orderBy('id')->get();
    $vetoed = $facilities->last();

    VenueFacility::deleting(static fn (VenueFacility $facility): ?bool => $facility->is($vetoed) ? false : null);

    expect(fn (): mixed => $venue->delete())->toThrow(RuntimeException::class, 'Venue facility deletion was vetoed.');

    expect($venue->exists)->toBeTrue()
        ->and(Venue::query()->whereKey($venue)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});

it('rolls back venue dependents when the venue deleting listener vetoes deletion', function (): void {
    $venue = Venue::factory()->create();
    $type = FacilityType::factory()->create();
    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    Venue::deleting(static fn (Venue $deleting): ?bool => $deleting->is($venue) ? false : null);

    expect($venue->delete())->toBeFalse()
        ->and(Venue::query()->whereKey($venue)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($facility)->exists())->toBeTrue();
});

it('rolls back facility type delete dependents when a venue facility vetoes deletion', function (): void {
    $type = FacilityType::factory()->create();
    $venue = Venue::factory()->create();
    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    VenueFacility::deleting(static fn (VenueFacility $deleting): ?bool => $deleting->is($facility) ? false : null);

    expect(fn (): mixed => $type->delete())->toThrow(RuntimeException::class, 'Venue facility deletion was vetoed.');

    expect($type->exists)->toBeTrue()
        ->and(FacilityType::query()->whereKey($type)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($facility)->exists())->toBeTrue();
});

it('rolls back facility type dependents when the facility type deleting listener vetoes deletion', function (): void {
    $type = FacilityType::factory()->create();
    $venue = Venue::factory()->create();
    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    FacilityType::deleting(static fn (FacilityType $deleting): ?bool => $deleting->is($type) ? false : null);

    expect($type->delete())->toBeFalse()
        ->and(FacilityType::query()->whereKey($type)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($facility)->exists())->toBeTrue();
});

it('propagates taxonomy and term code renames to classifications and search facets', function (): void {
    config()->set('events.sync.build_search_documents', true);
    $actor = User::factory()->create();
    Gate::define('manageSharedEventCatalog', static fn (User $user): bool => $user->is($actor));
    $taxonomy = EventTaxonomy::factory()->create(['code' => 'topic', 'name' => 'Topic']);
    $term = EventTerm::factory()->create([
        'event_taxonomy_id' => $taxonomy->id,
        'code' => 'ai',
        'name' => 'AI',
    ]);
    $event = auditD34Event();
    $occurrence = auditD34Occurrence($event);
    EventClassification::query()->create([
        'event_id' => $event->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $term->id,
        'taxonomy_code' => 'topic',
        'term_code' => 'ai',
    ]);
    EventClassification::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $term->id,
        'taxonomy_code' => 'topic',
        'term_code' => 'ai',
    ]);
    $indexer = app(EventSearchIndexer::class);
    $indexer->index($event);
    $indexer->index($occurrence);

    expect(EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['topic' => ['ai']])
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['topic' => ['ai']]);

    app(ManageEventTaxonomyAction::class)->save($taxonomy->id, ['code' => 'subject'], $actor);

    expect(EventClassification::query()->withoutOwnerScope()->pluck('taxonomy_code')->unique()->all())->toBe(['subject'])
        ->and(EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['subject' => ['ai']])
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['subject' => ['ai']]);

    app(ManageEventTermAction::class)->save($taxonomy->id, $term->id, ['code' => 'ml'], $actor);

    expect(EventClassification::query()->withoutOwnerScope()->pluck('term_code')->unique()->all())->toBe(['ml'])
        ->and(EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['subject' => ['ml']])
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['subject' => ['ml']]);
});

it('rejects deleting a term subtree that contains a parent cycle', function (): void {
    $taxonomy = EventTaxonomy::factory()->create(['is_hierarchical' => true]);
    $first = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    $second = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    EventTerm::query()->whereKey($first->id)->update(['parent_id' => $second->id]);
    EventTerm::query()->whereKey($second->id)->update(['parent_id' => $first->id]);

    expect(fn (): mixed => $first->delete())->toThrow(RuntimeException::class, 'Cycle detected in event taxonomy hierarchy.');

    expect(EventTerm::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});

it('scopes session audiences and classifications to the session search document only', function (): void {
    config()->set('events.sync.build_search_documents', true);
    $event = auditD34Event();
    $occurrence = auditD34Occurrence($event);
    $session = auditD34Session($occurrence);
    EventAudience::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'audience_type' => 'age_group',
        'value' => 'families',
    ]);
    EventAudience::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'audience_type' => 'age_group',
        'value' => 'adults',
    ]);
    EventClassification::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_taxonomy_id' => (string) Str::uuid(),
        'event_term_id' => (string) Str::uuid(),
        'taxonomy_code' => 'topic',
        'term_code' => 'fiqh',
    ]);
    $sessionClassification = EventClassification::query()->create([
        'event_id' => $event->id,
        'event_occurrence_id' => $occurrence->id,
        'event_session_id' => $session->id,
        'event_taxonomy_id' => (string) Str::uuid(),
        'event_term_id' => (string) Str::uuid(),
        'taxonomy_code' => 'topic',
        'term_code' => 'ai',
    ]);
    $sessionAudience = EventAudience::query()
        ->where('event_session_id', $session->id)
        ->sole();
    $indexer = app(EventSearchIndexer::class);
    $indexer->index($event);
    $indexer->index($occurrence);
    $indexer->index($session);

    $eventDocument = EventSearchDocument::query()->where('event_id', $event->id)->where('document_type', 'event')->firstOrFail();
    $occurrenceDocument = EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail();
    $sessionDocument = EventSearchDocument::query()->where('event_session_id', $session->id)->firstOrFail();

    expect($eventDocument->facets ?? [])->not->toHaveKey('_audiences')
        ->and($eventDocument->facets ?? [])->not->toHaveKey('_classifications')
        ->and($occurrenceDocument->facets['_audiences'] ?? null)->toBe(['age_group' => ['families']])
        ->and($occurrenceDocument->facets['_classifications'] ?? null)->toBe(['topic' => ['fiqh']])
        ->and($sessionDocument->facets['_audiences'] ?? null)->toBe(['age_group' => ['adults']])
        ->and($sessionDocument->facets['_classifications'] ?? null)->toBe(['topic' => ['ai']]);

    $sessionAudience->update(['value' => 'seniors']);
    $sessionClassification->update(['term_code' => 'ml']);

    expect(EventSearchDocument::query()->where('event_session_id', $session->id)->firstOrFail()->facets['_audiences'] ?? null)
        ->toBe(['age_group' => ['seniors']])
        ->and(EventSearchDocument::query()->where('event_session_id', $session->id)->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['topic' => ['ml']])
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail()->facets['_audiences'] ?? null)
        ->toBe(['age_group' => ['families']])
        ->and(EventSearchDocument::query()->where('event_occurrence_id', $occurrence->id)->firstOrFail()->facets['_classifications'] ?? null)
        ->toBe(['topic' => ['fiqh']]);
});

it('uses unique-until-processing for search document jobs', function (): void {
    $job = new BuildEventSearchDocumentJob(
        targetType: Event::class,
        targetId: (string) Str::uuid(),
        ownerType: null,
        ownerId: null,
        ownerIsGlobal: true,
    );

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job)->toBeInstanceOf(ShouldBeUnique::class);
});

it('blocks venue space reparenting when an event location references the space', function (): void {
    config()->set('events.owner.enabled', true);
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();
    $venue = Venue::factory()->create();
    $otherVenue = Venue::factory()->create();
    $space = VenueSpace::factory()->create(['venue_id' => $venue->id]);
    $location = OwnerContext::withOwner($owner, function () use ($venue, $space): EventLocation {
        $event = Event::factory()->create();

        return EventLocation::factory()->create([
            'event_id' => $event->id,
            'venue_id' => $venue->id,
            'venue_space_id' => $space->id,
        ]);
    });

    OwnerContext::withOwner($otherOwner, function () use ($space, $otherVenue): void {
        $space->venue_id = $otherVenue->id;

        expect(fn (): bool => $space->save())->toThrow(InvalidArgumentException::class, 'while facilities are attached');
    });

    expect($space->refresh()->venue_id)->toBe($venue->id)
        ->and(OwnerContext::withOwner($owner, fn (): EventLocation => EventLocation::query()->findOrFail($location->id))->venue_id)->toBe($venue->id);
});

it('populates the venue across all synced spaces and rejects mismatched venue space pairs', function (): void {
    $event = auditD34Event();
    $venue = Venue::factory()->create();
    $otherVenue = Venue::factory()->create();
    $firstSpace = VenueSpace::factory()->create(['venue_id' => $venue->id]);
    $secondSpace = VenueSpace::factory()->create(['venue_id' => $venue->id]);
    $otherSpace = VenueSpace::factory()->create(['venue_id' => $otherVenue->id]);
    $action = app(SyncEventLocationsAction::class);

    $action->sync($event->id, $venue->id, [$firstSpace->id, $secondSpace->id]);

    $locations = EventLocation::query()->where('event_id', $event->id)->orderBy('sort_order')->get();

    expect($locations)->toHaveCount(2)
        ->and($locations->pluck('venue_id')->unique()->all())->toBe([$venue->id])
        ->and($locations->pluck('venue_space_id')->all())->toBe([$firstSpace->id, $secondSpace->id]);

    expect(fn (): mixed => $action->sync($event->id, $venue->id, [$otherSpace->id]))
        ->toThrow(ValidationException::class);

    expect(EventLocation::query()->where('event_id', $event->id)->orderBy('sort_order')->pluck('venue_space_id')->all())
        ->toBe([$firstSpace->id, $secondSpace->id]);
});

it('rejects mismatched venue and space references on event locations', function (): void {
    $event = auditD34Event();
    $venue = Venue::factory()->create();
    $otherVenue = Venue::factory()->create();
    $space = VenueSpace::factory()->create(['venue_id' => $venue->id]);

    $location = EventLocation::factory()->create([
        'event_id' => $event->id,
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
    ]);

    expect(fn (): EventLocation => EventLocation::factory()->create([
        'event_id' => $event->id,
        'venue_id' => $otherVenue->id,
        'venue_space_id' => $space->id,
    ]))->toThrow(ValidationException::class);

    expect(fn (): EventLocation => EventLocation::factory()->create([
        'event_id' => $event->id,
        'venue_id' => null,
        'venue_space_id' => $space->id,
    ]))->toThrow(ValidationException::class);

    $location->venue_id = $otherVenue->id;

    expect(fn (): bool => $location->save())->toThrow(ValidationException::class)
        ->and($location->fresh()->venue_id)->toBe($venue->id);
});

it('derives submission classification codes and ignores forged fields', function (): void {
    $taxonomy = EventTaxonomy::factory()->create(['code' => 'topic']);
    $term = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id, 'code' => 'ai']);
    $event = auditD34Event();
    $otherEvent = auditD34Event();

    DB::transaction(function () use ($event, $otherEvent, $taxonomy, $term): void {
        app(AppendSubmissionClassificationsAction::class)->handle($event, [[
            'event_taxonomy_id' => $taxonomy->id,
            'event_term_id' => $term->id,
            'taxonomy_code' => 'forged-taxonomy',
            'term_code' => 'forged-term',
            'event_id' => $otherEvent->id,
            'event_occurrence_id' => null,
            'event_session_id' => null,
            'is_primary' => true,
            'weight' => 4,
            'sort_order' => 2,
            'metadata' => ['source' => 'submission'],
            'unexpected_field' => 'ignored',
        ]]);
    });

    $classification = EventClassification::query()->where('event_id', $event->id)->sole();

    expect($classification->event_id)->toBe($event->id)
        ->and($classification->event_taxonomy_id)->toBe($taxonomy->id)
        ->and($classification->event_term_id)->toBe($term->id)
        ->and($classification->taxonomy_code)->toBe('topic')
        ->and($classification->term_code)->toBe('ai')
        ->and($classification->is_primary)->toBeTrue()
        ->and($classification->weight)->toBe(4)
        ->and($classification->sort_order)->toBe(2)
        ->and($classification->metadata)->toBe(['source' => 'submission'])
        ->and(EventClassification::query()->where('event_id', $otherEvent->id)->exists())->toBeFalse();
});

it('rejects forged or mismatched submission classification references and oversized lists', function (): void {
    $taxonomy = EventTaxonomy::factory()->create();
    $term = EventTerm::factory()->create(['event_taxonomy_id' => $taxonomy->id]);
    $otherTaxonomy = EventTaxonomy::factory()->create();
    $otherTerm = EventTerm::factory()->create(['event_taxonomy_id' => $otherTaxonomy->id]);
    $event = auditD34Event();
    $action = app(AppendSubmissionClassificationsAction::class);

    foreach ([
        [['event_taxonomy_id' => (string) Str::uuid(), 'event_term_id' => $term->id]],
        [['event_taxonomy_id' => $taxonomy->id, 'event_term_id' => (string) Str::uuid()]],
        [['event_taxonomy_id' => $taxonomy->id, 'event_term_id' => $otherTerm->id]],
        [['taxonomy_code' => 'topic', 'term_code' => 'ai']],
    ] as $classification) {
        expect(fn (): mixed => DB::transaction(fn (): mixed => $action->handle($event, $classification)))
            ->toThrow(InvalidArgumentException::class);
    }

    $tooMany = array_fill(0, 101, [
        'event_taxonomy_id' => $taxonomy->id,
        'event_term_id' => $term->id,
    ]);

    expect(fn (): mixed => DB::transaction(fn (): mixed => $action->handle($event, $tooMany)))
        ->toThrow(InvalidArgumentException::class);

    expect(EventClassification::query()->where('event_id', $event->id)->exists())->toBeFalse();
});

it('rejects nonexistent or malformed facility type references on event facilities', function (): void {
    $event = auditD34Event();
    $type = FacilityType::factory()->create();
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'facility_type_id' => $type->id,
    ]);

    foreach ([(string) Str::uuid(), 'not-a-uuid', null] as $invalid) {
        expect(fn (): EventFacility => EventFacility::factory()->create([
            'event_id' => $event->id,
            'facility_type_id' => $invalid,
        ]))->toThrow(ValidationException::class);
    }

    $facility->facility_type_id = (string) Str::uuid();

    expect(fn (): bool => $facility->save())->toThrow(ValidationException::class)
        ->and($facility->fresh()->facility_type_id)->toBe($type->id);
});

it('maintains trigram gin indexes for event search columns', function (): void {
    $table = (string) config('events.database.tables.events', 'events');
    $rows = DB::select(
        'select indexname, indexdef from pg_indexes where schemaname = current_schema() and tablename = ?',
        [$table],
    );
    $definitions = [];

    foreach ($rows as $row) {
        $definitions[(string) $row->indexname] = mb_strtolower((string) $row->indexdef);
    }

    foreach (['title', 'summary', 'description'] as $column) {
        $index = $table . '_' . $column . '_trgm_idx';

        expect($definitions)->toHaveKey($index)
            ->and($definitions[$index])->toContain('using gin')
            ->and($definitions[$index])->toContain('gin_trgm_ops');
    }

    auditD34Event(['title' => 'Needle Alpha', 'summary' => 'Quiet', 'description' => 'Quiet']);
    auditD34Event(['title' => 'Quiet', 'summary' => 'Needle Beta', 'description' => 'Quiet']);
    auditD34Event(['title' => 'Quiet', 'summary' => 'Quiet', 'description' => 'Needle Gamma']);

    $results = app(EloquentEventSearchEngine::class)->search(['search' => 'needle']);

    expect($results)->toHaveCount(3);
});
