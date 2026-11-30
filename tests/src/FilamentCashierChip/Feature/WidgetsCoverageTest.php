<?php

declare(strict_types=1);

use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Features\Subscriptions\Models\SubscriptionItem;
use AIArmada\Commerce\Tests\FilamentCashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\FilamentCashierChip\TestCase;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentCashierChip\CustomerPortal\Pages\BillingDashboard;
use AIArmada\FilamentCashierChip\Resources\CustomerResource;
use AIArmada\FilamentCashierChip\Resources\SubscriptionResource;
use AIArmada\FilamentCashierChip\Widgets\ActiveSubscribersWidget;
use AIArmada\FilamentCashierChip\Widgets\AttentionRequiredWidget;
use AIArmada\FilamentCashierChip\Widgets\ChurnRateWidget;
use AIArmada\FilamentCashierChip\Widgets\MRRWidget;
use AIArmada\FilamentCashierChip\Widgets\RevenueChartWidget;
use AIArmada\FilamentCashierChip\Widgets\SubscriptionDistributionWidget;
use AIArmada\FilamentCashierChip\Widgets\TrialConversionsWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

uses(TestCase::class);

function filamentCashierChip_createSubscriptionWithItem(Model $owner, array $subscriptionAttributes = [], array $itemAttributes = []): Subscription
{
    /** @var Subscription $subscription */
    $subscription = OwnerContext::withOwner($owner, function () use ($owner, $subscriptionAttributes, $itemAttributes): Subscription {
        unset($subscriptionAttributes['user_id']);

        $subscription = new Subscription;
        $subscription->forceFill(array_merge([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'billable_type' => $owner->getMorphClass(),
            'billable_id' => (string) $owner->getKey(),
            'type' => 'default',
            'chip_id' => 'sub_' . Str::uuid()->toString(),
            'chip_status' => SubscriptionStatus::Active,
            'billing_interval' => 'month',
            'billing_interval_count' => 1,
            'quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $subscriptionAttributes));
        $subscription->save();

        $subscriptionItem = new SubscriptionItem;
        $subscriptionItem->forceFill(array_merge([
            'owner_type' => $owner->getMorphClass(),
            'owner_id' => (string) $owner->getKey(),
            'subscription_id' => $subscription->id,
            'chip_id' => 'item_' . Str::uuid()->toString(),
            'chip_price' => 'price_basic',
            'quantity' => 1,
            'unit_amount' => 10_00,
        ], $itemAttributes));
        $subscriptionItem->save();

        return $subscription;
    });

    return OwnerContext::withOwner($owner, fn (): Subscription => $subscription->refresh());
}

it('covers all dashboard widgets code paths', function (): void {
    $user = $this->createUser();

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Active,
        'created_at' => now()->subMonths(2),
    ], [
        'unit_amount' => 25_00,
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Active,
        'created_at' => now()->subDays(2),
        'coupon_id' => 'coupon_test',
        'coupon_discount' => 5_00,
    ], [
        'unit_amount' => 30_00,
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Trialing,
        'trial_ends_at' => now()->addDays(2),
        'created_at' => now()->subDays(7),
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::PastDue,
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Incomplete,
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Unpaid,
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Canceled,
        'ends_at' => now()->addDays(2),
    ]);

    filamentCashierChip_createSubscriptionWithItem($user, [
        'chip_status' => SubscriptionStatus::Active,
        'created_at' => now()->subMonths(1)->startOfMonth()->addDay(),
        'trial_ends_at' => now()->subMonth()->endOfMonth()->subDay(),
    ]);

    $statsWidgets = [
        ActiveSubscribersWidget::class,
        MRRWidget::class,
        ChurnRateWidget::class,
        TrialConversionsWidget::class,
        AttentionRequiredWidget::class,
    ];

    foreach ($statsWidgets as $widgetClass) {
        $widget = app($widgetClass);
        $method = new ReflectionMethod($widgetClass, 'getStats');

        $stats = $method->invoke($widget);

        expect($stats)->toBeArray();
        expect($stats)->not()->toBeEmpty();
        expect($stats[0])->toBeInstanceOf(Stat::class);
    }

    $mrrWidget = app(MRRWidget::class);
    $normalizeMethod = new ReflectionMethod(MRRWidget::class, 'normalizeToMonthly');
    expect($normalizeMethod->invoke($mrrWidget, 10_00, 'month', 1))->toBeInt();
    expect($normalizeMethod->invoke($mrrWidget, 10_00, 'week', 1))->toBeInt();
    expect($normalizeMethod->invoke($mrrWidget, 10_00, 'year', 1))->toBeInt();
    expect($normalizeMethod->invoke($mrrWidget, 10_00, 'unknown', 1))->toBeInt();

    $activeWidget = app(ActiveSubscribersWidget::class);
    $trendMethod = new ReflectionMethod(ActiveSubscribersWidget::class, 'calculateTrend');
    expect($trendMethod->invoke($activeWidget, 10, 5))->toBeArray();
    expect($trendMethod->invoke($activeWidget, 5, 10))->toBeArray();
    expect($trendMethod->invoke($activeWidget, 10, 10))->toBeArray();

    $churnWidget = app(ChurnRateWidget::class);
    $colorMethod = new ReflectionMethod(ChurnRateWidget::class, 'getChurnColor');
    expect($colorMethod->invoke($churnWidget, 1.0))->toBe('success');
    expect($colorMethod->invoke($churnWidget, 3.0))->toBe('warning');
    expect($colorMethod->invoke($churnWidget, 6.0))->toBe('danger');

    $chartWidgets = [
        RevenueChartWidget::class,
        SubscriptionDistributionWidget::class,
    ];

    foreach ($chartWidgets as $widgetClass) {
        $widget = app($widgetClass);
        $dataMethod = new ReflectionMethod($widgetClass, 'getData');
        $optionsMethod = new ReflectionMethod($widgetClass, 'getOptions');
        $typeMethod = new ReflectionMethod($widgetClass, 'getType');

        $data = $dataMethod->invoke($widget);
        $options = $optionsMethod->invoke($widget);
        $type = $typeMethod->invoke($widget);

        expect($data)->toBeArray()->and($data)->toHaveKeys(['datasets', 'labels']);
        expect($options)->toBeArray();
        expect($type)->toBeString();
    }

    $chartMethod = new ReflectionMethod(RevenueChartWidget::class, 'normalizeToMonthly');
    $revenueWidget = app(RevenueChartWidget::class);
    expect($chartMethod->invoke($revenueWidget, 10_00, 'day', 1))->toBeInt();
    expect($chartMethod->invoke($revenueWidget, 10_00, 'week', 1))->toBeInt();
    expect($chartMethod->invoke($revenueWidget, 10_00, 'month', 1))->toBeInt();
    expect($chartMethod->invoke($revenueWidget, 10_00, 'year', 1))->toBeInt();
    expect($chartMethod->invoke($revenueWidget, 10_00, 'unknown', 1))->toBeInt();

    $conversionWidget = app(TrialConversionsWidget::class);
    $trendDescriptionMethod = new ReflectionMethod(TrialConversionsWidget::class, 'getTrendDescription');
    expect($trendDescriptionMethod->invoke($conversionWidget, 10.0, 10.0))->toBeString();
    expect($trendDescriptionMethod->invoke($conversionWidget, 12.0, 10.0))->toBeString();
    expect($trendDescriptionMethod->invoke($conversionWidget, 8.0, 10.0))->toBeString();

    $attentionWidget = app(AttentionRequiredWidget::class);
    $descriptionMethod = new ReflectionMethod(AttentionRequiredWidget::class, 'buildDescription');
    expect($descriptionMethod->invoke($attentionWidget, 0, 0, 0, 0, 0))->toBe('All subscriptions healthy');
    expect($descriptionMethod->invoke($attentionWidget, 1, 2, 3, 4, 5))->toBeString();
});

it('scopes dashboard widget subscription queries to the current owner', function (): void {
    config()->set('cashier-chip.features.owner.enabled', true);
    config()->set('cashier-chip.features.owner.include_global', false);
    config()->set('cashier-chip.features.owner.auto_assign_on_create', true);

    $ownerA = $this->createUser([
        'email' => 'filament-cashier-chip-widget-owner-a@example.com',
    ]);

    $ownerB = $this->createUser([
        'email' => 'filament-cashier-chip-widget-owner-b@example.com',
    ]);

    filamentCashierChip_createSubscriptionWithItem($ownerA, [
        'chip_status' => SubscriptionStatus::Active,
    ]);

    filamentCashierChip_createSubscriptionWithItem($ownerB, [
        'chip_status' => SubscriptionStatus::Active,
    ]);

    $widget = app(ActiveSubscribersWidget::class);
    $activeSubscribersMethod = new ReflectionMethod(ActiveSubscribersWidget::class, 'getActiveSubscribersCount');

    OwnerContext::withOwner($ownerA, function () use ($activeSubscribersMethod, $widget): void {
        expect($activeSubscribersMethod->invoke($widget))->toBe(1);
    });

    OwnerContext::withOwner($ownerB, function () use ($activeSubscribersMethod, $widget): void {
        expect($activeSubscribersMethod->invoke($widget))->toBe(1);
    });

    expect(fn (): int => $activeSubscribersMethod->invoke($widget))
        ->toThrow(NoCurrentOwnerException::class);
});

it('denies the billing dashboard and all widgets without billing permissions', function (): void {
    $user = $this->createUser();
    $this->actingAs($user);
    config(['cashier-chip.features.owner.enabled' => true]);

    OwnerContext::withOwner($user, function (): void {
        expect(BillingDashboard::canAccess())->toBeFalse();

        foreach ([MRRWidget::class, ActiveSubscribersWidget::class, ChurnRateWidget::class, AttentionRequiredWidget::class, RevenueChartWidget::class, SubscriptionDistributionWidget::class, TrialConversionsWidget::class] as $widget) {
            expect($widget::canView())->toBeFalse();
        }
    });
});

it('allows read-only billing operators to view but not mutate subscriptions or customers', function (): void {
    $user = $this->createUser();
    $this->actingAs($user);
    $subscription = filamentCashierChip_createSubscriptionWithItem($user);

    Gate::define('cashier-chip.subscriptions.view', static fn (User $user): bool => true);
    Gate::define('cashier-chip.customers.view', static fn (User $user): bool => true);

    expect(SubscriptionResource::canView($subscription))->toBeTrue()
        ->and(SubscriptionResource::canCreate())->toBeFalse()
        ->and(SubscriptionResource::canEdit($subscription))->toBeFalse()
        ->and(SubscriptionResource::canDelete($subscription))->toBeFalse()
        ->and(CustomerResource::canView($user))->toBeTrue()
        ->and(CustomerResource::canCreate())->toBeFalse()
        ->and(CustomerResource::canEdit($user))->toBeFalse()
        ->and(CustomerResource::canDelete($user))->toBeFalse();
});
