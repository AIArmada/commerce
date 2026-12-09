<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Widgets\PayoutQueueWidget;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Widgets\UplineVisualizationWidget;
use Illuminate\Support\Str;

beforeEach(function (): void {
    AffiliateFraudSignal::query()->delete();
    AffiliatePayout::query()->delete();
    AffiliateConversion::query()->delete();
    Affiliate::query()->delete();
});

it('PayoutQueueWidget table heading includes pending count', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'WIDG-' . Str::uuid(),
        'name' => 'Widget Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    AffiliatePayout::create([
        'reference' => 'PAY-WID-' . Str::uuid(),
        'total_minor' => 5000,
        'currency' => 'USD',
        'status' => PendingPayout::class,
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->getKey(),
    ]);

    $widget = new PayoutQueueWidget;
    $reflection = new ReflectionClass($widget);
    $method = $reflection->getMethod('getTableHeading');

    $heading = $method->invoke($widget);

    expect($heading)->toContain('Pending Payouts');
});

it('UplineVisualizationWidget can mount with affiliate id', function (): void {
    $widget = new UplineVisualizationWidget;
    $widget->mount('11111111-1111-4111-8111-000000000002');

    expect($widget->affiliateId)->toBe('11111111-1111-4111-8111-000000000002');
});

it('UplineVisualizationWidget can mount without affiliate id', function (): void {
    $widget = new UplineVisualizationWidget;
    $widget->mount(null);

    expect($widget->affiliateId)->toBeNull();
});

it('UplineVisualizationWidget returns empty network data for non-existent affiliate', function (): void {
    $widget = new UplineVisualizationWidget;
    $widget->mount('11111111-1111-4111-8111-000000000001');

    expect($widget->getUplineData())->toBeEmpty();
});

it('UplineVisualizationWidget returns network stats', function (): void {
    Affiliate::create([
        'code' => 'NET-' . Str::uuid(),
        'name' => 'Network Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $widget = new UplineVisualizationWidget;
    $stats = $widget->getUplineStats();

    expect($stats)
        ->toBeArray()
        ->toHaveKey('total_affiliates')
        ->toHaveKey('active_affiliates')
        ->toHaveKey('max_depth')
        ->toHaveKey('avg_children');
});

it('UplineVisualizationWidget returns root affiliates when no affiliate_id', function (): void {
    Affiliate::create([
        'code' => 'ROOT-' . Str::uuid(),
        'name' => 'Root Affiliate',
        'status' => Active::class,
        'parent_affiliate_id' => null,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);

    $widget = new UplineVisualizationWidget;
    $widget->mount(null);
    $data = $widget->getUplineData();

    expect($data)->toBeArray()
        ->and(count($data))->toBeGreaterThanOrEqual(1);
});

it('UplineVisualizationWidget aggregates child counts within the current owner', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
    config()->set('affiliates.owner.auto_assign_on_create', true);

    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();

    $createNetwork = static function (User $owner, int $children): void {
        OwnerContext::withOwner($owner, static function () use ($children): void {
            $attributes = [
                'status' => Active::class,
                'commission_type' => 'percentage',
                'commission_rate' => 500,
                'currency' => 'USD',
            ];

            $parent = Affiliate::create([
                ...$attributes,
                'code' => 'PARENT-' . Str::uuid(),
                'name' => 'Parent Affiliate',
            ]);

            for ($i = 0; $i < $children; $i++) {
                Affiliate::create([
                    ...$attributes,
                    'code' => 'CHILD-' . Str::uuid(),
                    'name' => 'Child Affiliate',
                    'parent_affiliate_id' => $parent->getKey(),
                ]);
            }
        });
    };

    $createNetwork($firstOwner, 2);
    $createNetwork($secondOwner, 1);

    $first = OwnerContext::withOwner($firstOwner, fn (): array => (new UplineVisualizationWidget)->getUplineStats());
    $second = OwnerContext::withOwner($secondOwner, fn (): array => (new UplineVisualizationWidget)->getUplineStats());

    expect($first['total_affiliates'])->toBe(3)
        ->and($first['avg_children'])->toBe(2.0)
        ->and($second['total_affiliates'])->toBe(2)
        ->and($second['avg_children'])->toBe(1.0);
});
