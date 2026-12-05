<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Contracts\OwnerScopeConfigurable;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config()->set('batch_runner_test.owner.enabled', true);
    config()->set('batch_runner_include_test.owner.enabled', true);
    config()->set('batch_runner_include_test.owner.include_global', true);

    Schema::dropIfExists('batch_runner_fixtures');
    Schema::create('batch_runner_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('owner');
        $table->string('label');
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists('batch_runner_fixtures');
});

function batchRunnerWithoutOwner(): void
{
    OwnerContext::flushState();
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);
}

final class BatchRunnerFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'batch_runner_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return OwnerScopeConfigFactory::fromConfig('batch_runner_test.owner');
    }
}

it('discovers owners and runs callback per owner', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'batch-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'batch-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a-1'],
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a-2'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b-1'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $executedFor = collect();

    $runner->forEach(function () use ($executedFor): int {
        $owner = OwnerContext::resolve();
        $executedFor->push($owner !== null ? $owner->getKey() : 'global');

        return 0;
    });

    expect($executedFor)->toHaveCount(2)
        ->and($executedFor)->toContain($ownerA->getKey())
        ->and($executedFor)->toContain($ownerB->getKey());
});

it('runs once when an owner is already resolved', function (): void {
    $owner = User::query()->create([
        'name' => 'Resolved Owner',
        'email' => 'resolved@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owned'],
    ]);

    $callCount = 0;

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $result = OwnerContext::withOwner($owner, function () use ($runner, &$callCount): int {
        return $runner->run(function () use (&$callCount): int {
            $callCount++;

            return 42;
        });
    });

    expect($callCount)->toBe(1)
        ->and($result)->toBe(42);
});

it('runs in explicit global when no owner tuples exist', function (): void {
    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $result = $runner->run(function (): string {
        expect(OwnerContext::isExplicitGlobal())->toBeTrue();

        return 'global-mode';
    });

    expect($result)->toBe('global-mode');
});

it('skips owner iteration when owner is disabled', function (): void {
    $owner = User::query()->create([
        'name' => 'Disabled Owner',
        'email' => 'disabled@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'disabled'],
    ]);

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', false);

    $callCount = 0;

    $runner->run(function () use (&$callCount): void {
        $callCount++;
    });

    expect($callCount)->toBe(1);
});

it('forEach collects per-owner results into a collection', function (): void {
    $ownerA = User::query()->create([
        'name' => 'ForEach A',
        'email' => 'foreach-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'ForEach B',
        'email' => 'foreach-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $results = $runner->forEach(fn (): string => 'result-' . (OwnerContext::resolve()?->getKey() ?? 'global'));

    expect($results)->toHaveCount(2);
});

it('reduces integer results into a sum via run()', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Reduce A',
        'email' => 'reduce-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Reduce B',
        'email' => 'reduce-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $result = $runner->run(fn (): int => 10);

    expect($result)->toBe(20);
});

it('reduces array results into a merged sum via run()', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Array A',
        'email' => 'array-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Array B',
        'email' => 'array-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $result = $runner->run(fn (): array => [
        'processed' => 5,
        'skipped' => 2,
        'errors' => 0,
    ]);

    expect($result)->toBe([
        'processed' => 10,
        'skipped' => 4,
        'errors' => 0,
    ]);
});

it('runs in explicit global when callback is invoked with null owner', function (): void {
    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $foundCount = $runner->run(function (): int {
        $query = DB::table('batch_runner_fixtures');
        $owner = OwnerContext::resolve();

        OwnerQuery::applyToQueryBuilder($query, $owner);

        return $query->count();
    });

    expect($foundCount)->toBe(0);
});

it('honors an explicit global run without iterating tenant owners', function (): void {
    $owner = User::query()->create([
        'name' => 'Explicit Global A',
        'email' => 'explicit-global-a@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    OwnerContext::setForRequest(null);

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $callCount = 0;

    $result = $runner->run(function () use (&$callCount): int {
        $callCount++;

        expect(OwnerContext::isExplicitGlobal())->toBeTrue()
            ->and(OwnerContext::resolve())->toBeNull();

        return 7;
    });

    expect($callCount)->toBe(1)
        ->and($result)->toBe(7);
});

it('honors an explicit global forEach without iterating tenant owners', function (): void {
    $owner = User::query()->create([
        'name' => 'Explicit Global B',
        'email' => 'explicit-global-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    OwnerContext::setForRequest(null);

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $results = $runner->forEach(function (): string {
        expect(OwnerContext::isExplicitGlobal())->toBeTrue()
            ->and(OwnerContext::resolve())->toBeNull();

        return 'global-only';
    });

    expect($results->all())->toBe(['global-only']);

    $sweep = $runner->forEachAcrossOwners(fn (): ?string => OwnerContext::resolve()?->getKey());

    expect($sweep->all())->toEqualCanonicalizing([null, $owner->getKey()])
        ->and(OwnerContext::isExplicitGlobal())->toBeTrue();
});

it('deduplicates explicit global tuples when multiple global rows exist', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Dedup A',
        'email' => 'dedup-a@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global-1'],
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global-2'],
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'owner'],
    ]);

    batchRunnerWithoutOwner();

    $callCount = 0;
    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $runner->forEach(function () use (&$callCount): int {
        $callCount++;

        return 0;
    });

    expect($callCount)->toBe(2);
});

final class BatchRunnerIncludeFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'batch_runner_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return OwnerScopeConfigFactory::fromConfig('batch_runner_include_test.owner');
    }
}

it('suppresses include_global during iteration without touching config', function (): void {
    config()->set('batch_runner_include_test.owner.enabled', true);
    config()->set('batch_runner_include_test.owner.include_global', true);

    $owner = User::query()->create([
        'name' => 'Include Global',
        'email' => 'include-global@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerIncludeFixture::class, 'batch_runner_include_test.owner');

    $seenCounts = collect();
    $seenConfig = collect();

    $runner->forEach(function () use ($seenCounts, $seenConfig): int {
        $seenCounts->push(BatchRunnerIncludeFixture::query()->count());
        $seenConfig->push(config('batch_runner_include_test.owner.include_global'));

        return 0;
    });

    expect($seenCounts->every(fn ($v): bool => $v === 1))->toBeTrue()
        ->and($seenConfig->every(fn ($v): bool => $v === true))->toBeTrue()
        ->and(config('batch_runner_include_test.owner.include_global'))->toBe(true);

    OwnerContext::withOwner($owner, function (): void {
        expect(BatchRunnerIncludeFixture::query()->count())->toBe(2);
    });
});

it('resolves owner mode and include-global suppression across all models', function (): void {
    config()->set('batch_runner_test.owner.include_global', false);

    $owner = User::query()->create([
        'name' => 'Multi-model Owner',
        'email' => 'batch-multi-model@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    batchRunnerWithoutOwner();

    $mixedRunner = new OwnerBatchRunner([BatchRunnerDisabledFixture::class, BatchRunnerIncludeFixture::class]);
    $enabledRunner = new OwnerBatchRunner([BatchRunnerFixture::class, BatchRunnerIncludeFixture::class]);
    $reversedRunner = new OwnerBatchRunner([BatchRunnerIncludeFixture::class, BatchRunnerDisabledFixture::class]);

    $count = fn (): int => BatchRunnerIncludeFixture::query()->count();

    expect($mixedRunner->run($count))->toBe(2)
        ->and($mixedRunner->forEach($count)->all())->toBe([1, 1])
        ->and($enabledRunner->forEachAcrossOwners($count)->all())->toBe([1, 1])
        ->and($reversedRunner->forEach($count)->all())->toBe([1, 1])
        ->and(config('batch_runner_include_test.owner.include_global'))->toBeTrue();

    OwnerContext::withOwner($owner, function (): void {
        expect(BatchRunnerIncludeFixture::query()->count())->toBe(2);
    });
});

it('fails fast on orphaned owner tuples before running callbacks', function (): void {
    $owner = User::query()->create([
        'name' => 'Orphan Runner',
        'email' => 'orphan-runner@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => '018f0000-0000-7000-8000-000000000455', 'label' => 'orphan'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $callCount = 0;

    expect(fn () => $runner->forEach(function () use (&$callCount): int {
        $callCount++;

        return 0;
    }))->toThrow(ModelNotFoundException::class);

    expect($callCount)->toBe(0);
});

it('fails fast on malformed owner tuples before running callbacks', function (): void {
    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => User::class, 'owner_id' => null, 'label' => 'malformed'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $callCount = 0;

    expect(fn () => $runner->forEach(function () use (&$callCount): int {
        $callCount++;

        return 0;
    }))->toThrow(InvalidArgumentException::class);

    expect($callCount)->toBe(0);
});

it('falls back to the model scope config for include-global suppression', function (): void {
    $owner = User::query()->create([
        'name' => 'Fallback Include',
        'email' => 'fallback-include@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerIncludeFixture::class);

    $seenCounts = collect();

    $runner->forEach(function () use ($seenCounts): int {
        $seenCounts->push(BatchRunnerIncludeFixture::query()->count());

        return 0;
    });

    expect($seenCounts->every(fn ($value): bool => $value === 1))->toBeTrue();

    OwnerContext::withOwner($owner, function (): void {
        expect(BatchRunnerIncludeFixture::query()->count())->toBe(2);
    });
});

it('falls back to the model scope config for the disabled state', function (): void {
    $owner = User::query()->create([
        'name' => 'Fallback Disabled',
        'email' => 'fallback-disabled@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owner'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerDisabledFixture::class);

    $callCount = 0;

    $runner->run(function () use (&$callCount): void {
        $callCount++;
    });

    expect($callCount)->toBe(1);
});

it('sums only numeric array values without throwing on non-numeric values', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Numeric A',
        'email' => 'numeric-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Numeric B',
        'email' => 'numeric-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $result = $runner->run(fn (): array => [
        'processed' => 5,
        'labels' => 'kept',
    ]);

    expect($result)->toBe([
        'processed' => 10,
        'labels' => 'kept',
    ]);
});

it('replaces non-numeric carry values with numeric results instead of throwing', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Carry A',
        'email' => 'carry-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Carry B',
        'email' => 'carry-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'b'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');

    config()->set('batch_runner_test.owner.enabled', true);

    $call = 0;

    $result = $runner->run(function () use (&$call): array {
        $call++;

        return $call === 1 ? ['value' => 'text'] : ['value' => 7];
    });

    expect($result)->toBe(['value' => 7]);
});

final class BatchRunnerDisabledFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'batch_runner_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: false);
    }
}

it('suppresses explicit include-global queries during a tenant sweep even when configuration excludes globals', function (): void {
    config()->set('batch_runner_test.owner.include_global', false);

    $owner = User::query()->create([
        'name' => 'Explicit Include Owner',
        'email' => 'explicit-include-batch@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owned'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class);

    $counts = $runner->forEach(function (): array {
        $owner = OwnerContext::resolve();

        return [
            BatchRunnerFixture::query()->forOwner($owner, true)->count(),
            OwnerQuery::applyToQueryBuilder(DB::table('batch_runner_fixtures'), $owner, true)->count(),
        ];
    });

    expect($counts->all())->toBe([[1, 1], [1, 1]])
        ->and(BatchRunnerFixture::query()->forOwner($owner, true)->count())->toBe(2)
        ->and(OwnerQuery::applyToQueryBuilder(DB::table('batch_runner_fixtures'), $owner, true)->count())->toBe(2);
});

it('does not scan ownership columns on disabled models in a mixed batch', function (): void {
    $owner = User::query()->create([
        'name' => 'Mixed Batch Owner',
        'email' => 'mixed-batch-owner@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'label' => 'owned'],
    ]);

    batchRunnerWithoutOwner();

    $runner = new OwnerBatchRunner([BatchRunnerUnscopedFixture::class, BatchRunnerFixture::class]);

    expect($runner->forEach(fn () => OwnerContext::resolve()?->getKey())->all())->toBe([$owner->getKey()]);
});

final class BatchRunnerUnscopedFixture extends Model
{
    public function getTable(): string
    {
        return 'batch_runner_unscoped_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: false);
    }
}
