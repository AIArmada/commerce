<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use AIArmada\Shipping\Features\Rates\Policies\ShippingZonePolicy;
use AIArmada\Shipping\Features\Returns\Models\ReturnAuthorization;
use AIArmada\Shipping\Features\Returns\Policies\ReturnAuthorizationPolicy;
use AIArmada\Shipping\Features\Returns\States\RmaApproved;
use AIArmada\Shipping\Features\Returns\States\RmaCancelled;
use AIArmada\Shipping\Features\Returns\States\RmaCompleted;
use AIArmada\Shipping\Features\Returns\States\RmaPending;
use AIArmada\Shipping\Features\Returns\States\RmaReceived;
use AIArmada\Shipping\Features\Shipments\Models\Shipment;
use AIArmada\Shipping\Features\Shipments\Policies\ShipmentPolicy;
use AIArmada\Shipping\Features\Shipments\States\Delivered;
use AIArmada\Shipping\Features\Shipments\States\Pending;
use AIArmada\Shipping\Features\Shipments\States\Shipped;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

function createUserWithPermissions(array $permissions): Authenticatable
{
    return new class($permissions) implements Authenticatable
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
    };
}

function createUserWithoutPermissions(): Authenticatable
{
    return new class implements Authenticatable
    {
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
    };
}

function createUserWithCan(array $abilities): Authenticatable
{
    return new class($abilities) implements Authenticatable, Authorizable
    {
        public function __construct(private array $abilities) {}

        public function getAuthIdentifier(): mixed
        {
            return 'user-456';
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

        public function can($abilities, $arguments = []): bool
        {
            $abilities = is_array($abilities) ? $abilities : [$abilities];

            return array_intersect($abilities, $this->abilities) !== [];
        }
    };
}

function shipmentForPolicy(string $status, ?string $trackingNumber = null): Shipment
{
    $shipment = new Shipment;
    $shipment->forceFill([
        'status' => $status,
        'tracking_number' => $trackingNumber,
    ]);

    return $shipment;
}

function returnForPolicy(string $status): ReturnAuthorization
{
    $rma = new ReturnAuthorization;
    $rma->forceFill(['status' => $status]);

    return $rma;
}

describe('ShipmentPolicy', function (): void {
    beforeEach(function (): void {
        $this->policy = new ShipmentPolicy;
    });

    it('allows viewAny when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.view']);
        expect($this->policy->viewAny($user))->toBeTrue();
    });

    it('denies viewAny when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        expect($this->policy->viewAny($user))->toBeFalse();
    });

    it('denies viewAny when no permission system exists', function (): void {
        $user = createUserWithoutPermissions();
        expect($this->policy->viewAny($user))->toBeFalse();
    });

    it('uses can() method as fallback for viewAny', function (): void {
        $user = createUserWithCan(['shipping.shipments.view']);
        expect($this->policy->viewAny($user))->toBeTrue();
    });

    it('allows view when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.view']);
        $shipment = new Shipment;
        expect($this->policy->view($user, $shipment))->toBeTrue();
    });

    it('allows view when record belongs to the resolved owner even without permission', function (): void {
        config(['shipping.owner.enabled' => true]);

        $user = createUserWithPermissions([]);

        $owner = User::factory()->create();

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        $shipment = new Shipment;
        $shipment->forceFill(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()]);

        try {
            expect($this->policy->view($user, $shipment))->toBeTrue();
        } finally {
            app()->forgetInstance(OwnerResolverInterface::class);
            config(['shipping.owner.enabled' => false]);
        }
    });

    it('denies view when neither owner nor has permission', function (): void {
        $user = createUserWithPermissions([]);
        $shipment = new Shipment;

        expect($this->policy->view($user, $shipment))->toBeFalse();
    });

    it('allows create when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.create']);
        expect($this->policy->create($user))->toBeTrue();
    });

    it('denies create when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        expect($this->policy->create($user))->toBeFalse();
    });

    it('denies update for terminal shipment', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.update']);
        $shipment = shipmentForPolicy(Delivered::class);

        expect($this->policy->update($user, $shipment))->toBeFalse();
    });

    it('allows update when user has permission and shipment is not terminal', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.update']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->update($user, $shipment))->toBeTrue();
    });

    it('denies update when shipment is not terminal but user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->update($user, $shipment))->toBeFalse();
    });

    it('denies delete for non-cancellable shipment', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.delete']);
        $shipment = shipmentForPolicy(Shipped::class);

        expect($this->policy->delete($user, $shipment))->toBeFalse();
    });

    it('allows delete when user has permission and shipment is cancellable', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.delete']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->delete($user, $shipment))->toBeTrue();
    });

    it('denies ship for non-pending shipment', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.ship']);
        $shipment = shipmentForPolicy(Shipped::class);

        expect($this->policy->ship($user, $shipment))->toBeFalse();
    });

    it('allows ship when user has permission and shipment is pending', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.ship']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->ship($user, $shipment))->toBeTrue();
    });

    it('denies cancel for non-cancellable shipment', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.cancel']);
        $shipment = shipmentForPolicy(Shipped::class);

        expect($this->policy->cancel($user, $shipment))->toBeFalse();
    });

    it('allows cancel when user has permission and shipment is cancellable', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.cancel']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->cancel($user, $shipment))->toBeTrue();
    });

    it('denies printLabel when no tracking number', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.print-label']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->printLabel($user, $shipment))->toBeFalse();
    });

    it('allows printLabel when user has permission and tracking number exists', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.print-label']);
        $shipment = shipmentForPolicy(Pending::class, 'TRACK123');

        expect($this->policy->printLabel($user, $shipment))->toBeTrue();
    });

    it('denies syncTracking when no tracking number', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.sync-tracking']);
        $shipment = shipmentForPolicy(Pending::class);

        expect($this->policy->syncTracking($user, $shipment))->toBeFalse();
    });

    it('allows syncTracking when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.shipments.sync-tracking']);
        $shipment = shipmentForPolicy(Pending::class, 'TRACK123');

        expect($this->policy->syncTracking($user, $shipment))->toBeTrue();
    });
});

describe('ShippingZonePolicy', function (): void {
    beforeEach(function (): void {
        $this->policy = new ShippingZonePolicy;
    });

    it('allows viewAny when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.view']);
        expect($this->policy->viewAny($user))->toBeTrue();
    });

    it('denies viewAny when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        expect($this->policy->viewAny($user))->toBeFalse();
    });

    it('allows view when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.view']);
        $zone = new ShippingZone;
        expect($this->policy->view($user, $zone))->toBeTrue();
    });

    it('allows create when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.create']);
        expect($this->policy->create($user))->toBeTrue();
    });

    it('denies create when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        expect($this->policy->create($user))->toBeFalse();
    });

    it('allows update when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.update']);
        $zone = new ShippingZone;
        expect($this->policy->update($user, $zone))->toBeTrue();
    });

    it('denies delete when zone has active rates', function (): void {
        $user = createUserWithPermissions(['shipping.zones.delete']);

        $zone = new ShippingZone;
        $zone->forceFill(['rates_count' => 1]);

        expect($this->policy->delete($user, $zone))->toBeFalse();
    });

    it('allows delete when zone has no rates and user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.delete']);

        $zone = new ShippingZone;
        $zone->forceFill(['rates_count' => 0]);

        expect($this->policy->delete($user, $zone))->toBeTrue();
    });

    it('denies delete when zone has no rates but user lacks permission', function (): void {
        $user = createUserWithPermissions([]);

        $zone = new ShippingZone;
        $zone->forceFill(['rates_count' => 0]);

        expect($this->policy->delete($user, $zone))->toBeFalse();
    });

    it('allows manageRates when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.zones.manage-rates']);
        $zone = new ShippingZone;
        expect($this->policy->manageRates($user, $zone))->toBeTrue();
    });

    it('denies manageRates when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        $zone = new ShippingZone;
        expect($this->policy->manageRates($user, $zone))->toBeFalse();
    });
});

describe('ReturnAuthorizationPolicy', function (): void {
    beforeEach(function (): void {
        $this->policy = new ReturnAuthorizationPolicy;
    });

    it('allows viewAny when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.returns.view']);
        expect($this->policy->viewAny($user))->toBeTrue();
    });

    it('denies viewAny when user lacks permission', function (): void {
        $user = createUserWithPermissions([]);
        expect($this->policy->viewAny($user))->toBeFalse();
    });

    it('allows view when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.returns.view']);
        $rma = new ReturnAuthorization;
        expect($this->policy->view($user, $rma))->toBeTrue();
    });

    it('allows view when record belongs to the resolved owner even without permission', function (): void {
        config(['shipping.owner.enabled' => true]);

        $user = createUserWithPermissions([]);

        $owner = User::factory()->create();

        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(private readonly ?Model $owner) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });

        $rma = new ReturnAuthorization;
        $rma->forceFill(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey()]);

        try {
            expect($this->policy->view($user, $rma))->toBeTrue();
        } finally {
            app()->forgetInstance(OwnerResolverInterface::class);
            config(['shipping.owner.enabled' => false]);
        }
    });

    it('denies view when neither owner nor has permission', function (): void {
        $user = createUserWithPermissions([]);
        $rma = new ReturnAuthorization;

        expect($this->policy->view($user, $rma))->toBeFalse();
    });

    it('allows create when user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.returns.create']);
        expect($this->policy->create($user))->toBeTrue();
    });

    it('denies update when RMA is completed', function (): void {
        $user = createUserWithPermissions(['shipping.returns.update']);
        $rma = returnForPolicy(RmaCompleted::class);

        expect($this->policy->update($user, $rma))->toBeFalse();
    });

    it('denies update when RMA is cancelled', function (): void {
        $user = createUserWithPermissions(['shipping.returns.update']);
        $rma = returnForPolicy(RmaCancelled::class);

        expect($this->policy->update($user, $rma))->toBeFalse();
    });

    it('allows update when RMA is active and user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.returns.update']);
        $rma = returnForPolicy(RmaPending::class);

        expect($this->policy->update($user, $rma))->toBeTrue();
    });

    it('denies delete when RMA is not pending', function (): void {
        $user = createUserWithPermissions(['shipping.returns.delete']);
        $rma = returnForPolicy(RmaApproved::class);

        expect($this->policy->delete($user, $rma))->toBeFalse();
    });

    it('allows delete when RMA is pending and user has permission', function (): void {
        $user = createUserWithPermissions(['shipping.returns.delete']);
        $rma = returnForPolicy(RmaPending::class);

        expect($this->policy->delete($user, $rma))->toBeTrue();
    });

    it('denies approve for non-pending RMA', function (): void {
        $user = createUserWithPermissions(['shipping.returns.approve']);
        $rma = returnForPolicy(RmaApproved::class);

        expect($this->policy->approve($user, $rma))->toBeFalse();
    });

    it('allows approve when user has permission and RMA is pending', function (): void {
        $user = createUserWithPermissions(['shipping.returns.approve']);
        $rma = returnForPolicy(RmaPending::class);

        expect($this->policy->approve($user, $rma))->toBeTrue();
    });

    it('denies reject for non-pending RMA', function (): void {
        $user = createUserWithPermissions(['shipping.returns.reject']);
        $rma = returnForPolicy(RmaApproved::class);

        expect($this->policy->reject($user, $rma))->toBeFalse();
    });

    it('allows reject when user has permission and RMA is pending', function (): void {
        $user = createUserWithPermissions(['shipping.returns.reject']);
        $rma = returnForPolicy(RmaPending::class);

        expect($this->policy->reject($user, $rma))->toBeTrue();
    });

    it('denies receive for non-approved RMA', function (): void {
        $user = createUserWithPermissions(['shipping.returns.receive']);
        $rma = returnForPolicy(RmaPending::class);

        expect($this->policy->receive($user, $rma))->toBeFalse();
    });

    it('allows receive when user has permission and RMA is approved', function (): void {
        $user = createUserWithPermissions(['shipping.returns.receive']);
        $rma = returnForPolicy(RmaApproved::class);

        expect($this->policy->receive($user, $rma))->toBeTrue();
    });

    it('denies complete for non-received RMA', function (): void {
        $user = createUserWithPermissions(['shipping.returns.complete']);
        $rma = returnForPolicy(RmaApproved::class);

        expect($this->policy->complete($user, $rma))->toBeFalse();
    });

    it('allows complete when user has permission and RMA is received', function (): void {
        $user = createUserWithPermissions(['shipping.returns.complete']);
        $rma = returnForPolicy(RmaReceived::class);

        expect($this->policy->complete($user, $rma))->toBeTrue();
    });
});

describe('Owner-aware mutation boundaries', function (): void {
    it('denies tenant mutation of included global shipments but allows explicit global mutation', function (): void {
        config(['shipping.owner.enabled' => true, 'shipping.owner.include_global' => true]);

        $owner = User::factory()->create();
        $user = createUserWithPermissions(['shipping.shipments.update']);
        $shipment = shipmentForPolicy(Pending::class);

        try {
            OwnerContext::withOwner($owner, function () use ($user, $shipment): void {
                expect(app(ShipmentPolicy::class)->update($user, $shipment))->toBeFalse();
            });

            OwnerContext::withOwner(null, function () use ($user, $shipment): void {
                expect(app(ShipmentPolicy::class)->update($user, $shipment))->toBeTrue();
            });
        } finally {
            config(['shipping.owner.enabled' => false]);
        }
    });

    it('denies tenant management of included global zones but allows explicit global management', function (): void {
        config(['shipping.owner.enabled' => true, 'shipping.owner.include_global' => true]);

        $owner = User::factory()->create();
        $user = createUserWithPermissions(['shipping.zones.manage-rates']);
        $zone = new ShippingZone;

        try {
            OwnerContext::withOwner($owner, function () use ($user, $zone): void {
                expect(app(ShippingZonePolicy::class)->manageRates($user, $zone))->toBeFalse();
            });

            OwnerContext::withOwner(null, function () use ($user, $zone): void {
                expect(app(ShippingZonePolicy::class)->manageRates($user, $zone))->toBeTrue();
            });
        } finally {
            config(['shipping.owner.enabled' => false]);
        }
    });

    it('denies tenant mutation of included global returns but allows explicit global mutation', function (): void {
        config(['shipping.owner.enabled' => true, 'shipping.owner.include_global' => true]);

        $owner = User::factory()->create();
        $user = createUserWithPermissions(['shipping.returns.update']);
        $rma = returnForPolicy(RmaPending::class);

        try {
            OwnerContext::withOwner($owner, function () use ($user, $rma): void {
                expect(app(ReturnAuthorizationPolicy::class)->update($user, $rma))->toBeFalse();
            });

            OwnerContext::withOwner(null, function () use ($user, $rma): void {
                expect(app(ReturnAuthorizationPolicy::class)->update($user, $rma))->toBeTrue();
            });
        } finally {
            config(['shipping.owner.enabled' => false]);
        }
    });
});
