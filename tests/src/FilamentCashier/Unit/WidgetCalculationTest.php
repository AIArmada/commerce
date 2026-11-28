<?php

declare(strict_types=1);

use AIArmada\Cashier\CashierServiceProvider;
use AIArmada\Cashier\Queries\BillingAnalyticsQuery;
use AIArmada\Cashier\Support\BillingCurrency;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\CashierChipServiceProvider;
use AIArmada\CashierChip\Enums\SubscriptionStatus as ChipSubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription as ChipSubscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem as ChipSubscriptionItem;
use AIArmada\Commerce\Tests\FilamentCashier\Fixtures\ChipBillableUser;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCashier\Widgets\GatewayComparisonWidget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    app()->register(CashierServiceProvider::class);
    app()->register(CashierChipServiceProvider::class);

    config()->set('filament-cashier.currency.base', 'MYR');
    config()->set('cashier.gateways', [
        'chip' => [
            'driver' => 'chip',
            'label' => 'CHIP',
            'icon' => 'heroicon-o-cube',
            'color' => 'emerald',
            'dashboard_url' => 'https://gate.chip-in.asia',
        ],
    ]);

    CashierChip::useSubscriptionModel(ChipSubscription::class);
    CashierChip::useSubscriptionItemModel(ChipSubscriptionItem::class);
});

function createChipSubscriptionWithAmount(array $overrides, int $unitAmount): ChipSubscription
{
    $billable = ChipBillableUser::query()->create([
        'name' => 'Widget User',
        'email' => 'widget-' . Str::uuid() . '@example.com',
        'password' => bcrypt('secret'),
    ]);

    $billable->linkChipCustomerToOwner(OwnerContext::resolve());

    $subscription = ChipSubscription::query()->create(array_merge([
        'id' => (string) Str::uuid(),
        'billable_type' => $billable->getMorphClass(),
        'billable_id' => (string) $billable->getKey(),
        'type' => 'default',
        'chip_id' => 'sub_' . Str::random(8),
        'chip_status' => ChipSubscriptionStatus::Active,
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
        'ends_at' => null,
    ], $overrides));

    $item = new ChipSubscriptionItem([
        'subscription_id' => $subscription->getKey(),
        'chip_product' => 'prod_widget',
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
    ]);
    $item->chip_id = 'si_' . Str::random(8);
    $item->unit_amount = $unitAmount;
    $item->save();

    if (array_key_exists('created_at', $overrides)) {
        ChipSubscription::query()->whereKey($subscription->getKey())->update([
            'created_at' => $overrides['created_at'],
        ]);
    }

    return $subscription->fresh();
}

it('converts foreign currency amounts through the base rate', function (): void {
    $rates = ['MYR' => 4.70, 'USD' => 1.00];

    expect(BillingCurrency::convert(10000, 'USD', 'MYR', $rates))->toBe(47000)
        ->and(BillingCurrency::convert(47000, 'MYR', 'USD', $rates))->toBe(10000)
        ->and(BillingCurrency::convert(10000, 'MYR', 'MYR', $rates))->toBe(10000)
        ->and(BillingCurrency::convert(10000, 'EUR', 'MYR', $rates))->toBe(0)
        ->and(BillingCurrency::convert(10000, 'USD', 'MYR', ['MYR' => 4.70, 'USD' => 0]))->toBe(0);
});

it('buckets six months of revenue in a single scan per gateway', function (): void {
    $twoMonthsAgo = now()->subMonths(2)->startOfMonth()->addDay();
    $thisMonth = now()->startOfMonth()->addDay();

    if ($thisMonth->isFuture()) {
        $thisMonth = now();
    }

    createChipSubscriptionWithAmount(['created_at' => $twoMonthsAgo], 1000);
    createChipSubscriptionWithAmount(['created_at' => $thisMonth], 2500);
    createChipSubscriptionWithAmount([
        'created_at' => $thisMonth,
        'ends_at' => now()->endOfMonth(),
    ], 9999);

    $method = new ReflectionMethod(GatewayComparisonWidget::class, 'getData');

    DB::enableQueryLog();
    $data = $method->invoke(app(GatewayComparisonWidget::class));
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $scanQueries = array_values(array_filter(
        $queries,
        fn (array $query): bool => str_contains($query['query'], 'cashier_chip_subscriptions')
            && ! str_contains($query['query'], 'subscription_items'),
    ));

    expect($scanQueries)->toHaveCount(1);

    $series = $data['datasets'][0]['data'];

    expect($series)->toHaveCount(6)
        ->and($series[3])->toBe(10.0)
        ->and($series[5])->toBe(25.0)
        ->and(array_sum($series))->toBe(35.0);
});

it('converts zero-decimal currencies without assuming cents', function (): void {
    expect(BillingCurrency::convert(1500, 'JPY', 'USD', ['JPY' => 150, 'USD' => 1]))->toBe(1000)
        ->and(BillingCurrency::major(1500, 'JPY'))->toBe(1500.0);
});

it('counts active subscribers without hydrating subscription items', function (): void {
    createChipSubscriptionWithAmount(['chip_status' => ChipSubscriptionStatus::Active], 1000);
    createChipSubscriptionWithAmount([
        'chip_status' => ChipSubscriptionStatus::Active,
        'trial_ends_at' => now()->addDays(5),
    ], 1000);
    createChipSubscriptionWithAmount([
        'chip_status' => ChipSubscriptionStatus::Canceled,
        'ends_at' => now()->addDays(5),
    ], 1000);
    createChipSubscriptionWithAmount(['chip_status' => ChipSubscriptionStatus::PastDue], 1000);
    createChipSubscriptionWithAmount([
        'chip_status' => ChipSubscriptionStatus::Active,
        'ends_at' => now()->subDay(),
    ], 1000);

    $query = app(BillingAnalyticsQuery::class);

    DB::enableQueryLog();
    $counts = $query->activeCount();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($counts['count'])->toBe($query->activeSummary()['count'])
        ->and($counts['count'])->toBe(3)
        ->and(collect($queries)->contains(fn (array $query): bool => str_contains($query['query'], 'cashier_chip_subscription_items')))->toBeFalse();
});

it('recomputes the active summary against the current owner context on each call', function (): void {
    createChipSubscriptionWithAmount(['chip_status' => ChipSubscriptionStatus::Active], 1000);

    $query = app(BillingAnalyticsQuery::class);

    $first = $query->activeSummary();

    DB::enableQueryLog();
    $second = $query->activeSummary();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($first['count'])->toBe(1)
        ->and($second['count'])->toBe(1)
        ->and($queries)->not->toBeEmpty();
});

it('normalizes currency codes and rates before aggregating', function (): void {
    expect(BillingCurrency::total(['usd' => 10000], 'myr', true, ['usd' => 1.0, 'myr' => 4.7]))->toBe(47000)
        ->and(BillingCurrency::total(['USD' => 10000, 'usd' => 5000], 'MYR', true, ['USD' => 1.0, 'MYR' => 4.7]))->toBe(70500);
});

it('uses the configured chip currency instead of a hardcoded default', function (): void {
    config()->set('cashier.gateways.chip.currency', 'usd');

    $subscription = new ChipSubscription([
        'id' => (string) Str::uuid(),
        'billable_type' => ChipBillableUser::class,
        'billable_id' => '1',
        'type' => 'default',
        'chip_id' => 'sub_currency',
        'chip_status' => ChipSubscriptionStatus::Active,
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
    ]);

    expect(UnifiedSubscription::fromChip($subscription)->currency)->toBe('USD');
});

it('falls back to the shared currency when the provider currency is blank', function (): void {
    config()->set('cashier.gateways.chip.currency', '   ');
    config()->set('cashier.currency', 'myr');

    $subscription = new ChipSubscription([
        'id' => (string) Str::uuid(),
        'billable_type' => ChipBillableUser::class,
        'billable_id' => '1',
        'type' => 'default',
        'chip_id' => 'sub_blank_currency',
        'chip_status' => ChipSubscriptionStatus::Active,
        'chip_price' => 'price_basic_monthly',
        'quantity' => 1,
        'billing_interval' => 'month',
        'billing_interval_count' => 1,
    ]);

    expect(UnifiedSubscription::fromChip($subscription)->currency)->toBe('MYR');
});
