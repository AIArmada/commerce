<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\Venue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('venue uses the canonical addressables table throughout the shared address relation', function (): void {
    $venue = Venue::factory()->create();
    $address = Address::create([
        'line1' => '123 Jalan Ampang',
        'city' => 'Kuala Lumpur',
        'country_code' => 'MY',
    ]);

    $venue->addresses()->attach($address->id, [
        'id' => (string) Str::orderedUuid(),
        'type' => 'primary',
        'is_primary' => true,
    ]);

    expect($venue->primaryAddress()?->line1)->toBe('123 Jalan Ampang')
        ->and(DB::table('addressables')->where('address_id', $address->id)->value('is_primary'))
        ->toBeTrue();
});

test('event locations keep shared addresses isolated by their event owner', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $eventA = OwnerContext::withOwner($ownerA, fn (): Event => Event::factory()->create());
    $locationA = OwnerContext::withOwner($ownerA, fn (): EventLocation => EventLocation::factory()->create([
        'event_id' => $eventA->id,
    ]));
    $addressA = OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
        'line1' => 'Owner A location',
        'country_code' => 'MY',
    ]));
    $addressB = OwnerContext::withOwner($ownerB, fn (): Address => Address::query()->create([
        'line1' => 'Owner B location',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner($ownerA, function () use ($locationA, $addressA): void {
        $locationA->addresses()->attach($addressA->id, [
            'id' => (string) Str::orderedUuid(),
            'type' => 'primary',
            'is_primary' => true,
        ]);
    });

    expect(OwnerContext::withOwner($ownerA, fn (): int => $locationA->addresses()->count()))->toBe(1)
        ->and(OwnerContext::withOwner($ownerB, fn (): int => $locationA->addresses()->count()))->toBe(0);

    expect(fn () => OwnerContext::withOwner($ownerB, function () use ($locationA, $addressB): void {
        $locationA->addresses()->attach($addressB->id, [
            'id' => (string) Str::orderedUuid(),
            'type' => 'primary',
            'is_primary' => true,
        ]);
    }))->toThrow(AuthorizationException::class);
});
