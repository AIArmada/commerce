<?php

declare(strict_types=1);

use AIArmada\Cart\Cart;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Orders\Events\OrderFulfillmentRequired;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\States\Processing;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Exceptions\BulkTransferSizeExceededException;
use AIArmada\Ticketing\Features\Passes\Actions\BulkTransferPassesAction;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassesForOrderAction;
use AIArmada\Ticketing\Features\Passes\Actions\TransferPassToHolderAction;
use AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\IssuePassesOnFulfillment;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;
use AIArmada\Ticketing\Features\Passes\Models\PassTransfer;
use AIArmada\Ticketing\Features\Passes\Persistence\PassIssuer;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AddTicketTypeToCartAction;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Support\HolderAttributesValidator;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Cart\InMemoryStorage;

function auditTicketingType(): TicketType
{
    $host = TicketType::factory()->forHost(ticketingHost())->create();

    return TicketType::factory()->forHost(ticketingHost())->create([
        'ticketable_type' => TicketType::class,
        'ticketable_id' => $host->getKey(),
        'status' => 'active',
        'visibility' => 'public',
        'price' => 5000,
        'currency' => 'USD',
    ]);
}

function auditTicketingOrder(int $quantity, array $options = []): Order
{
    $ticketType = auditTicketingType();
    $order = Order::create([
        'order_number' => 'ORD-AUDIT-' . mb_strtoupper(fake()->bothify('??####')),
        'status' => Processing::class,
        'currency' => 'USD',
        'subtotal' => 5000 * $quantity,
        'grand_total' => 5000 * $quantity,
    ]);

    OrderItem::create([
        'order_id' => $order->getKey(),
        'purchasable_type' => TicketType::class,
        'purchasable_id' => $ticketType->getKey(),
        'name' => 'Audit Ticket',
        'quantity' => $quantity,
        'unit_price' => 5000,
        'total' => 5000 * $quantity,
        'options' => $options,
    ]);

    return $order->fresh();
}

it('delivers issued passes through the bound delivery service after commit', function (): void {
    $captured = [];
    $delivery = Mockery::mock(PassDeliveryServiceInterface::class);
    $delivery->shouldReceive('deliverMany')
        ->once()
        ->withArgs(function (array $passIds) use (&$captured): bool {
            $captured = $passIds;

            return true;
        });
    app()->instance(PassDeliveryServiceInterface::class, $delivery);

    $ticketType = auditTicketingType();
    $passes = app(IssuePassesAction::class)->handle(new PassIssuanceContext(
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 2,
        holderAttributes: [
            ['name' => 'One', 'email' => 'one@example.com'],
            ['name' => 'Two', 'email' => 'two@example.com'],
        ],
    ));

    expect($captured)->toEqualCanonicalizing($passes->modelKeys());

    Mockery::close();
});

it('rejects bulk transfer requests that reuse a persisted holder from another pass', function (): void {
    $source = Pass::factory()->forHost(ticketingHost())->create();
    $target = Pass::factory()->forHost(ticketingHost())->create();
    $holder = PassHolder::factory()->create(['pass_id' => $source->getKey()]);
    $holderCount = PassHolder::query()->count();

    expect(fn () => app(BulkTransferPassesAction::class)->handle(
        [(string) $target->getKey()],
        $holder,
    ))->toThrow(InvalidArgumentException::class, 'different pass');

    expect(PassHolder::query()->count())->toBe($holderCount)
        ->and(PassTransfer::query()->where('pass_id', $target->getKey())->count())->toBe(0);
});

it('enforces the issuance quantity cap while adding ticket types to a cart', function (): void {
    config()->set('ticketing.issuance.max_quantity', 2);
    $ticketType = auditTicketingType();
    $cart = new Cart(new InMemoryStorage, 'audit-cap-' . uniqid());

    expect(fn () => app(AddTicketTypeToCartAction::class)->handle($cart, $ticketType, 3))
        ->toThrow(InvalidArgumentException::class, 'Maximum quantity');
});

it('chunks fulfillment issuance and keeps participant mapping aligned', function (): void {
    config()->set('ticketing.issuance.max_quantity', 2);
    $participants = [
        ['name' => 'P1', 'email' => 'p1@example.com'],
        ['name' => 'P2', 'email' => 'p2@example.com'],
        ['name' => 'P3', 'email' => 'p3@example.com'],
        ['name' => 'P4', 'email' => 'p4@example.com'],
        ['name' => 'P5', 'email' => 'p5@example.com'],
    ];
    $order = auditTicketingOrder(5, ['participants' => $participants]);

    app(IssuePassesOnFulfillment::class)->handle(
        new OrderFulfillmentRequired($order, 'txn-audit-chunk', 'stripe')
    );

    $passes = Pass::query()->withoutOwnerScope()->where('metadata->order_id', (string) $order->getKey())->get();

    expect($passes)->toHaveCount(5)
        ->and(PassHolder::query()->whereIn('pass_id', $passes->modelKeys())->pluck('name')->sort()->values()->all())
        ->toBe(['P1', 'P2', 'P3', 'P4', 'P5']);
});

it('reconciles required bundles when cart lines are updated or removed', function (): void {
    config()->set('cart.events', true);
    $product = Product::create([
        'name' => 'Audit Bundle Product',
        'slug' => 'audit-bundle-product',
        'price' => 1000,
        'currency' => 'USD',
        'status' => ProductStatus::Active,
        'tracks_inventory' => false,
    ]);
    $variant = $product->variants()->create([
        'name' => 'Default',
        'sku' => 'AUDIT-BUNDLE',
        'price' => 1200,
        'is_enabled' => true,
    ]);
    $ticketType = auditTicketingType();
    $bundle = $ticketType->bundleProducts()->create([
        'product_type' => Product::class,
        'product_id' => $product->getKey(),
        'variant_type' => Variant::class,
        'variant_id' => $variant->getKey(),
        'quantity' => 2,
        'inclusion_mode' => 'required',
    ]);
    $cart = new Cart(
        storage: new InMemoryStorage,
        identifier: 'audit-bundle-' . uniqid(),
        events: app('events'),
    );
    $action = app(AddTicketTypeToCartAction::class);
    $lineId = sprintf('ticket-bundle:%s:%s:%s:%s', $ticketType->getKey(), $bundle->getKey(), Variant::class, $variant->getKey());

    $action->handle($cart, $ticketType, 1);
    expect($cart->get($lineId)?->quantity)->toBe(2);

    $cart->update($ticketType->getKey(), ['quantity' => ['value' => 3]]);
    expect($cart->get($lineId)?->quantity)->toBe(6);

    $cart->remove($lineId);
    expect($cart->get($lineId)?->quantity)->toBe(6);

    $cart->remove($ticketType->getKey());
    expect($cart->get($lineId))->toBeNull();
});

it('revokes large order pass sets across bounded chunks', function (): void {
    $ticketType = auditTicketingType();
    $orderId = (string) fake()->uuid();
    $ids = app(PassIssuer::class)->issuePassesFor(new PassIssuanceContext(
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 105,
        metadata: ['order_id' => $orderId],
    ));

    expect($ids)->toHaveCount(105);

    $revoked = app(RevokePassesForOrderAction::class)->handle($orderId, 'Audit chunk');

    expect($revoked)->toBe(105)
        ->and(Pass::query()->withoutOwnerScope()->whereKey($ids)->where('status', 'revoked')->count())->toBe(105);
});

it('casts string bulk transfer limits before throwing the size exception', function (): void {
    config()->set('ticketing.transfers.bulk_max_size', '2');

    try {
        app(BulkTransferPassesAction::class)->handle(['one', 'two', 'three'], null);
        $this->fail('Expected bulk transfer size exception.');
    } catch (BulkTransferSizeExceededException $exception) {
        expect($exception->maxSize)->toBe(2)
            ->and($exception->actualSize)->toBe(3);
    }
});

it('rejects integer holder ids and accepts uuid holder ids', function (): void {
    $user = User::factory()->create();

    expect(fn () => HolderAttributesValidator::validateAttributes([
        'holder_type' => $user->getMorphClass(),
        'holder_id' => 123,
    ]))->toThrow(InvalidArgumentException::class, 'UUID');

    expect(fn () => HolderAttributesValidator::validateAttributes([
        'holder_type' => $user->getMorphClass(),
        'holder_id' => (string) $user->getKey(),
    ]))->not->toThrow(InvalidArgumentException::class);
});

it('uses configured custom owner columns across issuance, transfer, and deletion', function (): void {
    $tables = [
        'ticket_types',
        'ticket_passes',
        'ticket_pass_holders',
        'ticket_pass_transfers',
    ];

    foreach ($tables as $table) {
        Schema::table($table, function ($table): void {
            $table->nullableUuidMorphs('tenant');
        });
    }

    config()->set('ticketing.owner.enabled', true);
    config()->set('ticketing.owner.include_global', false);
    config()->set('ticketing.owner.auto_assign_on_create', true);
    config()->set('ticketing.owner.owner_type_column', 'tenant_type');
    config()->set('ticketing.owner.owner_id_column', 'tenant_id');

    try {
        $owner = User::factory()->create();
        $ticketType = OwnerContext::withOwner($owner, fn (): TicketType => auditTicketingType());

        $passes = OwnerContext::withOwner($owner, fn () => app(IssuePassesAction::class)->handle(new PassIssuanceContext(
            ticketTypeId: (string) $ticketType->getKey(),
            quantity: 1,
            holderAttributes: [['name' => 'Tenant Holder', 'email' => 'tenant-holder@example.com']],
        )));

        $pass = $passes->firstOrFail();
        expect($pass->getAttribute('tenant_type'))->toBe($owner->getMorphClass())
            ->and((string) $pass->getAttribute('tenant_id'))->toBe((string) $owner->getKey());

        $holder = PassHolder::query()->withoutOwnerScope()->where('pass_id', $pass->getKey())->sole();
        expect($holder->getAttribute('tenant_type'))->toBe($owner->getMorphClass())
            ->and((string) $holder->getAttribute('tenant_id'))->toBe((string) $owner->getKey());

        $newHolder = OwnerContext::withOwner($owner, fn (): PassHolder => app(TransferPassToHolderAction::class)->handle(
            $pass,
            PassHolder::factory()->make(['name' => 'Next Holder', 'email' => 'next-holder@example.com']),
        ));

        expect($newHolder->getAttribute('tenant_type'))->toBe($owner->getMorphClass())
            ->and((string) $newHolder->getAttribute('tenant_id'))->toBe((string) $owner->getKey());

        OwnerContext::withOwner($owner, function () use ($pass): void {
            expect($pass->delete())->toBeTrue();
        });

        expect(Pass::query()->withoutOwnerScope()->whereKey($pass->getKey())->exists())->toBeFalse()
            ->and(PassHolder::query()->withoutOwnerScope()->where('pass_id', $pass->getKey())->count())->toBe(0);
    } finally {
        config()->set('ticketing.owner.owner_type_column', 'owner_type');
        config()->set('ticketing.owner.owner_id_column', 'owner_id');

        foreach ($tables as $table) {
            Schema::table($table, function ($table): void {
                $table->dropColumn(['tenant_type', 'tenant_id']);
            });
        }
    }
});

it('rolls back pass deletion when a deleted listener fails', function (): void {
    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $holder = PassHolder::factory()->create(['pass_id' => $pass->getKey()]);
    $transfer = PassTransfer::factory()->create(['pass_id' => $pass->getKey()]);

    Pass::deleted(static function (): never {
        throw new RuntimeException('Simulated deletion failure.');
    });

    expect(fn () => $pass->delete())->toThrow(RuntimeException::class, 'Simulated deletion failure.')
        ->and(Pass::query()->whereKey($pass->getKey())->exists())->toBeTrue()
        ->and(PassHolder::query()->whereKey($holder->getKey())->exists())->toBeTrue()
        ->and(PassTransfer::query()->whereKey($transfer->getKey())->exists())->toBeTrue();
});

it('does not remove pass dependents when deletion is vetoed', function (): void {
    $reservations = Mockery::mock(ReservationsApi::class);
    $reservations->shouldNotReceive('releaseAllocations');
    app()->instance(ReservationsApi::class, $reservations);

    $pass = Pass::factory()->forHost(ticketingHost())->create();
    $holder = PassHolder::factory()->create(['pass_id' => $pass->getKey()]);
    $transfer = PassTransfer::factory()->create(['pass_id' => $pass->getKey()]);

    Pass::deleting(static fn (): bool => false);

    try {
        expect($pass->delete())->toBeFalse()
            ->and(Pass::query()->whereKey($pass->getKey())->exists())->toBeTrue()
            ->and(PassHolder::query()->whereKey($holder->getKey())->exists())->toBeTrue()
            ->and(PassTransfer::query()->whereKey($transfer->getKey())->exists())->toBeTrue();
    } finally {
        Mockery::close();
    }
});
