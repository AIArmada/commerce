<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

it('administers seat maps through MapsApi by id with a host reference', function (): void {
    config()->set('seating.owner.enabled', true);
    config()->set('seating.owner.include_global', false);
    config()->set('seating.owner.auto_assign_on_create', true);

    $host = User::factory()->create();
    $api = app(MapsApi::class);
    $hostReference = new RecordReference($host->getMorphClass(), (string) $host->getKey());

    expect(is_subclass_of($api->seatMapModelClass(), Model::class))->toBeTrue();

    $ref = OwnerContext::withOwner($host, fn () => $api->createSeatMap([
        'name' => 'Api hall',
        'slug' => 'api-hall',
        'status' => 'active',
    ], $hostReference));

    $map = OwnerContext::withOwner($host, fn () => SeatMap::query()->findOrFail($ref->id));

    expect($ref->name)->toBe('Api hall')
        ->and($map->seatable_type)->toBe($host->getMorphClass())
        ->and((string) $map->seatable_id)->toBe((string) $host->getKey());

    $updated = OwnerContext::withOwner($host, fn () => $api->updateSeatMap($ref->id, [
        'name' => 'Api hall updated',
        'slug' => 'api-hall',
        'status' => 'inactive',
    ], $hostReference));

    expect($updated->name)->toBe('Api hall updated')
        ->and(OwnerContext::withOwner($host, fn () => $map->fresh()?->name))->toBe('Api hall updated');

    $other = User::factory()->create();

    expect(fn () => OwnerContext::withOwner($other, fn () => $api->updateSeatMap($ref->id, [
        'name' => 'Foreign hall',
        'slug' => 'api-hall',
        'status' => 'active',
    ], $hostReference)))->toThrow(ModelNotFoundException::class)
        ->and(fn () => OwnerContext::withOwner($other, fn () => $api->deleteSeatMap($ref->id, $hostReference)))->toThrow(ModelNotFoundException::class);

    expect(OwnerContext::withOwner($host, fn () => $api->deleteSeatMap($ref->id, $hostReference)))->toBeTrue()
        ->and(OwnerContext::withOwner($host, fn () => SeatMap::query()->whereKey($ref->id)->exists()))->toBeFalse();
});

it('counts seat maps and seats for the resolved owner through MapsApi', function (): void {
    config()->set('seating.owner.enabled', true);
    config()->set('seating.owner.include_global', false);
    config()->set('seating.owner.auto_assign_on_create', true);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    OwnerContext::withOwner($ownerA, function (): void {
        $map = SeatMap::factory()->create(['name' => 'Counted map', 'slug' => 'counted-map']);
        $section = SeatSection::factory()->create(['seat_map_id' => $map->id, 'capacity' => 3]);

        Seat::factory()->create(['seat_section_id' => $section->id, 'status' => 'blocked']);
        Seat::factory()->create(['seat_section_id' => $section->id]);
        Seat::factory()->create(['seat_section_id' => $section->id]);
    });

    OwnerContext::withOwner($ownerB, function (): void {
        SeatMap::factory()->create(['name' => 'Foreign map', 'slug' => 'foreign-map']);
    });

    $counts = OwnerContext::withOwner($ownerA, fn () => app(MapsApi::class)->seatOverviewCounts());

    expect($counts->seatMapCount)->toBe(1)
        ->and($counts->totalSeatCount)->toBe(3)
        ->and($counts->blockedSeatCount)->toBe(1);
});
