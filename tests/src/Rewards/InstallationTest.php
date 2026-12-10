<?php

declare(strict_types=1);

use AIArmada\Rewards\Contracts\RewardBenefitCatalog;
use AIArmada\Rewards\Contracts\RewardBenefitCouponFulfillment;
use AIArmada\Rewards\Contracts\RewardCorrectionKeySource;
use AIArmada\Rewards\Contracts\RewardFinancialReadinessChecker;
use AIArmada\Rewards\Contracts\RewardGratitudePlanner;
use AIArmada\Rewards\Contracts\RewardPayoutExecutor;
use AIArmada\Rewards\Contracts\RewardPayoutMethodCatalog;
use AIArmada\Rewards\Contracts\RewardReadinessChecker;
use AIArmada\Rewards\Contracts\RewardRecipientResolver;
use AIArmada\Rewards\Contracts\RewardReservationResolver;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Drivers\ManualRewardPayoutExecutor;
use AIArmada\Rewards\Drivers\ManualRewardPayoutMethodCatalog;
use AIArmada\Rewards\Drivers\MorphRewardRecipientResolver;
use AIArmada\Rewards\Drivers\NullRewardBenefitCouponFulfillment;
use AIArmada\Rewards\Drivers\NullRewardCorrectionKeySource;
use AIArmada\Rewards\Drivers\NullRewardFinancialReadinessChecker;
use AIArmada\Rewards\Drivers\NullRewardGratitudePlanner;
use AIArmada\Rewards\Drivers\NullRewardReadinessChecker;
use AIArmada\Rewards\Drivers\NullRewardReservationResolver;
use AIArmada\Rewards\Drivers\NullRewardSourceFactReader;
use AIArmada\Rewards\Features\Benefits\Actions\RewardBenefitCatalogService;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Commands\ApplyRewardSourceCorrectionsCommand;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Points\EntryPoints\Commands\ExpireRewardPointLotsCommand;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\RewardsServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

test('service provider registers and publishes the default config', function (): void {
    $providers = app()->getLoadedProviders();

    expect(isset($providers[RewardsServiceProvider::class]))->toBeTrue();

    expect(config('rewards.database.tables.programs'))->toBe('reward_programs');
    expect(config('rewards.database.tables.payout_requests'))->toBe('reward_payout_requests');
    expect(config('rewards.owner.enabled'))->toBeTrue();
    expect(config('rewards.currencies'))->toContain('MYR');
    expect(config('rewards.limits.max_points'))->toBe(1000000);
    expect(config('rewards.payouts.methods'))->toBe(['manual']);
});

test('migrates all thirty-three tables with UUID ownership and generic payout references', function (): void {
    $tables = config('rewards.database.tables');

    expect($tables)->toHaveCount(33);

    foreach ($tables as $key => $table) {
        expect(Schema::hasTable($table))->toBeTrue("Expected {$table} ({$key}) to exist");
    }

    expect(Schema::hasColumns('reward_programs', ['owner_type', 'owner_id']))->toBeTrue();

    $column = collect(Schema::getColumns('reward_programs'))->firstWhere('name', 'owner_id');

    expect($column)->not->toBeNull()
        ->and($column['type_name'])->toBe('uuid');

    expect(Schema::hasColumns('reward_payout_requests', [
        'external_payout_id', 'external_reference_id', 'external_provider',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('reward_payout_requests', 'affiliate_payout_id'))->toBeFalse()
        ->and(Schema::hasColumn('reward_payout_requests', 'backing_conversion_id'))->toBeFalse();
});

test('models resolve tables from config with uuid keys', function (): void {
    expect((new RewardProgram)->getTable())->toBe('reward_programs')
        ->and((new RewardAward)->getTable())->toBe('reward_awards')
        ->and((new RewardPayoutRequest)->getTable())->toBe('reward_payout_requests')
        ->and((new RewardProgram)->getKeyType())->toBe('string')
        ->and((new RewardProgram)->getIncrementing())->toBeFalse();
});

test('contracts resolve to fail-closed defaults', function (): void {
    expect(app(RewardSourceFactReader::class))->toBeInstanceOf(NullRewardSourceFactReader::class)
        ->and(app(RewardReservationResolver::class))->toBeInstanceOf(NullRewardReservationResolver::class)
        ->and(app(RewardReadinessChecker::class))->toBeInstanceOf(NullRewardReadinessChecker::class)
        ->and(app(RewardFinancialReadinessChecker::class))->toBeInstanceOf(NullRewardFinancialReadinessChecker::class)
        ->and(app(RewardBenefitCatalog::class))->toBeInstanceOf(RewardBenefitCatalogService::class)
        ->and(app(RewardPayoutExecutor::class))->toBeInstanceOf(ManualRewardPayoutExecutor::class)
        ->and(app(RewardPayoutMethodCatalog::class))->toBeInstanceOf(ManualRewardPayoutMethodCatalog::class)
        ->and(app(RewardBenefitCouponFulfillment::class))->toBeInstanceOf(NullRewardBenefitCouponFulfillment::class)
        ->and(app(RewardRecipientResolver::class))->toBeInstanceOf(MorphRewardRecipientResolver::class)
        ->and(app(RewardCorrectionKeySource::class))->toBeInstanceOf(NullRewardCorrectionKeySource::class)
        ->and(app(RewardGratitudePlanner::class))->toBeInstanceOf(NullRewardGratitudePlanner::class);
});

test('artisan commands are registered', function (): void {
    expect(array_keys(Artisan::all()))->toContain(
        'rewards:apply-source-corrections',
        'rewards:expire-point-lots',
    )
        ->and(app(ApplyRewardSourceCorrectionsCommand::class))->toBeInstanceOf(ApplyRewardSourceCorrectionsCommand::class)
        ->and(app(ExpireRewardPointLotsCommand::class))->toBeInstanceOf(ExpireRewardPointLotsCommand::class);
});

it('declares exactly one feature owner for every default rewards table', function (): void {
    $manifests = glob(dirname(__DIR__, 3) . '/packages/rewards/src/Features/*/feature.json');
    expect($manifests)->toBeArray()->toHaveCount(7);

    $resources = [];
    foreach ($manifests as $manifest) {
        $feature = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        foreach ($feature['owns'] as $resource) {
            expect($resources)->not->toHaveKey($resource);
            $resources[$resource] = $feature['name'];
        }
    }

    $tables = config('rewards.database.tables');
    expect($resources)->toHaveCount(count($tables));

    foreach (array_keys($tables) as $key) {
        expect($resources)->toHaveKey('table:reward_' . $key);
    }
});
