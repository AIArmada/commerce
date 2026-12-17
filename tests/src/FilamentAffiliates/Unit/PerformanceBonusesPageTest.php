<?php

declare(strict_types=1);

use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Pages\PerformanceBonusesPage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('isolates unavailable and overflowing bonus types from valid previews and posting', function (): void {
    config()->set('affiliates.owner.enabled', false);
    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliates.payout.update', fn (User $actor): bool => $actor->is($user));

    $month = CarbonImmutable::now()->startOfMonth()->subMonth()->format('Y-m');
    $bonus = [
        'bonus_type' => 'recruitment',
        'affiliate_id' => (string) Str::uuid(),
        'affiliate_name' => 'Recipient',
        'amount_minor' => 1500,
        'currency' => 'JPY',
        'reason' => 'Recruitment',
        'metrics' => ['period' => $month],
    ];
    $overflow = array_replace($bonus, ['bonus_type' => 'consistency', 'amount_minor' => PHP_INT_MAX]);
    $growth = array_replace($bonus, ['bonus_type' => 'growth']);

    $engine = Mockery::mock(PerformanceBonusCalculation::class);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('top_performer', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->twice()->andThrow(new FinancialValuationUnavailable('Missing ranked valuation'));
    $engine->shouldReceive('calculatePerformanceBonuses')->with('recruitment', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->twice()->andReturn([$bonus]);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('consistency', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->twice()->andReturn([$overflow, $overflow]);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('growth', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->twice()->andReturn([$growth]);
    app()->instance(PerformanceBonusCalculation::class, $engine);

    $posting = Mockery::mock(PerformanceBonusPosting::class);
    $posting->shouldReceive('award')->once()->with([$bonus])->andReturn(1);
    $posting->shouldReceive('award')->once()->with([$growth])->andThrow(new FinancialValuationUnavailable('Growth posting deferred'));
    app()->instance(PerformanceBonusPosting::class, $posting);

    $component = Livewire::test(PerformanceBonusesPage::class)
        ->callAction('preview')
        ->assertHasNoErrors()
        ->assertSet('previewMonth', $month)
        ->assertSet('preview.recruitment', ['count' => 1, 'totals' => ['JPY' => 1500]])
        ->assertSet('preview.growth.count', 1)
        ->assertSet('deferred.top_performer', 'Missing ranked valuation')
        ->assertSet('deferred.consistency', 'Bonus totals exceed the supported integer range.')
        ->assertSee('Deferred bonus types');

    $component->callAction('award')
        ->assertHasNoErrors()
        ->assertSet('preview', ['recruitment' => ['count' => 1, 'totals' => ['JPY' => 1500]]])
        ->assertSet('deferred.growth', 'Growth posting deferred')
        ->assertSee('Growth posting deferred');
});

it('denies the performance bonus page without payout authority', function (): void {
    $this->actingAs(User::factory()->create());
    Gate::define('affiliates.payout.update', fn (): bool => false);
    Gate::define('affiliate.payout', fn (): bool => false);

    expect(PerformanceBonusesPage::canAccess())->toBeFalse();
    Livewire::test(PerformanceBonusesPage::class)->assertForbidden();
});

it('retains successful independent bonus awards when another type throws unexpectedly', function (): void {
    config()->set('affiliates.owner.enabled', false);
    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliates.payout.update', fn (User $actor): bool => $actor->is($user));

    $month = CarbonImmutable::now()->startOfMonth()->subMonth()->format('Y-m');
    $bonus = [
        'bonus_type' => 'top_performer',
        'affiliate_id' => (string) Str::uuid(),
        'affiliate_name' => 'Recipient',
        'amount_minor' => 1000,
        'currency' => 'USD',
        'reason' => 'Top performer',
        'metrics' => ['period' => $month],
    ];
    $consistency = array_replace($bonus, ['bonus_type' => 'consistency']);
    $growth = array_replace($bonus, ['bonus_type' => 'growth']);
    $engine = Mockery::mock(PerformanceBonusCalculation::class);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('top_performer', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andReturn([$bonus]);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('recruitment', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andThrow(new RuntimeException('internal configuration details'));
    $engine->shouldReceive('calculatePerformanceBonuses')->with('consistency', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andReturn([$consistency]);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('growth', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andReturn([$growth]);
    app()->instance(PerformanceBonusCalculation::class, $engine);

    $posting = Mockery::mock(PerformanceBonusPosting::class);
    $posting->shouldReceive('award')->once()->with([$bonus])->andReturn(1);
    $posting->shouldReceive('award')->once()->with([$consistency])->andThrow(new InvalidArgumentException('internal posting details'));
    $posting->shouldReceive('award')->once()->with([$growth])->andReturn(1);
    app()->instance(PerformanceBonusPosting::class, $posting);

    Livewire::test(PerformanceBonusesPage::class)
        ->callAction('award')
        ->assertHasNoErrors()
        ->assertSet('previewMonth', $month)
        ->assertSet('preview', [
            'top_performer' => ['count' => 1, 'totals' => ['USD' => 1000]],
            'growth' => ['count' => 1, 'totals' => ['USD' => 1000]],
        ])
        ->assertSet('deferred.recruitment', 'Calculation failed. Review the application logs.')
        ->assertSet('deferred.consistency', 'Award could not be confirmed. Recheck the award ledger before retrying.')
        ->assertDontSee('internal configuration details')
        ->assertDontSee('internal posting details');
});

it('does not imply successful empty bonus calculations failed when another type is deferred', function (): void {
    config()->set('affiliates.owner.enabled', false);
    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliates.payout.update', fn (User $actor): bool => $actor->is($user));

    $engine = Mockery::mock(PerformanceBonusCalculation::class);
    $engine->shouldReceive('calculatePerformanceBonuses')->with('top_performer', Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andThrow(new FinancialValuationUnavailable('Missing ranked valuation'));

    foreach (['recruitment', 'consistency', 'growth'] as $type) {
        $engine->shouldReceive('calculatePerformanceBonuses')->with($type, Mockery::type(CarbonImmutable::class), Mockery::type(CarbonImmutable::class))->once()->andReturn([]);
    }

    app()->instance(PerformanceBonusCalculation::class, $engine);

    Livewire::test(PerformanceBonusesPage::class)
        ->callAction('preview')
        ->assertHasNoErrors()
        ->assertSet('preview', [])
        ->assertSet('deferred', ['top_performer' => 'Missing ranked valuation'])
        ->assertSee('No bonuses are available from completed calculations.')
        ->assertDontSee('No bonus type completed successfully.');
});
