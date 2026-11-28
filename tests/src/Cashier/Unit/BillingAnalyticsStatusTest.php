<?php

declare(strict_types=1);

use AIArmada\Cashier\Queries\BillingAnalyticsQuery;
use AIArmada\Cashier\Support\SubscriptionStatus;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Cashier\Subscription;

uses(CashierTestCase::class);

beforeEach(function (): void {
    config()->set('cashier.gateways', [
        'stripe' => [
            'driver' => 'stripe',
            'label' => 'Stripe',
            'currency' => 'USD',
        ],
    ]);

    Schema::create('subscriptions', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->unsignedBigInteger('user_id');
        $table->string('type');
        $table->string('stripe_id')->nullable();
        $table->string('stripe_status');
        $table->string('stripe_price')->nullable();
        $table->integer('quantity')->nullable();
        $table->timestamp('trial_ends_at')->nullable();
        $table->timestamp('ends_at')->nullable();
        $table->timestamps();
    });

    Schema::create('subscription_items', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('subscription_id');
        $table->string('stripe_id')->nullable();
        $table->string('stripe_product')->nullable();
        $table->string('stripe_price')->nullable();
        $table->integer('quantity')->nullable();
        $table->integer('unit_amount')->nullable();
        $table->timestamps();
    });
});

function billingAnalyticsSubscription(string $id, string $status, array $overrides = []): Subscription
{
    return Subscription::query()->create(array_merge([
        'id' => $id,
        'user_id' => 1,
        'type' => 'default',
        'stripe_id' => 'sub_' . $id,
        'stripe_status' => $status,
        'stripe_price' => 'price_analytics',
        'quantity' => 1,
        'trial_ends_at' => null,
        'ends_at' => null,
    ], $overrides));
}

it('counts only active stripe statuses and never hydrates the default items relation', function (): void {
    billingAnalyticsSubscription('active', 'active');
    billingAnalyticsSubscription('trialing', 'trialing');
    billingAnalyticsSubscription('past_due', 'past_due');
    billingAnalyticsSubscription('unpaid', 'unpaid');
    billingAnalyticsSubscription('incomplete', 'incomplete');
    billingAnalyticsSubscription('expired', 'incomplete_expired');
    billingAnalyticsSubscription('unknown', 'mystery_status');
    billingAnalyticsSubscription('canceled', 'canceled');
    billingAnalyticsSubscription('canceled_grace', 'active', ['ends_at' => now()->addWeek()]);

    DB::enableQueryLog();
    $counts = app(BillingAnalyticsQuery::class)->activeCount();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($counts['count'])->toBe(3)
        ->and($counts['countByGateway']['stripe'])->toBe(3)
        ->and(collect($queries)->contains(fn (array $query): bool => str_contains($query['query'], 'subscription_items')))->toBeFalse();
});

it('normalizes unpaid, incomplete, expired and unknown statuses as non-active', function (): void {
    foreach (['unpaid', 'incomplete', 'incomplete_expired', 'mystery'] as $status) {
        $model = new Subscription([
            'id' => 'sub_' . $status,
            'stripe_status' => $status,
            'ends_at' => null,
            'trial_ends_at' => null,
        ]);

        expect(UnifiedSubscription::statusForModel('stripe', $model))->not->toBe(SubscriptionStatus::Active);
    }

    $unpaid = new Subscription(['stripe_status' => 'unpaid']);
    $unknown = new Subscription(['stripe_status' => 'mystery']);

    expect(UnifiedSubscription::statusForModel('stripe', $unpaid))->toBe(SubscriptionStatus::Unpaid)
        ->and(UnifiedSubscription::statusForModel('stripe', $unknown))->toBe(SubscriptionStatus::Unknown);
});

it('keeps chip past due subscriptions out of active counts even when provider deactivation is disabled', function (): void {
    $subscription = new AIArmada\CashierChip\Features\Subscriptions\Models\Subscription([
        'chip_status' => AIArmada\CashierChip\Enums\SubscriptionStatus::PastDue,
        'ends_at' => null,
        'trial_ends_at' => null,
    ]);

    expect(UnifiedSubscription::statusForModel('chip', $subscription))->toBe(SubscriptionStatus::PastDue)
        ->and(UnifiedSubscription::isActiveModel('chip', $subscription))->toBeFalse();
});
