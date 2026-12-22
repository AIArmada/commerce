<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\FacilityAvailability;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventAttribute;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Venues\Actions\SeedFacilityTypesAction;
use AIArmada\Events\Features\Venues\Actions\SyncVenueFacilitiesAction;
use AIArmada\Events\Features\Venues\Models\EventFacility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Events\Features\Venues\Models\Venue;
use AIArmada\Events\Features\Venues\Models\VenueFacility;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function createVenueFacilityType(array $attributes = []): FacilityType
{
    return FacilityType::factory()->create($attributes);
}

function createVenueFacilityCatalog(): array
{
    $venue = Venue::factory()->create();
    $space = VenueSpace::factory()->create(['venue_id' => $venue->id]);
    $type = createVenueFacilityType();

    return [$venue, $space, $type];
}

it('creates venue-wide, space-bound, and standalone template facilities', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $type->id,
        'availability' => FacilityAvailability::Available,
        'visibility' => 'public',
    ]);

    expect($facility->venue_id)->toBe($venue->id)
        ->and($facility->venue_space_id)->toBeNull()
        ->and($facility->availability)->toBe(FacilityAvailability::Available)
        ->and($venue->facilities()->whereKey($facility)->exists())->toBeTrue();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);

    expect($facility->venue_id)->toBe($venue->id)
        ->and($facility->venue_space_id)->toBe($space->id)
        ->and($space->facilities()->whereKey($facility)->exists())->toBeTrue()
        ->and($venue->facilities()->whereKey($facility)->exists())->toBeTrue();

    $template = VenueSpace::factory()->create(['venue_id' => null]);

    $facility = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $template->id,
        'facility_type_id' => $type->id,
    ]);

    expect($facility->venue_id)->toBeNull()
        ->and($facility->venue_space_id)->toBe($template->id)
        ->and($template->facilities()->whereKey($facility)->exists())->toBeTrue();
});

it('rejects a facility with no place', function (): void {
    $type = createVenueFacilityType();

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => null,
        'facility_type_id' => $type->id,
    ]))->toThrow(InvalidArgumentException::class);
});

it('rejects nonexistent place and catalog ids', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();
    $missing = (string) Str::uuid();

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $missing,
        'facility_type_id' => $type->id,
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $missing,
        'facility_type_id' => $type->id,
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $missing,
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_space_id' => $space->id,
        'facility_type_id' => $missing,
    ]))->toThrow(InvalidArgumentException::class);
});

it('rejects a facility when the venue does not match the space', function (): void {
    [$venueA, $spaceA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $type = createVenueFacilityType();
    $template = VenueSpace::factory()->create(['venue_id' => null]);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $template->id,
        'facility_type_id' => $type->id,
    ]))->toThrow(InvalidArgumentException::class);
});

it('rejects mismatched place ids on update', function (): void {
    [$venueA, $spaceA, $type] = createVenueFacilityCatalog();
    [$venueB, $spaceB] = createVenueFacilityCatalog();

    $spaceMismatch = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]);

    expect(function () use ($spaceMismatch, $spaceB): void {
        $spaceMismatch->venue_space_id = $spaceB->id;
        $spaceMismatch->save();
    })->toThrow(InvalidArgumentException::class);

    expect($spaceMismatch->refresh()->venue_space_id)->toBe($spaceA->id);

    $venueMismatch = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]);

    expect(function () use ($venueMismatch, $venueB): void {
        $venueMismatch->venue_id = $venueB->id;
        $venueMismatch->save();
    })->toThrow(InvalidArgumentException::class);

    expect($venueMismatch->refresh()->venue_id)->toBe($venueA->id)
        ->and($venueMismatch->venue_space_id)->toBe($spaceA->id);

    $catalogMismatch = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]);

    expect(function () use ($catalogMismatch): void {
        $catalogMismatch->facility_type_id = (string) Str::uuid();
        $catalogMismatch->save();
    })->toThrow(InvalidArgumentException::class);

    expect($catalogMismatch->refresh()->facility_type_id)->toBe($type->id);
});

it('rejects mismatched place ids on relationship writes', function (): void {
    [$venueA, $spaceA] = createVenueFacilityCatalog();
    [$venueB, $spaceB] = createVenueFacilityCatalog();
    $type = createVenueFacilityType();

    expect(fn (): VenueFacility => $venueA->facilities()->create([
        'venue_space_id' => $spaceB->id,
        'facility_type_id' => $type->id,
        'visibility' => 'public',
    ]))->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueFacility => $spaceA->facilities()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => $type->id,
        'visibility' => 'public',
    ]))->toThrow(InvalidArgumentException::class);
});

it('inherits the venue when creating through a space relation', function (): void {
    [, $space] = createVenueFacilityCatalog();
    $type = createVenueFacilityType();
    $template = VenueSpace::factory()->create(['venue_id' => null]);

    $bound = $space->facilities()->create([
        'facility_type_id' => $type->id,
        'visibility' => 'public',
    ]);
    $templated = $template->facilities()->create([
        'facility_type_id' => $type->id,
        'visibility' => 'public',
    ]);

    expect($bound->venue_space_id)->toBe($space->id)
        ->and($bound->venue_id)->toBe($space->venue_id)
        ->and($templated->venue_space_id)->toBe($template->id)
        ->and($templated->venue_id)->toBeNull();
});

it('casts availability to a typed enum with an available default', function (): void {
    [$venue, , $type] = createVenueFacilityCatalog();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
        'availability' => FacilityAvailability::Unavailable,
    ]);

    expect($facility->availability)->toBe(FacilityAvailability::Unavailable);

    $defaulted = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
        'availability' => null,
    ]);

    expect($defaulted->refresh()->availability)->toBe(FacilityAvailability::Available);

    expect(fn (): VenueFacility => VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
        'availability' => 'bogus',
    ]))->toThrow(ValueError::class);
});

it('seeds the default facility catalog idempotently and preserves customizations', function (): void {
    $first = app(SeedFacilityTypesAction::class)->execute();

    expect($first['created'])->toBe(5)
        ->and(FacilityType::query()->whereIn('code', [
            'parking', 'parking_oku', 'aircond', 'wheelchair_access', 'wudu_area',
        ])->count())->toBe(5);

    $second = app(SeedFacilityTypesAction::class)->execute();

    expect($second['created'])->toBe(0)
        ->and(FacilityType::query()->count())->toBe(5);

    FacilityType::query()->where('code', 'parking')->update(['name' => 'App Parking Name']);

    $custom = createVenueFacilityType(['code' => 'app_custom_room']);

    $result = app(SeedFacilityTypesAction::class)->execute();

    expect($result['created'])->toBe(0)
        ->and(FacilityType::query()->where('code', 'parking')->value('name'))->toBe('App Parking Name')
        ->and(FacilityType::query()->whereKey($custom)->exists())->toBeTrue()
        ->and(FacilityType::query()->count())->toBe(6);
});

it('filters facilities by place, type, and availability', function (): void {
    [$venueA, $spaceA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $parking = createVenueFacilityType(['code' => 'filter_parking']);
    $wudu = createVenueFacilityType(['code' => 'filter_wudu']);

    $venueWide = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => null,
        'facility_type_id' => $parking->id,
        'availability' => FacilityAvailability::Available,
    ]);
    $spaceBound = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $wudu->id,
        'availability' => FacilityAvailability::Unavailable,
    ]);
    $otherVenue = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => $parking->id,
    ]);

    expect(VenueFacility::query()->forVenue($venueA)->pluck('id')->all())
        ->toEqualCanonicalizing([$venueWide->id, $spaceBound->id])
        ->and(VenueFacility::query()->forSpace($spaceA)->pluck('id')->all())->toBe([$spaceBound->id])
        ->and(VenueFacility::query()->forVenue($venueA)->venueWide()->pluck('id')->all())->toBe([$venueWide->id])
        ->and(VenueFacility::query()->forFacilityType($parking)->pluck('id')->all())
        ->toEqualCanonicalizing([$venueWide->id, $otherVenue->id])
        ->and(VenueFacility::query()->whereAvailability(FacilityAvailability::Unavailable)->pluck('id')->all())
        ->toBe([$spaceBound->id])
        ->and(VenueFacility::query()->whereTypeCode('filter_wudu')->pluck('id')->all())
        ->toBe([$spaceBound->id]);
});

it('lists active facility types in catalog order', function (): void {
    createVenueFacilityType(['code' => 'zzz_last', 'sort_order' => 99]);
    createVenueFacilityType(['code' => 'aaa_first', 'sort_order' => 1]);
    createVenueFacilityType(['code' => 'inactive_type', 'sort_order' => 0, 'is_active' => false]);

    expect(FacilityType::query()->active()->ordered()->pluck('code')->all())
        ->toBe(['aaa_first', 'zzz_last']);
});

it('removes only the venue facilities when a venue is deleted', function (): void {
    [$venueA, $spaceA, $type] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $template = VenueSpace::factory()->create(['venue_id' => null]);

    $venueWide = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'facility_type_id' => $type->id,
    ]);
    $spaceBound = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]);
    $otherVenue = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => $type->id,
    ]);
    $templated = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $template->id,
        'facility_type_id' => $type->id,
    ]);

    $venueA->delete();

    expect(VenueFacility::query()->whereKey($venueWide)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($spaceBound)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($otherVenue)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($templated)->exists())->toBeTrue()
        ->and(FacilityType::query()->whereKey($type)->exists())->toBeTrue();
});

it('removes only the space facilities when a space is deleted', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();

    $spaceBound = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);
    $venueWide = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $type->id,
    ]);

    $space->delete();

    expect(VenueFacility::query()->whereKey($spaceBound)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($venueWide)->exists())->toBeTrue()
        ->and(Venue::query()->whereKey($venue)->exists())->toBeTrue();
});

it('blocks type deletion when another owner references it from an event', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();
    [$venue, , $type] = createVenueFacilityCatalog();

    $placeFacility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    $eventFacility = OwnerContext::withOwner($ownerA, function () use ($type): EventFacility {
        $event = Event::factory()->create();

        return EventFacility::factory()->create([
            'event_id' => $event->id,
            'facility_type_id' => $type->id,
        ]);
    });

    expect(fn (): mixed => OwnerContext::withOwner($ownerB, fn (): mixed => $type->delete()))
        ->toThrow(InvalidArgumentException::class, 'is referenced by event facilities');

    expect(FacilityType::query()->whereKey($type)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($placeFacility)->exists())->toBeTrue()
        ->and(OwnerContext::withOwner($ownerA, fn (): bool => EventFacility::query()->whereKey($eventFacility)->exists()))
        ->toBeTrue();
});

it('blocks type deletion from explicit global context when events reference it', function (): void {
    $owner = User::factory()->create();
    [$venue, , $type] = createVenueFacilityCatalog();

    $placeFacility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    $eventFacility = OwnerContext::withOwner($owner, function () use ($type): EventFacility {
        $event = Event::factory()->create();

        return EventFacility::factory()->create([
            'event_id' => $event->id,
            'facility_type_id' => $type->id,
        ]);
    });

    expect(fn (): mixed => OwnerContext::withOwner(null, fn (): mixed => $type->delete()))
        ->toThrow(InvalidArgumentException::class, 'is_active=false');

    expect(FacilityType::query()->whereKey($type)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($placeFacility)->exists())->toBeTrue()
        ->and(OwnerContext::withOwner(null, fn (): bool => EventFacility::query()->withoutOwnerScope()->whereKey($eventFacility)->exists()))
        ->toBeTrue();
});

it('removes only the deleted type place values when no event uses the type', function (): void {
    [$venueA, $spaceA, $typeA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $typeB = createVenueFacilityType();

    $doomedWide = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => null,
        'facility_type_id' => $typeA->id,
    ]);
    $doomedSpace = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $typeA->id,
    ]);
    $doomedOtherVenue = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => $typeA->id,
    ]);
    $keptType = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'facility_type_id' => $typeB->id,
    ]);
    $keptOtherVenue = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => $typeB->id,
    ]);

    $typeA->delete();

    expect(VenueFacility::query()->whereKey($doomedWide)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($doomedSpace)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($doomedOtherVenue)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($keptType)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($keptOtherVenue)->exists())->toBeTrue()
        ->and(FacilityType::query()->whereKey($typeA)->exists())->toBeFalse()
        ->and(FacilityType::query()->whereKey($typeB)->exists())->toBeTrue()
        ->and(Venue::query()->whereKey($venueA)->exists())->toBeTrue()
        ->and(Venue::query()->whereKey($venueB)->exists())->toBeTrue();
});

it('runs facility crud against remapped tables without hardcoded leaks', function (): void {
    $defaults = [
        'venues' => config('events.database.tables.venues'),
        'venue_spaces' => config('events.database.tables.venue_spaces'),
        'facility_types' => config('events.database.tables.facility_types'),
        'venue_facilities' => config('events.database.tables.venue_facilities'),
    ];

    config()->set('events.database.tables.venues', 'remap_venues');
    config()->set('events.database.tables.venue_spaces', 'remap_venue_spaces');
    config()->set('events.database.tables.facility_types', 'remap_facility_types');
    config()->set('events.database.tables.venue_facilities', 'remap_venue_facilities');

    expect((new Venue)->getTable())->toBe('remap_venues')
        ->and((new VenueSpace)->getTable())->toBe('remap_venue_spaces')
        ->and((new FacilityType)->getTable())->toBe('remap_facility_types')
        ->and((new VenueFacility)->getTable())->toBe('remap_venue_facilities');

    $migrations = __DIR__ . '/../../../packages/events/database/migrations';

    foreach ([
        '2002_11_01_000004_create_event_venues_table.php',
        '2002_11_01_000005_create_event_venue_spaces_table.php',
        '2002_11_01_000008_create_event_facility_types_table.php',
        '2002_11_01_000009_create_event_venue_facilities_table.php',
    ] as $file) {
        $migration = require $migrations . '/' . $file;
        $migration->up();
    }

    [$venue, $space, $type] = createVenueFacilityCatalog();

    $wide = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $type->id,
        'quantity' => 400,
    ]);
    $bound = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);

    $wide->update(['quantity' => 450]);

    expect($wide->refresh()->quantity)->toBe(450)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->pluck('id')->all())->toBe([$wide->id])
        ->and(VenueFacility::query()->forSpace($space)->pluck('id')->all())->toBe([$bound->id]);

    $space->delete();

    expect(VenueFacility::query()->whereKey($bound)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($wide)->exists())->toBeTrue();

    $venue->delete();

    expect(VenueFacility::query()->count())->toBe(0)
        ->and(FacilityType::query()->whereKey($type)->exists())->toBeTrue();

    expect(DB::table($defaults['venues'])->count())->toBe(0)
        ->and(DB::table($defaults['venue_spaces'])->count())->toBe(0)
        ->and(DB::table($defaults['facility_types'])->count())->toBe(0)
        ->and(DB::table($defaults['venue_facilities'])->count())->toBe(0);
});

it('keeps place facilities separate from event attributes and event facilities', function (): void {
    $owner = User::factory()->create();
    [$venue, , $type] = createVenueFacilityCatalog();

    $placeFacility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
    ]);

    $eventType = createVenueFacilityType();

    [$attribute, $eventFacility] = OwnerContext::withOwner($owner, function () use ($eventType): array {
        $event = Event::factory()->create();

        return [
            EventAttribute::factory()->create(['event_id' => $event->id]),
            EventFacility::factory()->create([
                'event_id' => $event->id,
                'facility_type_id' => $eventType->id,
            ]),
        ];
    });

    app(SeedFacilityTypesAction::class)->execute();

    expect(VenueFacility::query()->count())->toBe(1)
        ->and(EventAttribute::query()->withoutOwnerScope()->count())->toBe(1)
        ->and($placeFacility->facility_type_id)->not->toBe($eventFacility->facility_type_id)
        ->and($attribute->attribute_key)->not->toStartWith('parking');
});

it('shares the place catalog across owner contexts', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [$venue, $space, $type] = OwnerContext::withOwner(null, function (): array {
        $venue = Venue::factory()->create();
        $space = VenueSpace::factory()->create(['venue_id' => $venue->id]);
        $type = createVenueFacilityType();

        VenueFacility::factory()->create([
            'venue_id' => $venue->id,
            'venue_space_id' => $space->id,
            'facility_type_id' => $type->id,
        ]);

        app(SeedFacilityTypesAction::class)->execute();

        return [$venue, $space, $type];
    });

    foreach ([$ownerA, $ownerB] as $owner) {
        OwnerContext::withOwner($owner, function () use ($venue, $space, $type): void {
            expect(Venue::query()->whereKey($venue)->exists())->toBeTrue()
                ->and(VenueSpace::query()->whereKey($space)->exists())->toBeTrue()
                ->and(FacilityType::query()->whereKey($type)->exists())->toBeTrue()
                ->and(FacilityType::query()->where('code', 'wudu_area')->exists())->toBeTrue()
                ->and(VenueFacility::query()->forVenue($venue)->count())->toBe(1);
        });
    }
});

it('retains quantity, capacity, and fee fields on place facilities', function (): void {
    $space = VenueSpace::factory()->create(['venue_id' => null, 'capacity' => 120]);
    [$venue] = createVenueFacilityCatalog();
    $type = createVenueFacilityType();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'facility_type_id' => $type->id,
        'quantity' => 4,
        'capacity' => 200,
        'is_free' => false,
        'fee_amount' => 1500,
        'currency' => 'MYR',
    ]);

    expect($space->refresh()->capacity)->toBe(120)
        ->and($facility->refresh()->quantity)->toBe(4)
        ->and($facility->capacity)->toBe(200)
        ->and($facility->is_free)->toBeFalse()
        ->and($facility->fee_amount)->toBe(1500)
        ->and($facility->currency)->toBe('MYR');
});

it('syncs venue-wide facilities from catalog codes', function (): void {
    app(SeedFacilityTypesAction::class)->execute();
    $venue = Venue::factory()->create();

    $synced = app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => 'parking', 'availability' => FacilityAvailability::Available],
        ['code' => 'wudu_area', 'availability' => 'available'],
    ]);

    expect($synced)->toBe(2)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(2);

    app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => 'parking'],
    ]);

    expect(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(1)
        ->and(VenueFacility::query()->forVenue($venue)->whereTypeCode('parking')->exists())->toBeTrue();
});

it('rejects venue space reparenting while facilities are attached', function (): void {
    [$venueA, $spaceA, $type] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $template = VenueSpace::factory()->create(['venue_id' => null]);

    $bound = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $type->id,
    ]);
    $templated = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $template->id,
        'facility_type_id' => $type->id,
    ]);

    expect(function () use ($spaceA, $venueB): void {
        $spaceA->venue_id = $venueB->id;
        $spaceA->save();
    })->toThrow(InvalidArgumentException::class, 'while facilities are attached');

    $spaceA->refresh();

    expect(function () use ($spaceA): void {
        $spaceA->venue_id = null;
        $spaceA->save();
    })->toThrow(InvalidArgumentException::class, 'while facilities are attached');

    expect(function () use ($template, $venueB): void {
        $template->venue_id = $venueB->id;
        $template->save();
    })->toThrow(InvalidArgumentException::class, 'while facilities are attached');

    expect($spaceA->refresh()->venue_id)->toBe($venueA->id)
        ->and($template->refresh()->venue_id)->toBeNull()
        ->and($bound->refresh()->venue_id)->toBe($venueA->id)
        ->and($bound->venue_space_id)->toBe($spaceA->id)
        ->and($templated->refresh()->venue_id)->toBeNull();
});

it('allows venue space reparenting when no facilities are attached', function (): void {
    [$venueA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();

    $space = VenueSpace::factory()->create(['venue_id' => $venueA->id]);
    $space->venue_id = $venueB->id;
    $space->save();

    expect($space->refresh()->venue_id)->toBe($venueB->id);

    $space->venue_id = null;
    $space->save();

    expect($space->refresh()->venue_id)->toBeNull();

    $template = VenueSpace::factory()->create(['venue_id' => null]);
    $template->venue_id = $venueA->id;
    $template->save();

    expect($template->refresh()->venue_id)->toBe($venueA->id);
});

it('rejects venue spaces with unknown or malformed venue ids', function (): void {
    $missing = (string) Str::uuid();

    expect(fn (): VenueSpace => VenueSpace::factory()->create(['venue_id' => $missing]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueSpace => VenueSpace::factory()->create(['venue_id' => '']))
        ->toThrow(InvalidArgumentException::class);

    expect(fn (): VenueSpace => VenueSpace::factory()->create(['venue_id' => 123]))
        ->toThrow(InvalidArgumentException::class);

    [$venue] = createVenueFacilityCatalog();
    $space = VenueSpace::factory()->create(['venue_id' => $venue->id]);

    expect(function () use ($space, $missing): void {
        $space->venue_id = $missing;
        $space->save();
    })->toThrow(InvalidArgumentException::class);

    expect($space->refresh()->venue_id)->toBe($venue->id);
});

it('rejects malformed place ids instead of silently nulling them', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();

    foreach ([123, '', 0, false] as $bad) {
        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $venue->id,
            'venue_space_id' => $bad,
            'facility_type_id' => $type->id,
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $bad,
            'venue_space_id' => $space->id,
            'facility_type_id' => $type->id,
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $bad,
            'facility_type_id' => $type->id,
        ]))->toThrow(InvalidArgumentException::class);
    }

    expect(VenueFacility::query()->count())->toBe(0);
});

it('rejects malformed place ids on update', function (): void {
    [$venue, , $type] = createVenueFacilityCatalog();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $type->id,
    ]);

    foreach ([123, ''] as $bad) {
        $attempt = VenueFacility::query()->whereKey($facility)->firstOrFail();
        $attempt->venue_space_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);
    }

    foreach ([123, ''] as $bad) {
        $attempt = VenueFacility::query()->whereKey($facility)->firstOrFail();
        $attempt->venue_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);
    }

    expect($facility->refresh()->venue_id)->toBe($venue->id)
        ->and($facility->venue_space_id)->toBeNull();
});

it('derives the venue from a bound space when venue id is omitted or null', function (): void {
    [, $space, $type] = createVenueFacilityCatalog();
    $template = VenueSpace::factory()->create(['venue_id' => null]);

    $omitted = VenueFacility::factory()->create([
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);

    $explicitNull = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);

    $templated = VenueFacility::factory()->create([
        'venue_space_id' => $template->id,
        'facility_type_id' => $type->id,
    ]);

    expect($omitted->refresh()->venue_id)->toBe($space->venue_id)
        ->and($explicitNull->refresh()->venue_id)->toBe($space->venue_id)
        ->and($templated->refresh()->venue_id)->toBeNull();
});

it('updates reads and deletes every facility shape while retaining the rest', function (): void {
    [$venueA, $spaceA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();
    $template = VenueSpace::factory()->create(['venue_id' => null]);
    $parking = createVenueFacilityType(['code' => 'crud_parking']);
    $wudu = createVenueFacilityType(['code' => 'crud_wudu']);

    $wide = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => null,
        'facility_type_id' => $parking->id,
        'quantity' => 400,
    ]);
    $bound = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => $wudu->id,
    ]);
    $templated = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $template->id,
        'facility_type_id' => $parking->id,
    ]);
    $other = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'venue_space_id' => null,
        'facility_type_id' => $wudu->id,
    ]);

    $wide->update(['quantity' => 450, 'notes' => 'Level B2']);
    $bound->update(['availability' => FacilityAvailability::Unavailable]);
    $templated->update(['capacity' => 60]);

    expect($wide->refresh()->quantity)->toBe(450)
        ->and($wide->notes)->toBe('Level B2')
        ->and($bound->refresh()->availability)->toBe(FacilityAvailability::Unavailable)
        ->and($templated->refresh()->capacity)->toBe(60)
        ->and(VenueFacility::query()->forVenue($venueA)->count())->toBe(2)
        ->and(VenueFacility::query()->forSpace($template)->count())->toBe(1)
        ->and(VenueFacility::query()->forVenue($venueB)->count())->toBe(1);

    $bound->delete();

    expect(VenueFacility::query()->whereKey($bound)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($wide)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($templated)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($other)->exists())->toBeTrue()
        ->and(FacilityType::query()->whereKey($parking)->exists())->toBeTrue()
        ->and(FacilityType::query()->whereKey($wudu)->exists())->toBeTrue();

    $wide->delete();
    $templated->delete();

    expect(VenueFacility::query()->whereKey($wide)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($templated)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($other)->exists())->toBeTrue()
        ->and(Venue::query()->whereKey($venueA)->exists())->toBeTrue()
        ->and(Venue::query()->whereKey($venueB)->exists())->toBeTrue()
        ->and(VenueSpace::query()->whereKey($template)->exists())->toBeTrue()
        ->and(FacilityType::query()->whereKey($parking)->exists())->toBeTrue();
});

it('supports catalog create read update retire and delete', function (): void {
    $type = FacilityType::factory()->create(['code' => 'catalog_room', 'name' => 'Catalog Room']);

    expect(FacilityType::query()->where('code', 'catalog_room')->firstOrFail()->id)->toBe($type->id);

    $type->update(['name' => 'Renamed Room', 'sort_order' => 7]);

    expect($type->refresh()->name)->toBe('Renamed Room')
        ->and($type->sort_order)->toBe(7);

    $type->update(['is_active' => false]);

    expect($type->refresh()->is_active)->toBeFalse()
        ->and(FacilityType::query()->active()->whereKey($type)->exists())->toBeFalse();

    $type->delete();

    expect(FacilityType::query()->whereKey($type)->exists())->toBeFalse();
});

it('rejects syncing facilities for unsaved or deleted venues', function (): void {
    app(SeedFacilityTypesAction::class)->execute();

    $unsaved = new Venue(['name' => 'Ghost', 'status' => 'active', 'visibility' => 'public']);

    expect(fn (): int => app(SyncVenueFacilitiesAction::class)->handle($unsaved, []))
        ->toThrow(InvalidArgumentException::class, 'persisted venue');

    $deleted = Venue::factory()->create();
    $deleted->delete();

    expect(fn (): int => app(SyncVenueFacilitiesAction::class)->handle($deleted, []))
        ->toThrow(InvalidArgumentException::class, 'persisted venue');

    expect(fn (): int => app(SyncVenueFacilitiesAction::class)->handle($deleted, [['code' => 'parking']]))
        ->toThrow(InvalidArgumentException::class, 'persisted venue');
});

it('removes only venue-wide rows when syncing an empty list', function (): void {
    app(SeedFacilityTypesAction::class)->execute();
    [$venueA, $spaceA] = createVenueFacilityCatalog();
    [$venueB] = createVenueFacilityCatalog();

    app(SyncVenueFacilitiesAction::class)->handle($venueA, [['code' => 'parking']]);

    $spaceRow = VenueFacility::factory()->create([
        'venue_id' => $venueA->id,
        'venue_space_id' => $spaceA->id,
        'facility_type_id' => FacilityType::query()->where('code', 'wudu_area')->firstOrFail()->id,
    ]);
    $otherVenueRow = VenueFacility::factory()->create([
        'venue_id' => $venueB->id,
        'facility_type_id' => FacilityType::query()->where('code', 'parking')->firstOrFail()->id,
    ]);

    $synced = app(SyncVenueFacilitiesAction::class)->handle($venueA, []);

    expect($synced)->toBe(0)
        ->and(VenueFacility::query()->forVenue($venueA)->venueWide()->count())->toBe(0)
        ->and(VenueFacility::query()->whereKey($spaceRow)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($otherVenueRow)->exists())->toBeTrue();
});

it('does not partially replace venue facilities when sync input is invalid', function (): void {
    app(SeedFacilityTypesAction::class)->execute();
    $venue = Venue::factory()->create();

    app(SyncVenueFacilitiesAction::class)->handle($venue, [['code' => 'parking']]);

    expect(fn (): int => app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => 'parking'],
        ['code' => 'nope_missing'],
    ]))->toThrow(InvalidArgumentException::class);

    expect(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(1);

    expect(fn (): int => app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => 'wudu_area', 'availability' => 'bogus'],
    ]))->toThrow(ValueError::class);

    expect(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(1)
        ->and(VenueFacility::query()->forVenue($venue)->whereTypeCode('parking')->exists())->toBeTrue()
        ->and(VenueFacility::query()->forVenue($venue)->whereTypeCode('wudu_area')->exists())->toBeFalse();
});

it('rejects non-UUID string place and catalog ids on create', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();

    foreach (['bad-id', '123'] as $bad) {
        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $bad,
            'facility_type_id' => $type->id,
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $venue->id,
            'venue_space_id' => $bad,
            'facility_type_id' => $type->id,
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn (): VenueFacility => VenueFacility::factory()->create([
            'venue_id' => $venue->id,
            'venue_space_id' => $space->id,
            'facility_type_id' => $bad,
        ]))->toThrow(InvalidArgumentException::class);

        expect(fn (): VenueSpace => VenueSpace::factory()->create(['venue_id' => $bad]))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(VenueFacility::query()->count())->toBe(0)
        ->and(VenueSpace::query()->count())->toBe(1);
});

it('rejects non-UUID string ids on update and preserves persisted values', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();

    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);

    foreach (['bad-id', '123'] as $bad) {
        $attempt = VenueFacility::query()->whereKey($facility)->firstOrFail();
        $attempt->venue_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);

        $attempt = VenueFacility::query()->whereKey($facility)->firstOrFail();
        $attempt->venue_space_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);

        $attempt = VenueFacility::query()->whereKey($facility)->firstOrFail();
        $attempt->facility_type_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);
    }

    expect($facility->refresh()->venue_id)->toBe($venue->id)
        ->and($facility->venue_space_id)->toBe($space->id)
        ->and($facility->facility_type_id)->toBe($type->id);

    $ownedSpace = VenueSpace::factory()->create(['venue_id' => $venue->id]);

    foreach (['bad-id', '123'] as $bad) {
        $attempt = VenueSpace::query()->whereKey($ownedSpace)->firstOrFail();
        $attempt->venue_id = $bad;

        expect(fn (): mixed => $attempt->save())->toThrow(InvalidArgumentException::class);
    }

    expect($ownedSpace->refresh()->venue_id)->toBe($venue->id);
});

it('rejects idless models and malformed UUIDs in facility filters', function (): void {
    [$venue] = createVenueFacilityCatalog();
    $template = VenueSpace::factory()->create(['venue_id' => null]);
    $parking = createVenueFacilityType(['code' => 'scope_parking']);
    $wudu = createVenueFacilityType(['code' => 'scope_wudu']);

    $wide = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $parking->id,
    ]);
    $templated = VenueFacility::factory()->create([
        'venue_id' => null,
        'venue_space_id' => $template->id,
        'facility_type_id' => $wudu->id,
    ]);

    expect(fn (): mixed => VenueFacility::query()->forVenue(new Venue)->get())
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): mixed => VenueFacility::query()->forSpace(new VenueSpace)->get())
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): mixed => VenueFacility::query()->forFacilityType(new FacilityType)->get())
        ->toThrow(InvalidArgumentException::class);

    foreach (['bad-id', '123', ''] as $bad) {
        expect(fn (): mixed => VenueFacility::query()->forVenue($bad)->get())
            ->toThrow(InvalidArgumentException::class);
        expect(fn (): mixed => VenueFacility::query()->forSpace($bad)->get())
            ->toThrow(InvalidArgumentException::class);
        expect(fn (): mixed => VenueFacility::query()->forFacilityType($bad)->get())
            ->toThrow(InvalidArgumentException::class);
    }

    expect(fn (): mixed => VenueFacility::query()->forVenue(new Venue(['id' => 'bad-id']))->get())
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): mixed => VenueFacility::query()->forSpace(new VenueSpace(['id' => 'bad-id']))->get())
        ->toThrow(InvalidArgumentException::class);
    expect(fn (): mixed => VenueFacility::query()->forFacilityType(new FacilityType(['id' => 'bad-id']))->get())
        ->toThrow(InvalidArgumentException::class);

    expect(VenueFacility::query()->forVenue($venue->id)->pluck('id')->all())->toBe([$wide->id])
        ->and(VenueFacility::query()->forSpace($template->id)->pluck('id')->all())->toBe([$templated->id])
        ->and(VenueFacility::query()->forFacilityType($parking->id)->pluck('id')->all())->toBe([$wide->id]);

    $missing = (string) Str::uuid();

    expect(VenueFacility::query()->forVenue($missing)->count())->toBe(0)
        ->and(VenueFacility::query()->forSpace($missing)->count())->toBe(0)
        ->and(VenueFacility::query()->forFacilityType($missing)->count())->toBe(0);
});

it('replaces values on an existing venue facility without changing its identity', function (): void {
    [$venue, , $type] = createVenueFacilityCatalog();
    $sync = app(SyncVenueFacilitiesAction::class);
    $sync->handle($venue, [['code' => $type->code, 'availability' => FacilityAvailability::Available]]);
    $row = VenueFacility::query()->where('venue_id', $venue->id)->sole();
    $sync->handle($venue, [['code' => $type->code, 'availability' => FacilityAvailability::Unavailable, 'visibility' => 'private']]);

    expect($row->fresh())
        ->availability->toBe(FacilityAvailability::Unavailable)
        ->visibility->toBe('private')
        ->and(VenueFacility::query()->where('venue_id', $venue->id)->count())->toBe(1);
});

it('rejects space deletion before cascading facilities when an event location references it', function (): void {
    [$venue, $space, $type] = createVenueFacilityCatalog();
    $facility = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $type->id,
    ]);
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $location = OwnerContext::withOwner($ownerA, function () use ($venue, $space): EventLocation {
        $event = Event::factory()->create();

        return EventLocation::factory()->create([
            'event_id' => $event->id,
            'venue_id' => $venue->id,
            'venue_space_id' => $space->id,
        ]);
    });

    expect(fn (): mixed => OwnerContext::withOwner($ownerB, fn (): mixed => $space->delete()))
        ->toThrow(ValidationException::class);

    expect(VenueSpace::query()->whereKey($space)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($facility)->exists())->toBeTrue()
        ->and(OwnerContext::withOwner($ownerA, fn (): bool => EventLocation::query()->whereKey($location)->exists()))->toBeTrue();

    OwnerContext::withOwner($ownerA, fn (): mixed => $location->delete());

    expect($space->delete())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($facility)->exists())->toBeFalse();
});

it('deletes event locations and their facilities atomically with native model events', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $level = $location->getConnection()->transactionLevel();
    $observed = false;
    EventLocation::deleted(static function (EventLocation $deleted) use ($location, $level, &$observed): void {
        if ($deleted->is($location)) {
            $observed = true;
            expect($deleted->getConnection()->transactionLevel())->toBeGreaterThan($level);
        }
    });

    expect($location->delete())->toBeTrue()
        ->and($observed)->toBeTrue()
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeFalse()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeFalse()
        ->and(Event::query()->whereKey($event)->exists())->toBeTrue();
});

it('rolls back the event location cascade when a parent deleting listener vetoes deletion', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $facilityDeletes = 0;
    EventFacility::deleted(static function () use (&$facilityDeletes): void {
        $facilityDeletes++;
    });
    EventLocation::deleting(static fn (EventLocation $deleting): ?bool => $deleting->is($location) && $deleting->facilities()->exists() ? false : null);

    expect($location->delete())->toBeFalse()
        ->and($facilityDeletes)->toBe(0)
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeTrue();
});

it('rolls back the entire event location cascade when a later facility deletion is vetoed', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $attributes = [
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ];
    $first = EventFacility::factory()->create($attributes);
    $second = EventFacility::factory()->create(array_replace($attributes, ['facility_type_id' => createVenueFacilityType()->id]));
    $facilities = $location->facilities()->orderBy('id')->get();
    $vetoed = $facilities->last();
    $deletedFacilities = [];
    $locationDeletes = 0;
    EventFacility::deleted(static function (EventFacility $deleted) use (&$deletedFacilities): void {
        $deletedFacilities[] = $deleted->id;
    });
    EventFacility::deleting(static fn (EventFacility $deleting): ?bool => $deleting->is($vetoed) ? false : null);
    EventLocation::deleted(static function () use (&$locationDeletes): void {
        $locationDeletes++;
    });

    expect(fn (): mixed => $location->delete())->toThrow(RuntimeException::class, 'Event location facility deletion was vetoed.');
    expect($location->exists)->toBeTrue()
        ->and($deletedFacilities)->toBe([$facilities->first()->id])
        ->and($locationDeletes)->toBe(0)
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($first)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($second)->exists())->toBeTrue();
});

it('cascades a quiet event location deletion without dispatching native deletion events', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $deletions = 0;
    EventLocation::deleted(static function () use (&$deletions): void {
        $deletions++;
    });
    EventFacility::deleted(static function () use (&$deletions): void {
        $deletions++;
    });

    expect($location->deleteQuietly())->toBeTrue()
        ->and($deletions)->toBe(0)
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeFalse()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeFalse();
});

it('rolls back event location and facility deletion when a deleted observer fails', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $fail = true;
    EventLocation::deleted(static function (EventLocation $deleted) use ($location, &$fail): void {
        if ($deleted->is($location) && $fail) {
            throw new RuntimeException('Location observer failed.');
        }
    });

    expect(fn (): mixed => $location->delete())->toThrow(RuntimeException::class, 'Location observer failed.');
    expect($location->exists)->toBeTrue()
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeTrue();

    $fail = false;

    expect($location->delete())->toBeTrue()
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeFalse()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeFalse();
});

it('does not dispatch a second location deletion for a stale instance', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $stale = EventLocation::query()->whereKey($location)->sole();
    $deletions = 0;
    EventLocation::deleted(static function () use (&$deletions): void {
        $deletions++;
    });

    expect($location->delete())->toBeTrue()
        ->and($stale->delete())->toBeFalse()
        ->and($deletions)->toBe(1);
});

it('does not dispatch a second facility deletion after its location cascade', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $stale = EventFacility::query()->whereKey($facility)->sole();
    $deletions = 0;
    EventFacility::deleted(static function (EventFacility $deleted) use ($facility, &$deletions): void {
        if ($deleted->is($facility)) {
            $deletions++;
        }
    });

    expect($location->delete())->toBeTrue()
        ->and($stale->delete())->toBeFalse()
        ->and($deletions)->toBe(1);
});

it('rejects a facility deleting listener changing its locked identity', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $otherLocation = EventLocation::factory()->create(['event_id' => $event->id]);
    $type = createVenueFacilityType();
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => $type->id,
    ]);
    $other = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $otherLocation->id,
        'facility_type_id' => $type->id,
    ]);
    EventFacility::deleting(static function (EventFacility $deleting) use ($facility, $other): void {
        if ($deleting->is($facility)) {
            $deleting->id = $other->id;
        }
    });

    expect(fn (): mixed => $location->delete())->toThrow(AuthorizationException::class)
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($other)->exists())->toBeTrue();
});

it('rejects a changed location primary key before deleting dependents', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $other = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $other->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $id = $location->id;
    $location->id = $other->id;

    expect(fn (): mixed => $location->delete())->toThrow(AuthorizationException::class)
        ->and(EventLocation::query()->whereKey($id)->exists())->toBeTrue()
        ->and(EventLocation::query()->whereKey($other)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($facility)->exists())->toBeTrue();
});

it('preserves event scope when location deletion is vetoed', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    EventLocation::deleting(static fn (EventLocation $deleting): ?bool => $deleting->is($location) ? false : null);

    expect(fn (): mixed => $event->delete())->toThrow(RuntimeException::class, 'Event venue dependent deletion was vetoed.')
        ->and(Event::query()->whereKey($event)->exists())->toBeTrue()
        ->and(EventLocation::query()->whereKey($location)->exists())->toBeTrue();
});

it('rejects facility references to missing locations and locations of another event', function (): void {
    $event = Event::factory()->create();
    $otherEvent = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $type = createVenueFacilityType();

    foreach ([$location->id, (string) Str::uuid()] as $locationId) {
        expect(fn (): EventFacility => EventFacility::factory()->create([
            'event_id' => $otherEvent->id,
            'event_location_id' => $locationId,
            'facility_type_id' => $type->id,
        ]))->toThrow(ValidationException::class);
    }

    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => $type->id,
    ]);

    $facility->event_location_id = (string) Str::uuid();

    expect(fn (): bool => $facility->saveQuietly())->toThrow(ValidationException::class)
        ->and($facility->fresh()->event_location_id)->toBe($location->id);
});

it('rejects quiet cross-owner location deletion', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $location = OwnerContext::withOwner($owner, function (): EventLocation {
        $event = Event::factory()->create();

        return EventLocation::factory()->create(['event_id' => $event->id]);
    });

    expect(fn (): mixed => OwnerContext::withOwner($other, fn (): mixed => $location->deleteQuietly()))
        ->toThrow(AuthorizationException::class)
        ->and(OwnerContext::withOwner($owner, fn (): bool => EventLocation::query()->whereKey($location)->exists()))->toBeTrue();
});

it('uses persisted location scope for native deletion observers', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id, 'label' => 'old']);
    $current = EventLocation::query()->whereKey($location)->sole();
    $current->update(['label' => 'persisted']);
    $observed = null;
    EventLocation::deleted(static function (EventLocation $deleted) use (&$observed): void {
        $observed = $deleted->label;
    });

    expect($location->delete())->toBeTrue()
        ->and($observed)->toBe('persisted');
});

it('rejects location event reassignment through native and quiet saves', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);

    foreach ([false, true] as $quiet) {
        $location->event_id = $other->id;

        expect(fn (): bool => $quiet ? $location->saveQuietly() : $location->save())
            ->toThrow(AuthorizationException::class)
            ->and($location->fresh()->event_id)->toBe($event->id)
            ->and($facility->fresh()->event_location_id)->toBe($location->id);
    }
});

it('rejects stale scope writes and unavailable occurrence destinations', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $first = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $second = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $foreign = EventOccurrence::factory()->create(['event_id' => $other->id]);
    $location = EventLocation::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $first->id]);
    $stale = EventLocation::query()->findOrFail($location->id);

    expect($location->update(['event_occurrence_id' => $second->id]))->toBeTrue();

    $stale->label = 'stale';
    expect(fn (): bool => $stale->saveQuietly())->toThrow(AuthorizationException::class);

    foreach ([$foreign->id, (string) Str::uuid()] as $id) {
        $location->event_occurrence_id = $id;
        expect(fn (): bool => $location->save())->toThrow(ValidationException::class);
    }

    expect($location->fresh()->event_occurrence_id)->toBe($second->id);
});

it('retains a location and its facilities when its previous occurrence is deleted', function (): void {
    $event = Event::factory()->create();
    $previous = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $current = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $location = EventLocation::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $previous->id]);
    $facility = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);

    expect($location->update(['event_occurrence_id' => $current->id]))->toBeTrue()
        ->and($previous->delete())->toBeTrue()
        ->and($location->fresh()->event_occurrence_id)->toBe($current->id)
        ->and($facility->fresh()->event_location_id)->toBe($location->id);
});

it('rejects invalid and stale facility scope references including quiet saves', function (): void {
    $event = Event::factory()->create();
    $other = Event::factory()->create();
    $first = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $second = EventOccurrence::factory()->create(['event_id' => $event->id]);
    $foreign = EventOccurrence::factory()->create(['event_id' => $other->id]);
    $session = EventSession::factory()->create(['event_id' => $event->id, 'event_occurrence_id' => $second->id]);
    $attributes = ['event_id' => $event->id, 'facility_type_id' => createVenueFacilityType()->id];
    $facility = EventFacility::factory()->create(array_replace($attributes, ['event_occurrence_id' => $first->id]));
    $stale = EventFacility::query()->whereKey($facility)->sole();

    expect($facility->update(['event_occurrence_id' => $second->id, 'event_session_id' => $session->id]))->toBeTrue();

    $stale->notes = 'stale';
    expect(fn (): bool => $stale->saveQuietly())->toThrow(AuthorizationException::class);

    foreach ([
        ['event_occurrence_id' => $foreign->id],
        ['event_occurrence_id' => (string) Str::uuid()],
        ['event_occurrence_id' => $first->id, 'event_session_id' => $session->id],
        ['event_session_id' => (string) Str::uuid()],
    ] as $invalid) {
        expect(fn (): EventFacility => EventFacility::factory()->create(array_replace($attributes, $invalid)))->toThrow(ValidationException::class);
        expect(fn (): bool => (new EventFacility(array_replace($attributes, $invalid)))->saveQuietly())->toThrow(ValidationException::class);
    }

    expect($facility->fresh()->event_occurrence_id)->toBe($second->id)
        ->and($facility->fresh()->event_session_id)->toBe($session->id);
});

it('rolls back location deletion when a deleting listener changes the locked identity', function (): void {
    $event = Event::factory()->create();
    $location = EventLocation::factory()->create(['event_id' => $event->id]);
    $other = EventLocation::factory()->create(['event_id' => $event->id]);
    $first = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $location->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $second = EventFacility::factory()->create([
        'event_id' => $event->id,
        'event_location_id' => $other->id,
        'facility_type_id' => createVenueFacilityType()->id,
    ]);
    $originalId = $location->id;
    EventLocation::deleting(static function (EventLocation $deleting) use ($originalId, $other): void {
        if ($deleting->id === $originalId) {
            $deleting->id = $other->id;
        }
    });

    expect(fn (): mixed => $location->delete())->toThrow(AuthorizationException::class)
        ->and(EventLocation::query()->whereKey($originalId)->exists())->toBeTrue()
        ->and(EventLocation::query()->whereKey($other)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($first)->exists())->toBeTrue()
        ->and(EventFacility::query()->whereKey($second)->exists())->toBeTrue();
});

it('handles duplicate facility inputs with last update wins and preserves sync count', function (): void {
    [$venue, , $type] = createVenueFacilityCatalog();

    $synced = app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => $type->code, 'availability' => FacilityAvailability::Available, 'visibility' => 'public'],
        ['code' => $type->code, 'availability' => FacilityAvailability::Unavailable, 'visibility' => 'private'],
    ]);

    expect($synced)->toBe(2)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(1)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->sole())
        ->availability->toBe(FacilityAvailability::Unavailable)
        ->visibility->toBe('private');
});

it('removes all duplicate venue-wide rows for obsolete types while isolating space rows', function (): void {
    [$venue, $space, $keptType] = createVenueFacilityCatalog();
    $obsoleteType = createVenueFacilityType(['code' => 'obsolete_dup_type']);

    $firstObsolete = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $obsoleteType->id,
    ]);
    $secondObsolete = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $obsoleteType->id,
    ]);
    $spaceObsolete = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $obsoleteType->id,
    ]);
    $spaceKept = VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => $space->id,
        'facility_type_id' => $keptType->id,
        'availability' => FacilityAvailability::Unavailable,
    ]);

    $synced = app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => $keptType->code, 'availability' => FacilityAvailability::Available],
    ]);

    expect($synced)->toBe(1)
        ->and(VenueFacility::query()->whereKey($firstObsolete)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($secondObsolete)->exists())->toBeFalse()
        ->and(VenueFacility::query()->whereKey($spaceObsolete)->exists())->toBeTrue()
        ->and(VenueFacility::query()->whereKey($spaceKept)->sole()->availability)->toBe(FacilityAvailability::Unavailable)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(1);
});

it('selects venue_facilities only once during sync including duplicates and removals', function (): void {
    [$venue, , $typeA] = createVenueFacilityCatalog();
    $typeB = createVenueFacilityType(['code' => 'select_once_b']);
    $typeC = createVenueFacilityType(['code' => 'select_once_c']);

    VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $typeA->id,
    ]);
    VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $typeB->id,
    ]);
    VenueFacility::factory()->create([
        'venue_id' => $venue->id,
        'venue_space_id' => null,
        'facility_type_id' => $typeB->id,
    ]);

    $table = (new VenueFacility)->getTable();
    $venueFacilitySelects = 0;

    DB::listen(static function (object $query) use ($table, &$venueFacilitySelects): void {
        $sql = mb_strtolower(mb_ltrim($query->sql));

        if (str_starts_with($sql, 'select') && str_contains($sql, $table)) {
            $venueFacilitySelects++;
        }
    });

    $synced = app(SyncVenueFacilitiesAction::class)->handle($venue, [
        ['code' => $typeA->code, 'availability' => FacilityAvailability::Available],
        ['code' => $typeC->code, 'availability' => FacilityAvailability::Available],
        ['code' => $typeC->code, 'availability' => FacilityAvailability::Unavailable],
    ]);

    expect($synced)->toBe(3)
        ->and($venueFacilitySelects)->toBe(1)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->count())->toBe(2)
        ->and(VenueFacility::query()->forVenue($venue)->venueWide()->where('facility_type_id', $typeB->id)->count())->toBe(0);
});
