<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Actions\ResolveOwnedModelOrFailAction;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('commerce-support.owner.enabled', true);

    Schema::dropIfExists('resolve_owned_model_action_fixtures');
    Schema::create('resolve_owned_model_action_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('owner');
        $table->string('label');
        $table->timestamps();
    });
});

it('resolves only the matching owner record', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-resolve-owned-action@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-resolve-owned-cross@example.com',
        'password' => 'secret',
    ]);

    $ownerRecord = OwnerContext::withOwner($ownerA, fn () => ResolveOwnedModelFixture::query()->create([
        'label' => 'owner-a',
    ]));

    $resolved = ResolveOwnedModelOrFailAction::run(
        modelClass: ResolveOwnedModelFixture::class,
        id: (string) $ownerRecord->getKey(),
        owner: $ownerA,
    );

    expect($resolved->getKey())->toBe($ownerRecord->getKey())
        ->and($resolved->label)->toBe('owner-a');

    expect(fn () => ResolveOwnedModelOrFailAction::run(
        modelClass: ResolveOwnedModelFixture::class,
        id: (string) $ownerRecord->getKey(),
        owner: $ownerB,
    ))->toThrow(AuthorizationException::class);
});

final class ResolveOwnedModelFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'resolve_owned_model_action_fixtures';
    }
}

it('locks duplicate owner record ids without weakening missing record rejection', function (): void {
    $owner = User::factory()->create();
    OwnerContext::withOwner($owner, function (): void {
        $record = ResolveOwnedModelFixture::query()->create(['label' => 'duplicate']);
        $id = (string) $record->getKey();
        $action = app(ResolveOwnedModelOrFailAction::class);

        $record->getConnection()->transaction(function () use ($action, $id): void {
            $action->lockAll(ResolveOwnedModelFixture::class, [$id, $id]);
            expect(fn () => $action->lockAll(ResolveOwnedModelFixture::class, [$id, $id, '99999999']))
                ->toThrow(AuthorizationException::class);
        });

        expect($record->refresh()->label)->toBe('duplicate');
    });
});

final class ResolveOwnedUuidFixture extends Model
{
    use HasOwner;
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'resolve_owned_uuid_action_fixtures';
    }
}

it('locks case-variant UUID references without weakening owner or missing record rejection', function (): void {
    Schema::dropIfExists('resolve_owned_uuid_action_fixtures');
    Schema::create('resolve_owned_uuid_action_fixtures', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableMorphs('owner');
        $table->timestamps();
    });

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $record = OwnerContext::withOwner($owner, fn () => ResolveOwnedUuidFixture::query()->create([
        'id' => '018f0000-0000-7000-8000-abcdef123456',
    ]));
    $foreign = OwnerContext::withOwner($other, fn () => ResolveOwnedUuidFixture::query()->create());
    $id = (string) $record->getKey();
    $upper = mb_strtoupper($id);
    $action = app(ResolveOwnedModelOrFailAction::class);

    OwnerContext::withOwner($owner, function () use ($record, $foreign, $action, $id, $upper): void {
        $record->getConnection()->transaction(function () use ($action, $foreign, $id, $upper): void {
            $action->lockAll(ResolveOwnedUuidFixture::class, [$upper, $id]);
            $action->lockAll(ResolveOwnedUuidFixture::class, [...array_fill(0, 201, $upper), $id]);

            expect(fn () => $action->lockAll(ResolveOwnedUuidFixture::class, [$upper, $id, (string) $foreign->getKey()]))
                ->toThrow(AuthorizationException::class)
                ->and(fn () => $action->lockAll(ResolveOwnedUuidFixture::class, [$upper, $id, (string) Str::uuid()]))
                ->toThrow(AuthorizationException::class)
                ->and(fn () => $action->lockAll(ResolveOwnedUuidFixture::class, [$id, ' ' . $id]))
                ->toThrow(AuthorizationException::class);
        });
    });
});

final class ResolveOwnedNonUuidKeyFixture extends Model
{
    use HasOwner;
    use HasUuids;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'resolve_owned_model_action_fixtures';
    }

    public function uniqueIds(): array
    {
        return [];
    }
}

it('rejects malformed integer lock keys before Eloquent can coerce them', function (): void {
    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function (): void {
        $record = ResolveOwnedNonUuidKeyFixture::query()->create(['id' => 7, 'label' => 'integer-key']);
        $action = app(ResolveOwnedModelOrFailAction::class);

        $record->getConnection()->transaction(function () use ($action): void {
            $action->lockAll(ResolveOwnedNonUuidKeyFixture::class, ['7']);

            foreach (['7garbage', '7.0', '7e0', '9223372036854775808', ' 7', (string) Str::uuid(), 7, null, false, []] as $invalid) {
                expect(fn () => $action->lockAll(ResolveOwnedNonUuidKeyFixture::class, [$invalid]))
                    ->toThrow(AuthorizationException::class);
            }

            $action->lockAll(ResolveOwnedNonUuidKeyFixture::class, ['7', '+007']);
        });
    });
});

it('rejects a UUID input when a model does not declare a UUID primary key', function (): void {
    Schema::dropIfExists('resolve_owned_model_action_fixtures');
    Schema::create('resolve_owned_model_action_fixtures', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableMorphs('owner');
        $table->string('label');
        $table->timestamps();
    });

    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function (): void {
        expect(fn () => app(ResolveOwnedModelOrFailAction::class)->lockAll(ResolveOwnedNonUuidKeyFixture::class, [(string) Str::uuid()]))
            ->toThrow(AuthorizationException::class);
    });
});
