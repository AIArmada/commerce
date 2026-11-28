<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Contracts\GatewayContract;
use AIArmada\Cashier\Contracts\PaymentMethodContract;
use AIArmada\Cashier\Contracts\SubscriptionBuilderContract;
use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages\CreateSubscription;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Schemas\SubscriptionForm;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\TranslatableContentDriver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);
    config()->set('cashier.gateways', [
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);
});

afterEach(function (): void {
    Mockery::close();
});

if (! function_exists('filamentCashier_invokeProtectedMethod')) {
    function filamentCashier_invokeProtectedMethod(object $object, string $method, array $arguments = []): mixed
    {
        $reflection = new ReflectionMethod($object, $method);

        return $reflection->invokeArgs($object, $arguments);
    }
}

it('builds customer options, plans, payment methods, and can create a subscription via the unified cashier facade', function (): void {
    config()->set('cashier.models.billable', ChipBillableUser::class);

    $user = ChipBillableUser::query()->create([
        'name' => 'Portal User',
        'email' => 'portal@example.com',
        'password' => bcrypt('secret'),
    ]);

    // Ensure customer options are generated within the correct owner context.
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($user));
    Auth::guard()->setUser($user);

    $page = app(CreateSubscription::class);

    $livewire = new class extends Component implements HasSchemas
    {
        public function makeFilamentTranslatableContentDriver(): ?TranslatableContentDriver
        {
            return null;
        }

        public function getOldSchemaState(string $statePath): mixed
        {
            return null;
        }

        public function getSchemaComponent(
            string $key,
            bool $withHidden = false,
            array $skipComponentsChildContainersWhileSearching = [],
        ): Filament\Schemas\Components\Component | Action | ActionGroup | null {
            return null;
        }

        public function getSchema(string $name): ?Schema
        {
            return null;
        }

        public function currentlyValidatingSchema(?Schema $schema): void {}

        public function getDefaultTestingSchemaName(): ?string
        {
            return null;
        }
    };

    $schema = Schema::make($livewire);
    expect($page->form($schema))->toBeInstanceOf(Schema::class);

    $customerOptions = SubscriptionForm::getCustomerOptions();
    expect($customerOptions)->toBeArray()->toHaveKey((string) $user->getKey());

    expect(SubscriptionForm::getPlansForGateway(null))->toBe([])
        ->and(SubscriptionForm::getPlansForGateway('chip'))->toBe([]);

    CashierChip::useSubscriptionModel(ChipSubscription::class);

    config()->set('cashier.gateways.chip.plans', [
        'plan_a' => 'Plan A',
        'plan_b' => 'Plan B',
    ]);

    $plans = SubscriptionForm::getPlansForGateway('chip');
    expect($plans)->toBeArray()->toHaveKey('plan_a')->toHaveKey('plan_b');

    $paymentMethods = SubscriptionForm::getPaymentMethodsForBillable((string) $user->getKey(), 'chip');
    expect($paymentMethods)->toBeArray()->toHaveKey('chip_pm_1')->toHaveKey('chip_pm_2');

    $gateway = Mockery::mock(GatewayContract::class);
    $builder = Mockery::mock(SubscriptionBuilderContract::class);
    $subscription = Mockery::mock(SubscriptionContract::class);

    Cashier::shouldReceive('supportedGateways')->andReturn(['chip']);
    Cashier::shouldReceive('gateway')->with('chip')->times(3)->andReturn($gateway);
    $method = Mockery::mock(PaymentMethodContract::class);
    $method->shouldReceive('gateway')->andReturn('chip');
    $method->shouldReceive('id')->andReturn('chip_pm_1');
    $gateway->shouldReceive('findPaymentMethod')->once()->with(Mockery::type(ChipBillableUser::class), 'chip_pm_1')->andReturn($method);

    $gateway
        ->shouldReceive('newSubscription')
        ->twice()
        ->with(Mockery::type(ChipBillableUser::class), 'default', 'plan_a')
        ->andReturn($builder);

    $builder->shouldReceive('quantity')->once()->with(3)->andReturnSelf();
    $builder->shouldReceive('trialDays')->once()->with(7)->andReturnSelf();
    $builder->shouldReceive('create')->once()->with('chip_pm_1')->andReturn($subscription);
    $builder->shouldReceive('create')->once()->withNoArgs()->andReturn($subscription);

    $created = filamentCashier_invokeProtectedMethod($page, 'handleRecordCreation', [[
        'billable_id' => $user->getKey(),
        'gateway' => 'chip',
        'type' => 'default',
        'plan_id' => 'plan_a',
        'quantity' => 3,
        'has_trial' => true,
        'trial_days' => 7,
        'payment_method' => ' chip_pm_1 ',
    ]]);

    expect($created)->toBeInstanceOf(ChipBillableUser::class);

    $createdWithoutPaymentMethod = filamentCashier_invokeProtectedMethod($page, 'handleRecordCreation', [[
        'billable_id' => $user->getKey(),
        'gateway' => 'chip',
        'type' => 'default',
        'plan_id' => 'plan_a',
        'quantity' => 1,
        'has_trial' => false,
        'trial_days' => 14,
        'payment_method' => null,
    ]]);

    expect($createdWithoutPaymentMethod)->toBeInstanceOf(ChipBillableUser::class);

    $dataProperty = new ReflectionProperty($page, 'data');
    $dataProperty->setValue($page, ['gateway' => 'chip']);

    $notification = filamentCashier_invokeProtectedMethod($page, 'getCreatedNotification');
    expect($notification)->toBeInstanceOf(Notification::class);
});

it('rejects creating a subscription with an inaccessible payment method id', function (): void {
    config()->set('cashier.models.billable', ChipBillableUser::class);

    CashierChip::useSubscriptionModel(ChipSubscription::class);

    $user = ChipBillableUser::query()->create([
        'name' => 'Portal User 2',
        'email' => 'portal2@example.com',
        'password' => bcrypt('secret'),
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($user));
    Auth::guard()->setUser($user);

    $gateway = Mockery::mock(GatewayContract::class);
    $builder = Mockery::mock(SubscriptionBuilderContract::class);

    Cashier::shouldReceive('supportedGateways')->andReturn(['chip']);
    Cashier::shouldReceive('gateway')->with('chip')->once()->andReturn($gateway);

    $gateway->shouldReceive('findPaymentMethod')->once()->with(Mockery::type(ChipBillableUser::class), 'chip_pm_not_owned')->andReturnNull();
    $gateway->shouldNotReceive('newSubscription');

    $builder->shouldNotReceive('create');

    $page = app(CreateSubscription::class);

    expect(fn () => filamentCashier_invokeProtectedMethod($page, 'handleRecordCreation', [[
        'billable_id' => $user->getKey(),
        'gateway' => 'chip',
        'type' => 'default',
        'plan_id' => 'plan_a',
        'quantity' => 1,
        'has_trial' => false,
        'trial_days' => 14,
        'payment_method' => 'chip_pm_not_owned',
    ]]))->toThrow(AuthorizationException::class, 'Selected payment method is not accessible.');
});

it('rejects creating a subscription for another billable under the default policy', function (): void {
    config()->set('cashier.models.billable', ChipBillableUser::class);

    CashierChip::useSubscriptionModel(ChipSubscription::class);

    $actor = ChipBillableUser::query()->create([
        'name' => 'Actor User',
        'email' => 'actor-create@example.com',
        'password' => bcrypt('secret'),
    ]);

    $other = ChipBillableUser::query()->create([
        'name' => 'Other User',
        'email' => 'other-create@example.com',
        'password' => bcrypt('secret'),
    ]);

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($actor));
    Auth::guard()->setUser($actor);

    $page = app(CreateSubscription::class);

    expect(fn () => filamentCashier_invokeProtectedMethod($page, 'handleRecordCreation', [[
        'billable_id' => $other->getKey(),
        'gateway' => 'chip',
        'type' => 'default',
        'plan_id' => 'plan_a',
        'quantity' => 1,
    ]]))->toThrow(AuthorizationException::class, 'Selected customer is not accessible.');
});
