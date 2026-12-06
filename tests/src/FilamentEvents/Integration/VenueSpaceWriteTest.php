<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Venues\Actions\ManageVenueSpaceAction;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

it('validates capacity and actor when saving venue spaces', function (): void {
    $actor = User::factory()->create();
    Gate::define('manageSharedEventCatalog', fn (User $user): bool => $user->is($actor));
    $action = app(ManageVenueSpaceAction::class);
    $data = ['name' => 'Main Hall', 'slug' => 'main-hall', 'capacity' => 80, 'status' => 'active', 'visibility' => 'public'];

    expect(fn () => $action->save(null, $data, null))->toThrow(AuthorizationException::class);
    expect(fn () => $action->save(null, [...$data, 'capacity' => 0], $actor))->toThrow(ValidationException::class);
    expect(fn () => $action->save(null, ['name' => 'Missing Slug', 'status' => 'active', 'visibility' => 'public'], $actor))->toThrow(ValidationException::class);

    $space = $action->save(null, $data, $actor);
    $updated = $action->save($space->id, ['capacity' => 100], $actor);

    expect(fn () => $action->save(null, [...$data, 'slug' => 'main-hall'], $actor))->toThrow(ValidationException::class);

    expect($updated->capacity)->toBe(100);
    expect($action->delete($space->id, $actor))->toBeTrue();
});

it('normalizes generic venue space fields in the package writer', function (): void {
    $actor = User::factory()->create();
    Gate::define('manageSharedEventCatalog', fn (User $user): bool => $user->is($actor));
    $action = app(ManageVenueSpaceAction::class);

    $space = $action->save(null, [
        'name' => '  Main Hall  ',
        'slug' => '  main-hall  ',
        'venue_id' => '',
        'code' => '  ',
        'capacity' => '',
        'status' => ' ',
        'visibility' => null,
    ], $actor);

    expect($space->name)->toBe('Main Hall')
        ->and($space->slug)->toBe('main-hall')
        ->and($space->venue_id)->toBeNull()
        ->and($space->code)->toBeNull()
        ->and($space->capacity)->toBeNull()
        ->and($space->status)->toBe('active')
        ->and($space->visibility)->toBe('public');

    expect(fn () => $action->save($space->id, ['name' => '  '], $actor))->toThrow(ValidationException::class)
        ->and(fn () => $action->save($space->id, ['status' => null], $actor))->toThrow(ValidationException::class);

    $explicit = $action->save(null, ['name' => 'Private Hall', 'slug' => 'private-hall', 'status' => 'inactive', 'visibility' => 'private'], $actor);

    expect($explicit->status)->toBe('inactive')
        ->and($explicit->visibility)->toBe('private');
});

it('deletes selected venue spaces all or nothing', function (): void {
    $actor = User::factory()->create();
    Gate::define('manageSharedEventCatalog', fn (User $user): bool => $user->is($actor));
    $action = app(ManageVenueSpaceAction::class);

    OwnerContext::withOwner(null, function () use ($action, $actor): void {
        $first = $action->save(null, ['name' => 'First Hall', 'slug' => 'first-hall', 'status' => 'active', 'visibility' => 'public'], $actor);
        $second = $action->save(null, ['name' => 'Second Hall', 'slug' => 'second-hall', 'status' => 'active', 'visibility' => 'public'], $actor);

        $event = Event::factory()->create();
        EventLocation::factory()->create([
            'event_id' => $event->id,
            'venue_space_id' => $second->id,
        ]);

        expect(fn () => $action->deleteMany([$first->id, $second->id], $actor))
            ->toThrow(ValidationException::class);
        expect(fn () => $action->deleteMany([$first->id, 'invalid'], $actor))
            ->toThrow(ValidationException::class);

        expect(VenueSpace::query()->whereKey([$first->id, $second->id])->count())->toBe(2);

        EventLocation::query()->where('venue_space_id', $second->id)->delete();

        expect($action->deleteMany([$first->id, $second->id], $actor))->toBe(2)
            ->and(VenueSpace::query()->whereKey([$first->id, $second->id])->exists())->toBeFalse();
    });
});
