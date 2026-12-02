<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentRewards\Queries\RewardProgramScopeQuery;
use AIArmada\FilamentRewards\Resources\RewardAppealResource\Pages\ListRewardAppeals;
use AIArmada\FilamentRewards\Resources\RewardAwardResource\RewardAwardResource;
use AIArmada\FilamentRewards\Support\RewardAdminLookupCache;
use AIArmada\FilamentRewards\Support\RewardAdminPresenter;
use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAppeal;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Programs\Models\RewardProgram;
use AIArmada\Rewards\Tests\Ledgers\Support\FakeRewardSourceFactReader;
use AIArmada\Rewards\Tests\Ledgers\Support\RewardLedgerFixtures;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

it('loads a visible award page recipient labels with one typed query', function (): void {
    $program = RewardProgram::factory()->create();
    $users = User::factory()->count(6)->create();

    $awards = $users->map(fn (User $user): RewardAward => RewardAward::factory()->create([
        'program_id' => $program->getKey(),
        'recipient_type' => 'user',
        'recipient_id' => (string) $user->getKey(),
    ]));

    $cache = app(RewardAdminLookupCache::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $cache->preloadRecipients($awards);
    $cache->preloadRecipients($awards);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($cache->recipientLabel('user', (string) $users->first()->getKey()))
        ->toBe((string) $users->first()->email);
});

it('loads award-linked payout labels with two bounded queries regardless of page size', function (): void {
    $program = RewardProgram::factory()->create();
    $users = User::factory()->count(8)->create();
    $payouts = collect();

    foreach ($users as $user) {
        $award = RewardAward::factory()->create([
            'program_id' => $program->getKey(),
            'recipient_type' => 'user',
            'recipient_id' => (string) $user->getKey(),
        ]);

        $payouts->push(RewardPayoutRequest::factory()->create([
            'award_id' => $award->getKey(),
            'program_id' => $program->getKey(),
            'operation_key' => 'reward-payout:' . $award->getKey(),
        ]));
    }

    $cache = app(RewardAdminLookupCache::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $cache->preloadRecipientsViaAward($payouts);
    $cache->preloadRecipientsViaAward($payouts);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(2)
        ->and($cache->recipientLabel('user', (string) $users->last()->getKey()))
        ->toBe((string) $users->last()->email);
});

it('does not add a recipient subquery to the safely scoped award list query', function (): void {
    $program = RewardProgram::factory()->create();
    $user = User::factory()->create();

    RewardAward::factory()->count(4)->create([
        'program_id' => $program->getKey(),
        'recipient_type' => 'user',
        'recipient_id' => (string) $user->getKey(),
    ]);

    $cache = app(RewardAdminLookupCache::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $records = RewardAwardResource::getEloquentQuery()->limit(4)->get();
    $cache->preloadRecipients($records);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($records)->toHaveCount(4)
        ->and($queries)->toHaveCount(2);
});

it('fails closed when no owner context is resolved for the visible program scope', function (): void {
    RewardProgram::factory()->count(2)->create();

    request()->attributes->remove(OwnerContext::REQUEST_KEY);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    expect(fn () => RewardProgramScopeQuery::applyProgramColumn(RewardAward::query())->get())
        ->toThrow(NoCurrentOwnerException::class);
});

it('does not query a recipient type for marks alone', function (): void {
    $program = RewardProgram::factory()->create();
    $user = User::factory()->create();

    $awards = RewardAward::factory()->count(3)->create([
        'program_id' => $program->getKey(),
        'recipient_id' => (string) $user->getKey(),
    ]);

    $cache = app(RewardAdminLookupCache::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $cache->markListed($awards);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([]);
});

it('does not repeat the scoped authorization query for records already listed', function (): void {
    $staff = User::factory()->create();
    $staff->assignRole(Role::findOrCreate('admin', 'web'));

    $this->actingAs($staff);

    $program = RewardProgram::factory()->create();
    $user = User::factory()->create();

    $awards = RewardAward::factory()->count(4)->create([
        'program_id' => $program->getKey(),
        'recipient_id' => (string) $user->getKey(),
    ]);

    $cache = app(RewardAdminLookupCache::class);
    $cache->markListed($awards);

    RewardAwardResource::canView($awards->first());

    DB::flushQueryLog();
    DB::enableQueryLog();

    foreach ($awards as $award) {
        expect(RewardAwardResource::canView($award))->toBeTrue();
    }

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBe([]);
});

it('batch-loads fraud statuses for a bounded page instead of reading each key', function (): void {
    $reader = new FakeRewardSourceFactReader;
    $memberId = (string) Str::uuid();

    $records = collect(range(1, 205))->map(function (int $index) use ($reader, $memberId): RewardAward {
        $key = 'fraud-batch-' . $index;
        $reader->seed(RewardLedgerFixtures::fact($key, $memberId));

        return (new RewardAward)->forceFill([
            'source_business_key' => $key,
        ]);
    });

    app()->instance(RewardSourceFactReader::class, $reader);

    $cache = app(RewardAdminLookupCache::class);
    $cache->preloadFraudStatuses($records);
    $cache->preloadFraudStatuses($records);

    $calls = $reader->readManyCalls();

    expect($calls)->toHaveCount(3)
        ->and(array_map(count(...), $calls))->toBe([100, 100, 5])
        ->and($cache->fraudStatus('fraud-batch-1', static fn (): ?string => 'fallback'))->toBe('clear')
        ->and($cache->fraudStatus('fraud-batch-205', static fn (): ?string => 'fallback'))->toBe('clear')
        ->and($cache->fraudStatus('fraud-batch-missing', static fn (): ?string => null))->toBeNull();
});

it('renders cached recipient labels without a synthetic model attribute in strict mode', function (): void {
    $program = RewardProgram::factory()->create();
    $user = User::factory()->create();
    $award = RewardAward::factory()->create([
        'program_id' => $program->getKey(),
        'recipient_type' => 'user',
        'recipient_id' => (string) $user->getKey(),
    ])->fresh();

    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        app(RewardAdminLookupCache::class)->preloadRecipients([$award]);

        expect($award->getAttributes())->not->toHaveKey('recipient_label')
            ->and(RewardAdminPresenter::recipientLabelFor($award))->toBe((string) $user->email);
    } finally {
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('uses the recipient id for a user without a populated label in strict mode', function (): void {
    $user = User::factory()->create(['email' => '', 'name' => '']);
    $recipientId = (string) $user->getKey();

    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        expect(app(RewardAdminLookupCache::class)->recipientLabel('user', $recipientId))->toBe($recipientId);
    } finally {
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('resolves non-user attributes and accessors without reading missing columns in strict mode', function (): void {
    $recipient = new class extends Model {};
    $recipient->setRawAttributes(['id' => '123', 'name' => 'Named recipient'], true);
    $recipient->exists = true;

    $accessorRecipient = new class extends Model
    {
        public function getDisplayNameAttribute(): string
        {
            return 'Accessor recipient';
        }
    };
    $accessorRecipient->setRawAttributes(['id' => '456'], true);
    $accessorRecipient->exists = true;

    $award = new RewardAward;
    $award->setRawAttributes(['recipient_id' => '123', 'recipient_type' => 'organization'], true);
    $award->setRelation('recipient', $recipient);

    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        $cache = app(RewardAdminLookupCache::class);

        expect($cache->labelForModel($recipient, '123'))->toBe('Named recipient')
            ->and(RewardAdminPresenter::recipientLabelFor($award))->toBe('Named recipient')
            ->and($cache->labelForModel($accessorRecipient, '456'))->toBe('Accessor recipient');
    } finally {
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('short-circuits empty recipient keys without executing SQL in strict mode', function (): void {
    $cache = app(RewardAdminLookupCache::class);
    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect($cache->recipientLabel('user', ''))->toBe('')
            ->and($cache->recipientLabel('', '123'))->toBe('123')
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('renders an appeal recipient from its eager-loaded award in strict mode', function (): void {
    $staff = User::factory()->create();
    $staff->assignRole(Role::findOrCreate('admin', 'web'));
    $user = User::factory()->create();
    $program = RewardProgram::factory()->create();
    $award = RewardAward::factory()->create([
        'program_id' => $program->getKey(),
        'recipient_type' => 'user',
        'recipient_id' => (string) $user->getKey(),
    ]);
    $appeal = RewardAppeal::factory()->create(['award_id' => $award->getKey()])->load('award');

    $previous = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();

    try {
        $cache = app(RewardAdminLookupCache::class);
        $cache->preloadRecipientsViaAward([$appeal]);

        expect($appeal->getAttributes())->not->toHaveKey('recipient_label')
            ->and($cache->awardRecipientLabel((string) $award->getKey()))->toBe((string) $user->email);

        Livewire::actingAs($staff)
            ->test(ListRewardAppeals::class)
            ->assertCanSeeTableRecords([$appeal])
            ->assertSee((string) $user->email);
    } finally {
        Model::preventAccessingMissingAttributes($previous);
    }
});

it('does not query UUID-backed recipients for malformed identities or numeric strings', function (): void {
    $cache = app(RewardAdminLookupCache::class);
    OwnerContext::resolve();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect($cache->recipientLabel('user', '42'))->toBe('42')
            ->and($cache->recipientLabel('user', 'invalid-uuid'))->toBe('invalid-uuid')
            ->and(DB::getQueryLog())->toBe([]);
    } finally {
        DB::disableQueryLog();
    }
});

it('does not repeat missing award lookups and preserves caller-specific fallback labels', function (): void {
    $cache = app(RewardAdminLookupCache::class);
    $awardId = (string) Str::uuid();
    $record = (new RewardAppeal)->forceFill(['award_id' => $awardId]);

    OwnerContext::resolve();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $cache->preloadRecipientsViaAward([$record]);
        $cache->preloadRecipientsViaAward([$record]);

        expect(DB::getQueryLog())->toHaveCount(1)
            ->and($cache->awardRecipientLabel($awardId, 'first'))->toBe('first')
            ->and($cache->awardRecipientLabel($awardId, 'second'))->toBe('second');
    } finally {
        DB::disableQueryLog();
    }
});
