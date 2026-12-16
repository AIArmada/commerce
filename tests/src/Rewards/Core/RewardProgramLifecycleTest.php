<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Features\Programs\Actions\CreateRewardProgramAction;
use AIArmada\Rewards\Features\Programs\Actions\PublishRewardProgramVersionAction;
use AIArmada\Rewards\Features\Programs\Actions\TransitionRewardProgramStatusAction;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Features\Programs\Models\RewardProgramVersion;
use AIArmada\Rewards\Features\Programs\Queries\RewardVersionResolver;
use AIArmada\Rewards\Tests\Core\Support\RewardCoreTestFixtures;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\CommerceSignalsIntegrationRegistrar;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('creates disabled draft programs with explicit ownership scope', function (): void {
    $program = CreateRewardProgramAction::run(
        familyKey: 'core-lifecycle-' . Str::lower(Str::random(6)),
        title: 'Lifecycle program',
        mode: RewardProgramMode::Points,
        ownerType: null,
        ownerId: null,
        purpose: 'test-lifecycle',
    );

    expect($program->status)->toBe(RewardProgramStatus::Draft)
        ->and($program->current_version_id)->toBeNull()
        ->and($program->ready_at)->toBeNull();
});

it('rejects invalid ownership scope and duplicate families', function (): void {
    $family = 'core-dup-' . Str::lower(Str::random(6));

    CreateRewardProgramAction::run($family, 'T', RewardProgramMode::Points, null, null, 'p');

    expect(fn () => CreateRewardProgramAction::run($family, 'T2', RewardProgramMode::Points, null, null, 'p'))
        ->toThrow(InvalidArgumentException::class, 'already exists');

    expect(fn () => CreateRewardProgramAction::run('bad family!', 'T', RewardProgramMode::Points, null, null, 'p'))
        ->toThrow(InvalidArgumentException::class, 'Family key');

    expect(fn () => CreateRewardProgramAction::run('core-x-' . Str::lower(Str::random(6)), 'T', RewardProgramMode::Points, 'institution', null, 'p'))
        ->toThrow(InvalidArgumentException::class, 'owner UUID');
});

it('publishes an append-only version timeline with derived windows', function (): void {
    $program = RewardProgram::factory()->create(['family_key' => 'core-timeline-' . Str::lower(Str::random(6))]);
    $publish = app(PublishRewardProgramVersionAction::class);

    $t1 = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    $t2 = CarbonImmutable::parse('2026-07-01T00:00:00Z');

    $v1 = $publish->handle($program, $t1, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), 'initial', null, null, $t1);
    $v2 = $publish->handle($program, $t2, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), 'refresh', null, null, $t2);

    expect($v1->version)->toBe(1)
        ->and($v2->version)->toBe(2)
        ->and($program->refresh()->current_version_id)->toBe((string) $v2->getKey())
        ->and($program->publications()->count())->toBe(2);

    $timeline = [
        ['id' => (string) $v1->getKey(), 'version' => 1, 'effective_from' => $t1],
        ['id' => (string) $v2->getKey(), 'version' => 2, 'effective_from' => $t2],
    ];

    expect(RewardVersionResolver::resolveAt($timeline, CarbonImmutable::parse('2026-05-01T00:00:00Z')))->toBeNull()
        ->and(RewardVersionResolver::resolveAt($timeline, CarbonImmutable::parse('2026-06-15T00:00:00Z'))['version'])->toBe(1)
        ->and(RewardVersionResolver::resolveAt($timeline, CarbonImmutable::parse('2026-07-01T00:00:00Z'))['version'])->toBe(2)
        ->and(RewardVersionResolver::windowEndFor($timeline, (string) $v1->getKey())->toIso8601String())->toBe($t2->toIso8601String())
        ->and(RewardVersionResolver::windowEndFor($timeline, (string) $v2->getKey()))->toBeNull();
});

it('records actual reward program publications only with consent and preserves the publication transaction', function (): void {
    config()->set('signals.integrations.rewards.enabled', true);
    app()->instance(ConsentTokenResolver::class, new RequestConsentTokenResolver);
    app(CommerceSignalsIntegrationRegistrar::class)->boot();
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner): void {
        $property = TrackedProperty::query()->create(['name' => 'Rewards producer', 'slug' => 'rewards-producer']);
        config()->set('signals.integrations.rewards.tracked_property.id', $property->id);
        $program = CreateRewardProgramAction::run('signals-reward-producer', 'Signals reward producer', RewardProgramMode::Points, $owner->getMorphClass(), (string) $owner->getKey(), 'test-lifecycle');
        $publish = app(PublishRewardProgramVersionAction::class);
        $consent = app(ManageSignalConsent::class);
        $at = CarbonImmutable::now()->startOfSecond();
        $first = $publish->handle($program, $at, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), publishedAt: $at);
        expect($first->version)->toBe(1)
            ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
            ->and($property->events()->count())->toBe(0);

        request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'reward-producer', ['analytics'], $at->addDay()));
        $next = $at->addSecond();

        expect(fn () => DB::transaction(function () use ($program, $publish, $property, $next): void {
            $publish->handle($program, $next, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), publishedAt: $next);
            expect(SignalInbox::query()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1)
                ->and($property->events()->count())->toBe(0);

            throw new RuntimeException('rollback publication and signal');
        }))->toThrow(RuntimeException::class, 'rollback publication and signal');
        expect(SignalInbox::query()->where('tracked_property_id', $property->id)->count())->toBe(0)
            ->and($property->events()->count())->toBe(0)
            ->and($program->publications()->count())->toBe(1);

        $version = $publish->handle($program, $next, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), publishedAt: $next);
        expect(SignalInbox::query()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(1);
        app(ProcessSignalInbox::class)->run();
        $signal = $property->events()->where('event_name', 'reward.program.version.published')->sole();
        expect($version->version)->toBe(2)
            ->and($signal->source_event_id)->toBe(hash('sha256', (string) $version->getKey()))
            ->and($signal->owner_id)->toBe((string) $owner->getKey())
            ->and($signal->owner_type)->toBe($owner->getMorphClass())
            ->and($signal->revenue_minor)->toBe(0)
            ->and($signal->properties)->toBeNull();

        $consent->withdraw($property->id, 'reward-producer');
        $last = $next->addSecond();
        $publish->handle($program, $last, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), publishedAt: $last);
        app(ProcessSignalInbox::class)->run();
        expect($program->publications()->count())->toBe(3)
            ->and($property->events()->count())->toBe(1)
            ->and(SignalInbox::query()->where('tracked_property_id', $property->id)->where('status', 'pending')->count())->toBe(0);
    });
});

it('rejects backdated publications into published windows', function (): void {
    $program = RewardProgram::factory()->create(['family_key' => 'core-backdate-' . Str::lower(Str::random(6))]);
    $publish = app(PublishRewardProgramVersionAction::class);
    $t1 = CarbonImmutable::parse('2026-06-01T00:00:00Z');

    $publish->handle($program, $t1, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), null, null, null, $t1);

    expect(fn () => $publish->handle($program, CarbonImmutable::parse('2026-06-01T00:00:00Z'), RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), null, null, null, CarbonImmutable::parse('2026-06-01T00:00:00Z')))
        ->toThrow(InvalidArgumentException::class, 'strictly after');
});

it('walks draft to active with immutable first-transition timestamps', function (): void {
    $program = RewardProgram::factory()->create(['family_key' => 'core-walk-' . Str::lower(Str::random(6))]);
    $transition = app(TransitionRewardProgramStatusAction::class);

    expect(fn () => $transition->handle($program, RewardProgramStatus::Ready))
        ->toThrow(InvalidArgumentException::class, 'no-published-version');

    $effective = CarbonImmutable::parse('2026-06-01T00:00:00Z');

    PublishRewardProgramVersionAction::run($program, $effective, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), null, null, null, $effective);

    $ready = $transition->handle($program, RewardProgramStatus::Ready);
    $active = $transition->handle($program, RewardProgramStatus::Active);

    expect($ready->ready_at)->not->toBeNull()
        ->and($active->active_at)->not->toBeNull()
        ->and($active->status)->toBe(RewardProgramStatus::Active);

    $firstActiveAt = $active->active_at;

    $paused = $transition->handle($program, RewardProgramStatus::Paused);
    $resumed = $transition->handle($program, RewardProgramStatus::Active);

    expect($paused->paused_at)->not->toBeNull()
        ->and($resumed->active_at->toIso8601String())->toBe(CarbonImmutable::parse($firstActiveAt)->toIso8601String())
        ->and($resumed->paused_at->toIso8601String())->toBe(CarbonImmutable::parse($paused->paused_at)->toIso8601String());

    $closed = $transition->handle($program, RewardProgramStatus::Closed);

    expect($closed->closed_at)->not->toBeNull()
        ->and(fn () => $transition->handle($program, RewardProgramStatus::Active))
        ->toThrow(InvalidArgumentException::class, 'Invalid reward program status transition');
});

it('rejects invalid lifecycle jumps', function (): void {
    $program = RewardProgram::factory()->create(['family_key' => 'core-jump-' . Str::lower(Str::random(6))]);
    $effective = CarbonImmutable::parse('2026-06-01T00:00:00Z');

    PublishRewardProgramVersionAction::run($program, $effective, RewardCoreTestFixtures::rules(), RewardCoreTestFixtures::terms(), null, null, null, $effective);

    expect(fn () => TransitionRewardProgramStatusAction::run($program, RewardProgramStatus::Active))
        ->toThrow(InvalidArgumentException::class, 'Invalid reward program status transition');
});

it('builds mode-coherent version fixtures', function (): void {
    $version = RewardProgramVersion::factory()->ofMode(RewardProgramMode::Cash)->create();

    expect($version->program->mode)->toBe(RewardProgramMode::Cash)
        ->and($version->rules['mode'])->toBe(RewardProgramMode::Cash->value);
});

it('freezes published versions and blocks program deletion', function (): void {
    $version = RewardProgramVersion::factory()->create();

    expect(fn () => $version->forceFill(['reason' => 'x'])->save())->toThrow(LogicException::class);
    expect(fn () => $version->delete())->toThrow(LogicException::class);
    expect(fn () => $version->program->delete())->toThrow(LogicException::class);
    expect(fn () => $version->program->forceFill(['mode' => RewardProgramMode::Cash])->save())->toThrow(LogicException::class);
});

it('enumerates effective policies in batches without loading future or inactive versions', function (): void {
    $early = CarbonImmutable::parse('2026-06-01T00:00:00Z');
    $future = $early->addMonth();
    $programs = [];
    $expected = [];

    foreach (['batch-a', 'batch-b', 'batch-c'] as $family) {
        $program = RewardProgram::factory()->withStatus(RewardProgramStatus::Active)->create(['family_key' => $family]);
        $version = RewardProgramVersion::factory()->create([
            'program_id' => $program->getKey(),
            'version' => 1,
            'effective_from' => $early,
        ]);
        RewardProgramVersion::factory()->create([
            'program_id' => $program->getKey(),
            'version' => 2,
            'effective_from' => $future,
        ]);
        $programs[] = (string) $program->getKey();
        $expected[] = (string) $version->getKey();
    }

    $inactive = RewardProgram::factory()->create(['family_key' => 'batch-draft']);
    RewardProgramVersion::factory()->create(['program_id' => $inactive->getKey(), 'effective_from' => $early]);
    $futureOnly = RewardProgram::factory()->withStatus(RewardProgramStatus::Active)->create(['family_key' => 'batch-future']);
    RewardProgramVersion::factory()->create(['program_id' => $futureOnly->getKey(), 'effective_from' => $future]);

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $policies = app(RewardProgramLockApi::class)->activePolicies($early->addDay()->toIso8601String());
        $versionQueries = array_filter($connection->getQueryLog(), static fn (array $entry): bool => str_contains($entry['query'], (new RewardProgramVersion)->getTable()));

        expect(array_map(static fn (array $row): string => $row['program']->id, $policies))->toBe($programs)
            ->and(array_map(static fn (array $row): string => $row['policy']->id, $policies))->toBe($expected)
            ->and($versionQueries)->toHaveCount(2);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});
