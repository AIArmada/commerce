<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\AddressAttachmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->host = new class extends Model
    {
        use HasAddresses;
        use HasUuids;

        protected $table = 'test_owners';
    };
    $this->host->save();
});

it('does not leak cached addresses after an owner context switch', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    [$addressA, $addressB] = [
        OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
            'line1' => 'Owner A shipping',
            'country_code' => 'MY',
        ])),
        OwnerContext::withOwner($ownerB, fn (): Address => Address::query()->create([
            'line1' => 'Owner B shipping',
            'country_code' => 'MY',
        ])),
    ];

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->attachAddress($addressA, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner($ownerB, fn (): mixed => $this->host->attachAddress($addressB, type: 'shipping', isPrimary: true));

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load('addresses'));

    expect($this->host->relationLoaded('addresses'))->toBeTrue();

    $primaryInB = OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping'));

    expect($primaryInB?->getKey())->toBe($addressB->getKey());
});

it('returns no cached primary when the new owner has no addresses', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $addressA = OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
        'line1' => 'Owner A shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->attachAddress($addressA, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load('addresses'));

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull()
        ->and(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress()))->toBeNull();
});

it('resolves a requested type missing from a constrained preload', function (): void {
    $shipping = Address::query()->create(['line1' => 'Shipping', 'country_code' => 'MY']);
    $billing = Address::query()->create(['line1' => 'Billing', 'country_code' => 'MY']);

    $this->host->attachAddress($shipping, type: 'shipping', isPrimary: true);
    $this->host->attachAddress($billing, type: 'billing', isPrimary: true);

    $pivotTable = AddressingTableResolver::resolve('addressables');
    $this->host->load(['addresses' => fn ($query): mixed => $query->where("{$pivotTable}.type", 'billing')]);

    expect($this->host->getRelation('addresses'))->toHaveCount(1);

    expect($this->host->primaryAddress('shipping')?->getKey())->toBe($shipping->getKey())
        ->and($this->host->primaryAddress('billing')?->getKey())->toBe($billing->getKey());
});

it('serves a cache hit without querying', function (): void {
    $shipping = Address::query()->create(['line1' => 'Shipping', 'country_code' => 'MY']);
    $this->host->attachAddress($shipping, type: 'shipping', isPrimary: true);
    $this->host->load('addresses');

    DB::enableQueryLog();
    DB::flushQueryLog();

    $primary = $this->host->primaryAddress('shipping');

    expect($primary?->getKey())->toBe($shipping->getKey())
        ->and(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();
});

it('eager loads only the primary address subset', function (): void {
    $primary = Address::query()->create(['line1' => 'Primary shipping', 'country_code' => 'MY']);
    $secondary = Address::query()->create(['line1' => 'Secondary shipping', 'country_code' => 'MY']);
    $billing = Address::query()->create(['line1' => 'Primary billing', 'country_code' => 'MY']);

    $this->host->attachAddress($primary, type: 'shipping', isPrimary: true);
    $this->host->attachAddress($secondary, type: 'shipping', isPrimary: false);
    $this->host->attachAddress($billing, type: 'billing', isPrimary: true);

    $loaded = $this->host::query()->withPrimaryAddress()->whereKey($this->host->getKey())->firstOrFail();

    expect($loaded->getRelation('addresses')->pluck('id')->all())
        ->toHaveCount(2)
        ->toContain($primary->getKey(), $billing->getKey());

    $billingOnly = $this->host::query()->withPrimaryAddress('billing')->whereKey($this->host->getKey())->firstOrFail();

    expect($billingOnly->getRelation('addresses')->pluck('id')->all())->toBe([$billing->getKey()]);
});

it('does not leak partially loaded addresses to explicit global context', function (): void {
    $ownerA = User::factory()->create();

    $addressA = OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
        'line1' => 'Owner A shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->attachAddress($addressA, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load([
        'addresses' => fn ($query): mixed => $query->select('addresses.id', 'addresses.line1'),
    ]));

    $loaded = $this->host->getRelation('addresses')->firstOrFail();

    expect(array_key_exists('owner_type', $loaded->getAttributes()))->toBeFalse();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $primary = OwnerContext::withOwner(null, fn (): ?Address => $this->host->primaryAddress('shipping'));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($primary)->toBeNull()
        ->and($queries)->not->toBe([]);
});

it('does not treat partially loaded tenant rows as global when include_global is enabled', function (): void {
    config()->set('addressing.owner.include_global', true);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $addressA = OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
        'line1' => 'Owner A shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->attachAddress($addressA, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load([
        'addresses' => fn ($query): mixed => $query->select('addresses.id', 'addresses.line1'),
    ]));

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull();
});

it('serves legitimate global rows from cache only when visible', function (): void {
    $ownerB = User::factory()->create();

    $global = OwnerContext::withOwner(null, fn (): Address => Address::query()->create([
        'line1' => 'Global shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner(null, fn (): mixed => $this->host->attachAddress($global, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner(null, fn (): mixed => $this->host->load('addresses'));

    DB::enableQueryLog();
    DB::flushQueryLog();

    $primaryGlobal = OwnerContext::withOwner(null, fn (): ?Address => $this->host->primaryAddress('shipping'));

    expect($primaryGlobal?->getKey())->toBe($global->getKey())
        ->and(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull();

    config()->set('addressing.owner.include_global', true);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $primaryB = OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping'));

    expect($primaryB?->getKey())->toBe($global->getKey())
        ->and(DB::getQueryLog())->toBe([]);

    DB::disableQueryLog();
});

it('rejects cached rows when the pivot owner is not visible', function (): void {
    config()->set('addressing.owner.include_global', true);

    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $global = OwnerContext::withOwner(null, fn (): Address => Address::query()->create([
        'line1' => 'Global shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner(null, fn (): mixed => $this->host->attachAddress($global, type: 'shipping', isPrimary: true));

    DB::table(AddressingTableResolver::resolve('addressables'))
        ->where('address_id', $global->getKey())
        ->update(['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey()]);

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load('addresses'));

    expect($this->host->getRelation('addresses'))->toHaveCount(1);

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull();
});

it('ignores caller-mutated owner attributes on cached addresses', function (): void {
    $ownerA = User::factory()->create();
    $ownerB = User::factory()->create();

    $addressA = OwnerContext::withOwner($ownerA, fn (): Address => Address::query()->create([
        'line1' => 'Owner A shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->attachAddress($addressA, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner($ownerA, fn (): mixed => $this->host->load('addresses'));

    $loaded = $this->host->getRelation('addresses')->firstOrFail();
    $loaded->setAttribute('owner_type', null);
    $loaded->setAttribute('owner_id', null);
    $loaded->pivot->setAttribute('owner_type', null);
    $loaded->pivot->setAttribute('owner_id', null);

    expect(OwnerContext::withOwner(null, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull();

    config()->set('addressing.owner.include_global', true);

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')))->toBeNull();
});

it('suppresses include_global for cached addresses when overridden', function (): void {
    config()->set('addressing.owner.include_global', true);

    $ownerB = User::factory()->create();

    $global = OwnerContext::withOwner(null, fn (): Address => Address::query()->create([
        'line1' => 'Global shipping',
        'country_code' => 'MY',
    ]));

    OwnerContext::withOwner(null, fn (): mixed => $this->host->attachAddress($global, type: 'shipping', isPrimary: true));
    OwnerContext::withOwner(null, fn (): mixed => $this->host->load('addresses'));

    expect(OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping'))->getKey())
        ->toBe($global->getKey());

    $suppressed = OwnerScopeOverride::withoutIncludeGlobal(
        fn (): ?Address => OwnerContext::withOwner($ownerB, fn (): ?Address => $this->host->primaryAddress('shipping')),
    );

    expect($suppressed)->toBeNull();
});

it('preserves shared addresses and removes only the selected primary attachment', function (): void {
    $owner = User::factory()->create();
    $first = User::factory()->create();
    $second = User::factory()->create();
    $writer = app(SavePrimaryAddressAction::class);
    $attachments = app(AddressAttachmentWriter::class);

    OwnerContext::withOwner($owner, function () use ($first, $second, $writer, $attachments): void {
        $type = $first->getMorphClass();
        $firstId = (string) $first->getKey();
        $secondId = (string) $second->getKey();
        $id = $writer->save($type, $firstId, null, ['line1' => 'Original', 'country_code' => 'MY'], [], existingType: 'primary');
        $attachments->attach($id, $type, $secondId, 'primary', true);

        expect(fn () => $writer->save($type, $firstId, $id, ['line1' => 'Changed'], null, existingType: 'primary'))
            ->toThrow(ValidationException::class, 'A shared address cannot be edited.')
            ->and(Address::query()->findOrFail($id)->line1)->toBe('Original');

        $writer->clear($type, $firstId, $id, 'primary');

        expect(Address::query()->whereKey($id)->exists())->toBeTrue()
            ->and(Addressable::query()->where('address_id', $id)->where('addressable_id', $firstId)->exists())->toBeFalse()
            ->and(Addressable::query()->where('address_id', $id)->where('addressable_id', $secondId)->exists())->toBeTrue();

        $writer->save($type, $secondId, $id, ['line1' => 'Updated'], null, existingType: 'primary');

        expect(Address::query()->findOrFail($id)->line1)->toBe('Updated');

        $writer->clear($type, $secondId, $id, 'primary');

        expect(Address::query()->whereKey($id)->exists())->toBeFalse();
    });
});

it('rolls back primary detachment when address deletion is vetoed', function (): void {
    $owner = User::factory()->create();
    $subject = User::factory()->create();
    $writer = app(SavePrimaryAddressAction::class);

    OwnerContext::withOwner($owner, function () use ($subject, $writer): void {
        $type = $subject->getMorphClass();
        $subjectId = (string) $subject->getKey();
        $id = $writer->save($type, $subjectId, null, ['line1' => 'Vetoed', 'country_code' => 'MY'], [], existingType: 'primary');
        Address::deleting(static fn (Address $address): bool => $address->getKey() !== $id);

        expect(fn () => $writer->clear($type, $subjectId, $id, 'primary'))
            ->toThrow(RuntimeException::class, 'The primary address could not be deleted.')
            ->and(Address::query()->whereKey($id)->exists())->toBeTrue()
            ->and(Addressable::query()->where('address_id', $id)->where('addressable_id', $subjectId)->exists())->toBeTrue();
    });
});

it('serializes primary address creation against competing creation and clearing', function (): void {
    config([
        'addressing.features.spatial.postgis' => false,
        'addressing.features.spatial.geohash' => false,
        'addressing.features.spatial.h3' => false,
    ]);

    ExtractionRaceDatabase::run('addressing', function (ExtractionRaceDatabase $race): void {
        $subject = User::create(['name' => 'Address subject', 'email' => 'address-race@example.test', 'password' => 'secret']);
        $type = $subject->getMorphClass();
        $subjectId = (string) $subject->getKey();
        $create = fn () => OwnerContext::withOwner(null, fn () => app(SavePrimaryAddressAction::class)->save($type, $subjectId, null, [
            'line1' => 'Race address',
            'country_code' => 'MY',
        ], [], existingType: 'primary'));

        $race->blocked($create, $create);
        expect(fn () => $race->onSecond($create))->toThrow(ValidationException::class, 'The primary address changed before it could be saved.');

        $id = (string) Addressable::query()->withoutOwnerScope()->where('addressable_id', $subjectId)->sole()->address_id;
        $clear = fn () => OwnerContext::withOwner(null, fn () => app(SavePrimaryAddressAction::class)->clear($type, $subjectId, $id, 'primary'));

        $race->blocked($clear, $create);
        expect(Addressable::query()->withoutOwnerScope()->where('addressable_id', $subjectId)->count())->toBe(0);
        $replacement = $race->onSecond($create);

        expect($replacement)->not->toBe($id)
            ->and(Addressable::query()->withoutOwnerScope()->where('addressable_id', $subjectId)->count())->toBe(1)
            ->and(Address::query()->withoutOwnerScope()->whereKey($id)->exists())->toBeFalse();
    });
});
