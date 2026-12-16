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
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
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

it('discovers distinct owners and collects callback results per owner', function (): void {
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

    $results = $runner->forEach(function () use ($executedFor): string {
        $owner = OwnerContext::resolve();
        $executedFor->push($owner !== null ? $owner->getKey() : 'global');

        return 'result-' . ($owner?->getKey() ?? 'global');
    });

    expect($executedFor)->toHaveCount(2)
        ->and($executedFor)->toContain($ownerA->getKey())
        ->and($executedFor)->toContain($ownerB->getKey())
        ->and($results->all())->toEqualCanonicalizing(['result-' . $ownerA->getKey(), 'result-' . $ownerB->getKey()]);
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

it('runs disabled owner batches once in explicit global context without scanning owner tuples', function (?bool $enabled): void {
    batchRunnerWithoutOwner();
    config()->set('commerce-support.owner.enabled', false);
    config()->set('batch_runner_test.owner.enabled', $enabled);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => User::class, 'owner_id' => null, 'label' => 'malformed'],
    ]);

    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');
    $callCount = 0;
    $callback = function () use (&$callCount): int {
        $callCount++;
        OwnerContext::assertResolvedOrExplicitGlobal(OwnerContext::resolve());

        expect(OwnerContext::isExplicitGlobal())->toBeTrue()
            ->and(OwnerContext::resolve())->toBeNull();

        return 42;
    };

    expect($runner->run($callback))->toBe(42)
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($runner->forEach($callback)->all())->toBe([42])
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($runner->forEachAcrossOwners($callback)->all())->toBe([42])
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($callCount)->toBe(3);
})->with([[false], [null]]);

it('preserves resolved tenant and explicit global contexts in disabled owner batches', function (): void {
    batchRunnerWithoutOwner();
    config()->set('batch_runner_test.owner.enabled', false);
    $owner = User::query()->create([
        'name' => 'Disabled Batch Owner',
        'email' => 'disabled-batch-owner@example.com',
        'password' => 'secret',
    ]);
    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');
    $callback = fn (): ?string => OwnerContext::resolve()?->getKey();

    OwnerContext::withOwner($owner, function () use ($runner, $callback, $owner): void {
        expect($runner->run($callback))->toBe($owner->getKey())
            ->and($runner->forEach($callback)->all())->toBe([$owner->getKey()])
            ->and($runner->forEachAcrossOwners($callback)->all())->toBe([null])
            ->and(OwnerContext::resolve())->toBe($owner);
    });

    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver($owner));

    expect($runner->run($callback))->toBe($owner->getKey())
        ->and($runner->forEach($callback)->all())->toBe([$owner->getKey()])
        ->and(OwnerContext::hasOverride())->toBeFalse();

    OwnerContext::withOwner(null, function () use ($runner, $callback): void {
        expect($runner->run($callback))->toBeNull()
            ->and($runner->forEach($callback)->all())->toBe([null])
            ->and(OwnerContext::isExplicitGlobal())->toBeTrue();
    });

    expect(OwnerContext::hasOverride())->toBeFalse()
        ->and(OwnerContext::resolve()?->getKey())->toBe($owner->getKey());
});

it('preserves nested batch boundaries across mixed owner configurations', function (): void {
    batchRunnerWithoutOwner();
    config()->set('batch_runner_test.owner.enabled', true);
    config()->set('batch_runner_test.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Nested Owner A',
        'email' => 'nested-owner-a@example.com',
        'password' => 'secret',
    ]);
    $ownerB = User::query()->create([
        'name' => 'Nested Owner B',
        'email' => 'nested-owner-b@example.com',
        'password' => 'secret',
    ]);

    DB::table('batch_runner_fixtures')->insert([
        ['owner_type' => null, 'owner_id' => null, 'label' => 'global'],
        ['owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey(), 'label' => 'tenant-a'],
        ['owner_type' => $ownerB->getMorphClass(), 'owner_id' => $ownerB->getKey(), 'label' => 'tenant-b'],
    ]);

    $disabled = new OwnerBatchRunner(BatchRunnerDisabledFixture::class);
    $enabled = new OwnerBatchRunner(BatchRunnerFixture::class);
    $labels = fn (): array => BatchRunnerFixture::query()->orderBy('label')->pluck('label')->all();

    $globalBatch = function () use ($enabled, $labels): int {
        expect(OwnerContext::isExplicitGlobal())->toBeTrue()
            ->and($enabled->run($labels))->toBe(['global'])
            ->and($enabled->forEach($labels)->all())->toBe([['global']])
            ->and($enabled->forEachAcrossOwners($labels)->all())->toEqualCanonicalizing([['global'], ['tenant-a'], ['tenant-b']])
            ->and(OwnerContext::isExplicitGlobal())->toBeTrue();

        return 1;
    };

    expect($disabled->run($globalBatch))->toBe(1)
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($disabled->forEach($globalBatch)->all())->toBe([1])
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($disabled->forEachAcrossOwners($globalBatch)->all())->toBe([1])
        ->and(OwnerContext::hasOverride())->toBeFalse();

    $nested = $enabled->forEachAcrossOwners(function () use ($disabled, $labels): array {
        $owner = OwnerContext::resolve();
        $expected = $labels();

        expect($disabled->run($labels))->toBe($expected)
            ->and($disabled->forEach($labels)->all())->toBe([$expected])
            ->and(OwnerContext::resolve())->toBe($owner);

        return $expected;
    });

    expect($nested->all())->toEqualCanonicalizing([['global'], ['tenant-a'], ['tenant-b']])
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and($enabled->forEach($labels)->all())->toEqualCanonicalizing([['global'], ['tenant-a'], ['tenant-b']]);
});

it('rejects an invalid resolver instead of escalating disabled batches to global context', function (): void {
    batchRunnerWithoutOwner();
    config()->set('batch_runner_test.owner.enabled', false);
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(new User));
    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');
    $callCount = 0;
    $callback = function () use (&$callCount): void {
        $callCount++;
    };

    expect(fn () => $runner->run($callback))->toThrow(InvalidArgumentException::class, 'A persisted record is required.')
        ->and(fn () => $runner->forEach($callback))->toThrow(InvalidArgumentException::class, 'A persisted record is required.')
        ->and($callCount)->toBe(0)
        ->and(OwnerContext::hasOverride())->toBeFalse();
});

it('restores absent owner context when a disabled batch callback throws', function (): void {
    batchRunnerWithoutOwner();
    config()->set('batch_runner_test.owner.enabled', false);
    $runner = new OwnerBatchRunner(BatchRunnerFixture::class, 'batch_runner_test.owner');
    $callback = function (): never {
        expect(OwnerContext::isExplicitGlobal())->toBeTrue();

        throw new RuntimeException('batch failed');
    };

    expect(fn () => $runner->run($callback))->toThrow(RuntimeException::class, 'batch failed')
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and(fn () => $runner->forEach($callback))->toThrow(RuntimeException::class, 'batch failed')
        ->and(OwnerContext::hasOverride())->toBeFalse()
        ->and(fn () => $runner->forEachAcrossOwners($callback))->toThrow(RuntimeException::class, 'batch failed')
        ->and(OwnerContext::hasOverride())->toBeFalse();
});

it('reduces integer and mixed array results across distinct owners', function (): void {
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

    expect($runner->run(fn (): array => ['processed' => 5, 'skipped' => 2, 'errors' => 0]))->toBe([
        'processed' => 10,
        'skipped' => 4,
        'errors' => 0,
    ]);
    expect($runner->run(fn (): array => ['processed' => 5, 'labels' => 'kept']))->toBe([
        'processed' => 10,
        'labels' => 'kept',
    ]);

    $call = 0;
    $mixed = $runner->run(function () use (&$call): array {
        $call++;

        return $call === 1 ? ['value' => 'text'] : ['value' => 7];
    });

    expect($mixed)->toBe(['value' => 7]);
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

it('honors explicit global run and forEach unless an across-owner sweep is requested', function (): void {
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

    expect($seenCounts->all())->toBe([1, 1])
        ->and($seenConfig->all())->toBe([true, true])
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

    expect($seenCounts->all())->toBe([1, 1]);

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
