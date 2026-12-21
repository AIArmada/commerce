<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Shipping\Feature\Policies;

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Shipping\Features\Rates\Api\ManageRateConfiguration;
use AIArmada\Shipping\Features\Rates\Models\ShippingRate;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use AIArmada\Shipping\Features\Rates\Policies\ShippingZonePolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;

function zonePolicyOwner(string $label): User
{
    return User::query()->create([
        'name' => $label,
        'email' => Str::lower(Str::random(10)) . '@example.com',
        'password' => 'secret',
    ]);
}

function zonePolicyUser(array $permissions): Authenticatable
{
    return new class($permissions) implements Authenticatable, Authorizable
    {
        public function __construct(private array $permissions) {}

        public function getAuthIdentifier(): mixed
        {
            return 'user-123';
        }

        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): ?string
        {
            return null;
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return '';
        }

        public function getAuthPasswordName(): string
        {
            return '';
        }

        public function hasPermissionTo(string $permission): bool
        {
            return in_array($permission, $this->permissions, true);
        }

        public function can($abilities, $arguments = []): bool
        {
            $abilities = is_array($abilities) ? $abilities : [$abilities];

            return array_intersect($abilities, $this->permissions) !== [];
        }
    };
}

function zonePolicyZone(User $owner, string $code): ShippingZone
{
    return OwnerContext::withOwner($owner, fn (): ShippingZone => ShippingZone::query()->create([
        'name' => 'Zone ' . $code,
        'code' => $code,
        'type' => 'country',
        'countries' => ['MY'],
    ]));
}

describe('ShippingZonePolicy owner boundary', function (): void {
    beforeEach(function (): void {
        config()->set('shipping.owner.enabled', true);
        config()->set('shipping.owner.include_global', false);
    });

    it('denies viewing a zone owned by another owner', function (): void {
        $ownerA = zonePolicyOwner('Zone Owner A');
        $ownerB = zonePolicyOwner('Zone Owner B');
        $zoneB = zonePolicyZone($ownerB, 'ZB-' . Str::upper(Str::random(6)));

        $policy = new ShippingZonePolicy;
        $user = zonePolicyUser(['shipping-zone.view']);

        $denied = OwnerContext::withOwner($ownerA, fn (): bool => $policy->view($user, $zoneB));
        $allowed = OwnerContext::withOwner($ownerB, fn (): bool => $policy->view($user, $zoneB));

        expect($denied)->toBeFalse()
            ->and($allowed)->toBeTrue();
    });

    it('denies updating and deleting a zone owned by another owner', function (): void {
        $ownerA = zonePolicyOwner('Zone Owner A');
        $ownerB = zonePolicyOwner('Zone Owner B');
        $zoneB = zonePolicyZone($ownerB, 'ZB-' . Str::upper(Str::random(6)));

        $policy = new ShippingZonePolicy;

        $results = OwnerContext::withOwner($ownerA, function () use ($policy, $zoneB): array {
            return [
                $policy->update(zonePolicyUser(['shipping-zone.update']), $zoneB),
                $policy->delete(zonePolicyUser(['shipping-zone.delete']), $zoneB),
                $policy->manageRates(zonePolicyUser(['shipping-zone.manageRates']), $zoneB),
            ];
        });

        expect($results)->toBe([false, false, false]);
    });

    it('allows global zones when include global is enabled', function (): void {
        config()->set('shipping.owner.include_global', true);

        $owner = zonePolicyOwner('Zone Owner');
        $globalZone = OwnerContext::withOwner(null, fn (): ShippingZone => ShippingZone::query()->create([
            'name' => 'Global Zone',
            'code' => 'ZG-' . Str::upper(Str::random(6)),
            'type' => 'country',
            'countries' => ['MY'],
        ]));

        $policy = new ShippingZonePolicy;

        $allowed = OwnerContext::withOwner(
            $owner,
            fn (): bool => $policy->view(zonePolicyUser(['shipping-zone.view']), $globalZone)
        );

        expect($allowed)->toBeTrue();
    });
});

it('keeps rate mutations within the source and destination owner boundaries', function (): void {
    config(['shipping.owner.enabled' => true, 'shipping.owner.include_global' => false]);

    $ownerA = zonePolicyOwner('Rate Owner A');
    $ownerB = zonePolicyOwner('Rate Owner B');
    $zoneA = zonePolicyZone($ownerA, 'RATE-A-' . Str::random(6));
    $zoneB = zonePolicyZone($ownerB, 'RATE-B-' . Str::random(6));
    $api = app(ManageRateConfiguration::class);
    $data = ['name' => 'Standard', 'method_code' => 'standard', 'calculation_type' => 'flat', 'base_rate' => 500];
    $rateId = OwnerContext::withOwner($ownerA, fn (): string => $api->createRate($zoneA->id, $data));

    OwnerContext::withOwner($ownerB, function () use ($api, $rateId): void {
        expect(fn () => $api->updateRate($rateId, ['base_rate' => 1]))->toThrow(AuthorizationException::class);
    });

    OwnerContext::withOwner($ownerA, function () use ($api, $rateId, $zoneA, $zoneB): void {
        expect(fn () => $api->updateRate($rateId, ['zone_id' => $zoneB->id]))->toThrow(AuthorizationException::class);
        expect(ShippingRate::query()->findOrFail($rateId)->zone_id)->toBe($zoneA->id);
    });
});
