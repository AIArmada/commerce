<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Venues\Actions\ImportVenueAction;
use AIArmada\Events\Features\Venues\Models\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

it('validates venue imports before persisting any catalog records', function (): void {
    $actor = User::factory()->create();
    Gate::before(static fn (): bool => true);

    OwnerContext::withOwner($actor, function () use ($actor): void {
        $action = app(ImportVenueAction::class);
        $data = ['name' => 'Imported Venue', 'venue_type' => 'physical', 'status' => 'active'];

        foreach ([
            ['name' => ''],
            ['name' => str_repeat('x', 256)],
            ['address_id' => 'invalid'],
            ['phone' => ['invalid']],
            ['email' => 'not-an-email'],
        ] as $invalid) {
            expect(fn () => $action->handle(null, array_replace($data, $invalid), $actor))
                ->toThrow(ValidationException::class);
        }

        expect(Venue::query()->where('name', 'Imported Venue')->exists())->toBeFalse();

        $venue = $action->handle(null, [...$data, 'address_id' => '', 'email' => '', 'phone' => ''], $actor);
        expect($venue->name)->toBe('Imported Venue')
            ->and($venue->visibility)->toBe('public')
            ->and($venue->contactMethods()->count())->toBe(0);

        $updated = $action->handle($venue->id, ['name' => 'Updated Venue'], $actor);
        expect($updated->name)->toBe('Updated Venue')
            ->and($updated->status)->toBe('active');
    });
});

it('attaches only shared addresses and manages global contacts idempotently', function (): void {
    $actor = User::factory()->create();
    $otherOwner = User::factory()->create();
    Gate::before(static fn (): bool => true);

    $sharedAddress = OwnerContext::withOwner(null, fn (): Address => Address::factory()->create());
    $tenantAddress = OwnerContext::withOwner($otherOwner, fn (): Address => Address::factory()->create());

    OwnerContext::withOwner($actor, function () use ($actor, $sharedAddress, $tenantAddress): void {
        $action = app(ImportVenueAction::class);
        $data = [
            'name' => 'Shared Venue',
            'venue_type' => 'physical',
            'status' => 'active',
            'address_id' => $tenantAddress->id,
            'phone' => '+60123456789',
            'email' => 'venue@example.com',
        ];

        expect(fn () => $action->handle(null, $data, $actor))
            ->toThrow(ValidationException::class);

        expect(Venue::query()->where('name', 'Shared Venue')->exists())->toBeFalse();

        $venue = $action->handle(null, [...$data, 'address_id' => $sharedAddress->id], $actor);

        $pivot = DB::table(config('addressing.database.tables.addressables'))->first();

        expect($pivot->addressable_id)->toBe((string) $venue->getKey())
            ->and($pivot->addressable_type)->toBe($venue->getMorphClass())
            ->and($pivot->address_id)->toBe($sharedAddress->id);
        expect($venue->primaryAddress()?->getKey())->toBe($sharedAddress->id);

        OwnerContext::withOwner(null, function () use ($venue): void {
            expect($venue->contactMethods()->count())->toBe(2)
                ->and($venue->contactMethods()->where('owner_type', null)->count())->toBe(2);
        });

        $updated = $action->handle($venue->id, [
            'address_id' => $sharedAddress->id,
            'phone' => '+60111111111',
            'email' => 'updated@example.com',
        ], $actor);

        expect($updated->primaryAddress()?->getKey())->toBe($sharedAddress->id);

        OwnerContext::withOwner(null, function () use ($updated): void {
            expect($updated->contactMethods()->count())->toBe(2)
                ->and($updated->contactMethods()->where('type', 'phone')->where('is_primary', true)->sole()->value)->toBe('+60111111111')
                ->and($updated->contactMethods()->where('type', 'email')->where('is_primary', true)->sole()->value)->toBe('updated@example.com');
        });
    });
});
