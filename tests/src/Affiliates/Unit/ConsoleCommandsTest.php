<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\PayoutCsvWriter;
use AIArmada\Affiliates\Events\DailyStatsAggregated;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\States\Active;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

test('AggregateDailyStatsCommand aggregates stats for yesterday by default', function (): void {
    Event::fake([DailyStatsAggregated::class]);

    Affiliate::create([
        'code' => 'CMD001',
        'name' => 'Command Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $this->artisan('affiliates:aggregate-daily')
        ->expectsOutputToContain('Aggregating stats')
        ->expectsOutputToContain('Aggregated stats for')
        ->assertSuccessful();

    Event::assertDispatched(DailyStatsAggregated::class);
});

test('AggregateDailyStatsCommand accepts custom date', function (): void {
    Event::fake([DailyStatsAggregated::class]);

    Affiliate::create([
        'code' => 'CMD002',
        'name' => 'Custom Date Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $this->artisan('affiliates:aggregate-daily', ['--date' => '2024-01-15'])
        ->expectsOutputToContain('2024-01-15')
        ->assertSuccessful();
});

test('AggregateDailyStatsCommand handles backfill mode', function (): void {
    Affiliate::create([
        'code' => 'CMD003',
        'name' => 'Backfill Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $this->artisan('affiliates:aggregate-daily', [
        '--backfill' => true,
        '--from' => now()->subDays(3)->format('Y-m-d'),
        '--to' => now()->subDay()->format('Y-m-d'),
    ])
        ->expectsOutputToContain('Backfilling stats')
        ->expectsOutputToContain('Backfill complete')
        ->assertSuccessful();
});

test('ExportAffiliatePayoutCommand fails when payout not found', function (): void {
    $this->artisan('affiliates:payout:export', ['payout' => 'nonexistent'])
        ->expectsOutputToContain('Payout not found')
        ->assertFailed();
});

test('ExportAffiliatePayoutCommand exports payout to CSV', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'EXPORT001',
        'name' => 'Export Test',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $payout = AffiliatePayout::create([
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->id,
        'reference' => 'PAY_20240115_001',
        'total_minor' => 10000,
        'currency' => 'USD',
        'status' => PendingPayout::class,
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_payout_id' => $payout->id,
        'external_reference' => 'REF_001',
        'value_minor' => 50000,
        'commission_minor' => 5000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);

    $path = storage_path('payouts/test_export.csv');

    $this->artisan('affiliates:payout:export', [
        'payout' => 'PAY_20240115_001',
        '--path' => $path,
    ])
        ->expectsOutputToContain('Exported payout')
        ->assertSuccessful();

    expect(File::exists($path))->toBeTrue();

    $content = File::get($path);

    expect($content)
        ->toContain('affiliate_code,reference,commission_minor,currency,status')
        ->toContain('REF_001')
        ->not->toContain('order_reference');

    $this->artisan('affiliates:payout:export', [
        'payout' => $payout->id,
        '--path' => $path,
    ])->assertSuccessful();

    expect(File::get($path))->toBe($content);

    $this->artisan('affiliates:payout:export', [
        'payout' => $payout->id,
        '--path' => dirname($path),
    ])
        ->expectsOutputToContain('Payout CSV could not be written')
        ->assertFailed();

    expect(File::get($path))->toBe($content);

    File::delete($path);
});

test('ProcessRankUpgradesCommand runs successfully', function (): void {
    $this->artisan('affiliates:process-ranks')
        ->expectsOutputToContain('Processing rank qualifications')
        ->expectsOutputToContain('Processed rank changes')
        ->assertSuccessful();
});

test('ProcessRankUpgradesCommand handles dry run mode', function (): void {
    $this->artisan('affiliates:process-ranks', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run mode')
        ->assertSuccessful();
});

test('ProcessCommissionMaturityCommand runs successfully', function (): void {
    $this->artisan('affiliates:process-maturity')
        ->expectsOutputToContain('Processing commission maturity')
        ->expectsOutputToContain('Matured')
        ->assertSuccessful();
});

test('ProcessCommissionMaturityCommand handles dry run mode', function (): void {
    $this->artisan('affiliates:process-maturity', ['--dry-run' => true])
        ->expectsOutputToContain('Processing commission maturity')
        ->expectsOutputToContain('dry-run mode')
        ->assertSuccessful();
});

test('payout export rejects a reference matching more than one payout', function (): void {
    $first = AffiliatePayout::create([
        'reference' => 'AMBIGUOUS-FIRST',
        'total_minor' => 0,
        'currency' => 'USD',
        'status' => PendingPayout::class,
    ]);
    AffiliatePayout::create([
        'reference' => $first->id,
        'total_minor' => 0,
        'currency' => 'USD',
        'status' => PendingPayout::class,
    ]);

    $this->artisan('affiliates:payout:export', ['payout' => $first->id])
        ->expectsOutputToContain('reference is ambiguous')
        ->assertFailed();
});

test('payout CSV round trips quoted references with literal backslashes', function (): void {
    $path = storage_path('payouts/quoted-reference.csv');
    $row = ['AFF', 'ref,"quoted"\\\"value', 1250, 'MYR', 'paid'];

    try {
        app(PayoutCsvWriter::class)->write($path, [$row]);
        $file = new SplFileObject($path);
        $file->fgetcsv(escape: '');
        expect($file->fgetcsv(escape: ''))->toBe(array_map('strval', $row));
    } finally {
        File::delete($path);
    }
});
