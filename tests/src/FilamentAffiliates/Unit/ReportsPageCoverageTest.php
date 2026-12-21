<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Settings\ExchangeRateSettings;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Pages\ReportsPage;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('generates a report for predefined periods', function (): void {
    $captured = ['start' => null, 'end' => null];

    app()->instance(ReportingApi::class, new class($captured)
    {
        /** @var array{start:mixed, end:mixed} */
        public array $captured;

        public function __construct(array &$captured)
        {
            $this->captured = &$captured;
        }

        public function getSummary($startDate, $endDate): array
        {
            $this->captured['start'] = $startDate;
            $this->captured['end'] = $endDate;

            return ['ok' => true];
        }

        public function getTopAffiliates($startDate, $endDate, int $limit): array
        {
            return [['limit' => $limit]];
        }

        public function getConversionTrend($startDate, $endDate): array
        {
            return [['date' => '2025-01-01', 'count' => 1]];
        }

        public function getTrafficSources($startDate, $endDate): array
        {
            return [['source' => 'direct', 'count' => 1]];
        }
    });

    $page = new ReportsPage;

    $page->period = 'week';
    $page->generateReport();

    $page->period = 'month';
    $page->generateReport();

    $page->period = 'quarter';
    $page->generateReport();

    $page->period = 'year';
    $page->generateReport();

    $page->period = 'unknown';
    $page->generateReport();

    expect($page->reportData)->toHaveKeys(['summary', 'top_affiliates', 'conversion_trend', 'traffic_sources'])
        ->and($page->reportData['summary']['ok'])->toBeTrue()
        ->and($page->reportData['top_affiliates'][0]['limit'])->toBe(10)
        ->and($captured['start'])->not->toBeNull()
        ->and($captured['end'])->not->toBeNull();
});

it('generates a report for a custom range with parsed dates', function (): void {
    $captured = ['start' => null, 'end' => null];

    app()->instance(ReportingApi::class, new class($captured)
    {
        /** @var array{start:mixed, end:mixed} */
        public array $captured;

        public function __construct(array &$captured)
        {
            $this->captured = &$captured;
        }

        public function getSummary($startDate, $endDate): array
        {
            $this->captured['start'] = $startDate;
            $this->captured['end'] = $endDate;

            return ['range' => [$startDate->toDateString(), $endDate->toDateString()]];
        }

        public function getTopAffiliates($startDate, $endDate, int $limit): array
        {
            return [];
        }

        public function getConversionTrend($startDate, $endDate): array
        {
            return [];
        }

        public function getTrafficSources($startDate, $endDate): array
        {
            return [];
        }
    });

    $page = new ReportsPage;

    $page->period = 'custom';
    $page->startDate = CarbonImmutable::parse('2025-01-10')->toDateString();
    $page->endDate = CarbonImmutable::parse('2025-01-20')->toDateString();

    $page->generateReport();

    expect($captured['start'])->not->toBeNull()
        ->and($captured['end'])->not->toBeNull();

    /** @var CarbonInterface $start */
    $start = $captured['start'];
    /** @var CarbonInterface $end */
    $end = $captured['end'];

    expect($start->toDateString())->toBe('2025-01-10')
        ->and($end->toDateString())->toBe('2025-01-20')
        ->and($start->format('H:i:s.u'))->toBe('00:00:00.000000')
        ->and($end->format('H:i:s.u'))->toBe('23:59:59.999999')
        ->and($page->getViewData())->toBe(['reportData' => $page->reportData]);
});

it('generates a report for a custom range with missing dates using sane defaults', function (): void {
    $captured = ['start' => null, 'end' => null];

    app()->instance(ReportingApi::class, new class($captured)
    {
        /** @var array{start:mixed, end:mixed} */
        public array $captured;

        public function __construct(array &$captured)
        {
            $this->captured = &$captured;
        }

        public function getSummary($startDate, $endDate): array
        {
            $this->captured['start'] = $startDate;
            $this->captured['end'] = $endDate;

            return [];
        }

        public function getTopAffiliates($startDate, $endDate, int $limit): array
        {
            return [];
        }

        public function getConversionTrend($startDate, $endDate): array
        {
            return [];
        }

        public function getTrafficSources($startDate, $endDate): array
        {
            return [];
        }
    });

    $page = new ReportsPage;
    $page->period = 'custom';
    $page->startDate = null;
    $page->endDate = null;

    $page->generateReport();

    expect($captured['start'])->not->toBeNull()
        ->and($captured['end'])->not->toBeNull();
});

it('includes the entire custom end day and discloses the live cutoff even without conversion', function (): void {
    config(['affiliates.owner.enabled' => false, 'affiliates.currency.default' => 'USD']);
    $now = CarbonImmutable::parse('2026-06-30 12:00:00');
    $this->travelTo($now);
    (new ExchangeRateSettings(['base' => 'USD', 'rates' => ['MYR' => 5.0], 'history' => ['2026-06-01' => ['MYR' => 4.0]]]))->save();

    $affiliate = Affiliate::create([
        'code' => 'REPORT-' . Str::uuid(),
        'name' => 'Report Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    foreach ([['USD', 100, $now->subHour()], ['MYR', 500, $now->addHours(6)]] as [$currency, $amount, $occurredAt]) {
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'external_reference' => 'REPORT-' . Str::uuid(),
            'value_minor' => $amount,
            'commission_minor' => $amount,
            'commission_currency' => $currency,
            'status' => ApprovedConversion::class,
            'occurred_at' => $occurredAt,
        ]);
    }

    $user = User::factory()->create();
    $this->actingAs($user);
    Gate::define('affiliate.viewAnalytics', fn (User $actor): bool => $actor->is($user));

    $component = Livewire::test(ReportsPage::class)
        ->set('period', 'custom')
        ->set('startDate', '2026-06-01')
        ->set('endDate', '2026-06-30')
        ->call('generateReport')
        ->assertSet('reportData.summary.conversions', 1)
        ->assertSet('reportData.summary.conversion', null)
        ->assertSet('reportData.summary.observed_until', $now->format('Y-m-d\TH:i:s.uP'))
        ->assertSee('Observed until:');

    $this->travelTo($now->addDay());

    $component->set('startDate', '2026-06-30')
        ->set('endDate', '2026-06-01')
        ->call('generateReport')
        ->assertSet('reportData.summary.conversions', 2)
        ->assertSet('reportData.summary.revenue_minor', 225)
        ->assertSet('reportData.summary.conversion.as_of', '2026-06-30')
        ->assertSet('reportData.summary.observed_until', $now->endOfDay()->format('Y-m-d\TH:i:s.uP'))
        ->assertSee('Observed until:');
});
