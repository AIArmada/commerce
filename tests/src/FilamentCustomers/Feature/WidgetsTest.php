<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Features\Identity\Actions\SaveCustomerDetails;
use AIArmada\Customers\Models\Customer;
use AIArmada\FilamentCustomers\Widgets\CustomerStatsWidget;
use AIArmada\FilamentCustomers\Widgets\RecentCustomersWidget;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

if (! function_exists('filamentCustomers_makeOwner')) {
    function filamentCustomers_makeOwner(string $id): Model
    {
        return User::factory()->create(['id' => $id]);
    }
}

beforeEach(function (): void {
    Customer::query()->delete();
});

it('CustomerStatsWidget is owner-scoped for counts and aggregates', function (): void {
    Carbon::setTestNow(Carbon::parse('2025-01-15 12:00:00'));

    $ownerA = filamentCustomers_makeOwner('00000000-0000-0000-0000-00000000000a');
    $ownerB = filamentCustomers_makeOwner('00000000-0000-0000-0000-00000000000b');

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(private readonly Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    $saveCustomer = app(SaveCustomerDetails::class);

    OwnerContext::withOwner($ownerA, fn (): Customer => $saveCustomer->create([
        'first_name' => 'A1',
        'last_name' => 'User',
        'status' => 'active',
        'accepts_marketing' => true,
    ]));

    OwnerContext::withOwner($ownerA, fn (): Customer => $saveCustomer->create([
        'first_name' => 'A2',
        'last_name' => 'User',
        'status' => 'inactive',
        'accepts_marketing' => false,
    ]));

    OwnerContext::withOwner($ownerB, fn (): Customer => $saveCustomer->create([
        'first_name' => 'B1',
        'last_name' => 'User',
        'status' => 'active',
        'accepts_marketing' => true,
    ]));

    OwnerContext::withOwner(null, fn (): Customer => $saveCustomer->create([
        'first_name' => 'Global',
        'last_name' => 'User',
        'status' => 'active',
        'accepts_marketing' => true,
    ]));

    $widget = new CustomerStatsWidget;

    $stats = (function () use ($widget): array {
        $method = new ReflectionMethod($widget, 'getStats');

        /** @var array<int, Stat> $result */
        $result = $method->invoke($widget);

        return $result;
    })();

    $values = collect($stats)->mapWithKeys(fn (Stat $stat): array => [$stat->getLabel() => $stat->getValue()]);

    expect($values->all())->toBe([
        'Total Customers' => '2',
        'New This Month' => '2',
        'Active Customers' => '1',
        'Marketing Opt-In' => '1',
    ]);
});

it('RecentCustomersWidget query is owner-scoped', function (): void {
    $ownerA = filamentCustomers_makeOwner('00000000-0000-0000-0000-00000000000a');
    $ownerB = filamentCustomers_makeOwner('00000000-0000-0000-0000-00000000000b');

    app()->bind(OwnerResolverInterface::class, fn (): OwnerResolverInterface => new class($ownerA) implements OwnerResolverInterface
    {
        public function __construct(private readonly Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });

    OwnerContext::withOwner($ownerA, fn (): Customer => Customer::query()->create([
        'first_name' => 'A',
        'last_name' => 'High',
        'status' => 'active',
        'accepts_marketing' => true,
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ]));

    OwnerContext::withOwner($ownerB, fn (): Customer => Customer::query()->create([
        'first_name' => 'B',
        'last_name' => 'High',
        'status' => 'active',
        'accepts_marketing' => true,
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ]));

    $widget = new RecentCustomersWidget;
    $tableLivewire = Mockery::mock(HasTable::class);

    $table = $widget->table(Table::make($tableLivewire));

    $query = (function () use ($table) {
        $method = new ReflectionMethod($table, 'getQuery');

        return $method->invoke($table);
    })();

    $names = $query->pluck('first_name')->all();
    expect($names)->toEqual(['A']);
});
