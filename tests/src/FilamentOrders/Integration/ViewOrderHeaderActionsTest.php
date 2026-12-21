<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Commerce\Tests\FilamentOrders\Fixtures\TestOwner;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\FilamentOrders\Resources\OrderResource\Pages\ViewOrder;
use AIArmada\Orders\Contracts\FulfillmentHandler;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Orders\OrdersServiceProvider;
use AIArmada\Orders\States\PendingPayment;
use AIArmada\Orders\States\Processing;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema as FilamentSchema;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(FilamentTestCase::class);

beforeEach(function (): void {
    Schema::dropIfExists('test_owners');

    Schema::create('test_owners', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->timestamps();
    });

    config()->set('orders.owner.enabled', true);
    config()->set('orders.owner.include_global', true);
    config()->set('orders.owner.auto_assign_on_create', false);

    app()->instance(OwnerResolverInterface::class, new class implements OwnerResolverInterface
    {
        public function resolve(): ?RecordReference
        {
            return null;
        }
    });

    app()->register(OrdersServiceProvider::class);
});

afterEach(function (): void {
    Mockery::close();
});

function makeAuthedUser(TestOwner $owner): User
{
    app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private readonly ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $user = User::query()->create([
        'name' => 'QA',
        'email' => 'qa@example.com',
        'password' => bcrypt('password'),
    ]);

    foreach (['order.view', 'order.update', 'order.cancel'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    $user->givePermissionTo('order.view');
    $user->givePermissionTo('order.update');
    $user->givePermissionTo('order.cancel');

    $guard = Mockery::mock(Guard::class);
    $guard->shouldReceive('user')->andReturn($user);
    $guard->shouldReceive('id')->andReturn($user->getKey());

    Filament::shouldReceive('auth')->andReturn($guard);

    return $user;
}

it('evaluates ViewOrder header action authorization + visibility closures', function (): void {
    $owner = TestOwner::query()->create(['name' => 'Owner A']);

    makeAuthedUser($owner);

    $order = Order::query()->make([
        'status' => PendingPayment::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);
    $order->assignOwner($owner);
    $order->save();

    $page = new class extends ViewOrder
    {
        public function headerActions(): array
        {
            return $this->getHeaderActions();
        }
    };

    $actions = $page->headerActions();

    foreach ($actions as $action) {
        $action->record($order);
        $action->isHidden();
    }

    /** @var Action $confirmPayment */
    $confirmPayment = collect($actions)->firstWhere(fn ($action) => $action->getName() === 'confirm_payment');

    expect($confirmPayment)->not->toBeNull();
    expect($confirmPayment->record($order)->isVisible())->toBeTrue();
});

it('shows shipping for processing orders and respects the invoice download feature flag', function (): void {
    $owner = TestOwner::query()->create(['name' => 'Owner A']);

    makeAuthedUser($owner);

    $order = Order::query()->make([
        'status' => Processing::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
        'paid_at' => now(),
    ]);
    $order->assignOwner($owner);
    $order->save();

    $page = new class extends ViewOrder
    {
        public function headerActions(): array
        {
            return $this->getHeaderActions();
        }
    };

    $actions = collect($page->headerActions());

    /** @var Action $shipOrder */
    $shipOrder = $actions->firstWhere(fn ($action) => $action->getName() === 'ship_order');

    expect($shipOrder)->not->toBeNull();
    expect($shipOrder->record($order)->isVisible())->toBeTrue();

    /** @var Action $downloadInvoice */
    $downloadInvoice = $actions->firstWhere(fn ($action) => $action->getName() === 'download_invoice');

    expect($downloadInvoice)->not->toBeNull();

    config()->set('filament-orders.features.enable_invoice_download', true);
    expect($downloadInvoice->record($order)->isVisible())->toBeTrue();

    config()->set('filament-orders.features.enable_invoice_download', false);
    expect($downloadInvoice->record($order)->isVisible())->toBeFalse();
});

it('computes package unit options once in the ship_order carrier form and revalidates forged units on submit', function (bool $hasShippableComponents): void {
    $owner = TestOwner::query()->create(['name' => 'Owner A']);

    makeAuthedUser($owner);

    $handler = Mockery::mock(FulfillmentHandler::class);
    $handler->shouldReceive('availableCarriers')->andReturn(['jnt' => 'J&T Express']);
    if ($hasShippableComponents) {
        $handler->shouldNotReceive('createShipment');
    }
    app()->instance(FulfillmentHandler::class, $handler);

    $amount = $hasShippableComponents ? 10000 : 5000;
    $order = Order::query()->make([
        'status' => Processing::class,
        'currency' => 'MYR',
        'subtotal' => $amount,
        'grand_total' => $amount,
    ]);
    $order->assignOwner($owner);
    $order->save();

    $item = null;
    if ($hasShippableComponents) {
        $componentId = (string) Str::uuid();
        $item = OrderItem::query()->make([
            'order_id' => $order->getKey(),
            'name' => 'Starter Bundle',
            'quantity' => 2,
            'unit_price' => 5000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total' => 10000,
            'currency' => 'MYR',
            'metadata' => [
                'requires_shipping' => true,
                'components' => [
                    [
                        'product_id' => $componentId,
                        'variant_id' => null,
                        'inventoryable_type' => 'catalog-item',
                        'inventoryable_id' => $componentId,
                        'quantity' => 1,
                        'sku' => 'SKU-1',
                        'name' => 'Box',
                        'weight' => 100,
                        'dimensions' => null,
                        'requires_shipping' => true,
                        'tracks_inventory' => true,
                    ],
                ],
            ],
        ]);
        $item->assignOwner($owner);
        $item->save();
    }

    $page = new class extends ViewOrder
    {
        public function headerActions(): array
        {
            return $this->getHeaderActions();
        }

        public function refreshFormData(array $attributes): void {}
    };

    /** @var Action $shipOrder */
    $shipOrder = collect($page->headerActions())->firstWhere(fn ($action) => $action->getName() === 'ship_order');
    expect($shipOrder)->not->toBeNull();
    $shipOrder->record($order);

    $itemTable = (new OrderItem)->getTable();
    $orderItemSelects = 0;

    DB::listen(static function (object $query) use ($itemTable, &$orderItemSelects): void {
        $sql = mb_strtolower(mb_ltrim($query->sql));

        if (str_starts_with($sql, 'select') && str_contains($sql, $itemTable)) {
            $orderItemSelects++;
        }
    });

    $schema = $shipOrder->getSchema(FilamentSchema::make($page));
    $components = $schema?->getComponents(withHidden: true) ?? [];
    $packageUnits = collect($components)->first(
        static fn (mixed $component): bool => $component instanceof Select && $component->getName() === 'package_units'
    );

    $expectedOptions = $item instanceof OrderItem
        ? [
            $item->getKey() . ':1' => 'Starter Bundle / unit 1',
            $item->getKey() . ':2' => 'Starter Bundle / unit 2',
        ]
        : [];

    expect($packageUnits)->toBeInstanceOf(Select::class)
        ->and($packageUnits->isVisible())->toBe($hasShippableComponents)
        ->and($packageUnits->getOptions())->toBe($expectedOptions)
        ->and($orderItemSelects)->toBe(1);

    if (! $item instanceof OrderItem) {
        return;
    }

    $selectsBeforeAction = $orderItemSelects;
    $handlerFn = $shipOrder->getActionFunction();
    expect($handlerFn)->not->toBeNull();

    $handlerFn($order, [
        'carrier' => 'jnt',
        'service' => 'standard',
        'package_units' => [$item->getKey() . ':99'],
    ]);

    expect($orderItemSelects)->toBe($selectsBeforeAction + 1);
})->with([
    'shippable components' => [true],
    'no shippable components' => [false],
]);
