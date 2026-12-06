<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    config()->set('commerce-support.owner.enabled', true);

    Schema::dropIfExists('owner_write_guard_fixtures');
    Schema::create('owner_write_guard_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('owner');
        $table->string('label');
        $table->timestamps();
    });
});

it('resolves only records accessible to the owner context', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-write-guard@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-write-guard@example.com',
        'password' => 'secret',
    ]);

    $ownerRecord = OwnerContext::withOwner($ownerA, fn () => OwnerWriteGuardFixture::query()->create([
        'label' => 'owner-a',
    ]));

    $globalRecord = OwnerContext::withOwner(null, fn () => OwnerWriteGuardFixture::query()->create([
        'label' => 'global',
    ]));

    $resolved = OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardFixture::class, (string) $ownerRecord->getKey(), $ownerA);

    expect($resolved->getKey())->toBe($ownerRecord->getKey())
        ->and($resolved->label)->toBe('owner-a');

    $resolvedGlobal = OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardFixture::class, (string) $globalRecord->getKey(), $ownerB, true);

    expect($resolvedGlobal->getKey())->toBe($globalRecord->getKey());

    expect(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardFixture::class, (string) $ownerRecord->getKey(), $ownerB))
        ->toThrow(AuthorizationException::class);
});

it('throws when the model does not implement owner scoping', function (): void {
    expect(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardUnscopedFixture::class, '1'))
        ->toThrow(InvalidArgumentException::class, 'does not implement owner scoping');
});

it('throws when the model has owner scoping disabled', function (): void {
    expect(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardDisabledFixture::class, '1'))
        ->toThrow(InvalidArgumentException::class, 'has owner scoping disabled');
});

final class OwnerWriteGuardFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_write_guard_fixtures';
    }
}

/** Model with no owner scoping at all — plain Eloquent model. */
final class OwnerWriteGuardUnscopedFixture extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_write_guard_fixtures';
    }
}

/** Model that has ownerScopeConfig() but with enabled=false. */
final class OwnerWriteGuardDisabledFixture extends Model
{
    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_write_guard_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: false);
    }
}

it('resolves and rejects records through a pinned owner config without relying on ambient context', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Pinned Owner A',
        'email' => 'write-guard-pinned-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Pinned Owner B',
        'email' => 'write-guard-pinned-b@example.com',
        'password' => 'secret',
    ]);

    $ownedRecord = OwnerContext::withOwner($ownerA, fn () => OwnerWriteGuardPinnedFixture::query()->create([
        'label' => 'pinned-owned',
    ]));

    $foreignRecord = OwnerContext::withOwner($ownerB, fn () => OwnerWriteGuardPinnedFixture::query()->create([
        'label' => 'pinned-foreign',
    ]));

    OwnerWriteGuardPinnedFixture::$owner = $ownerA;

    try {
        OwnerContext::withOwner($ownerB, function () use ($foreignRecord, $ownedRecord): void {
            expect(OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardPinnedFixture::class, (string) $ownedRecord->getKey())->getKey())
                ->toBe($ownedRecord->getKey());

            expect(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardPinnedFixture::class, (string) $foreignRecord->getKey()))
                ->toThrow(AuthorizationException::class);
        });
    } finally {
        OwnerWriteGuardPinnedFixture::$owner = null;
    }
});

final class OwnerWriteGuardPinnedFixture extends Model
{
    use HasOwner;

    public static ?Model $owner = null;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_write_guard_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: true, owner: EloquentRecordReference::fromModel(self::$owner));
    }
}

final class OwnerWriteGuardUuidFixture extends Model
{
    use HasOwner;
    use HasUuids;
}

it('rejects malformed UUIDs without executing an owner-scoped lookup', function (): void {
    expect(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardUuidFixture::class, 'not-a-uuid', null))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerWriteGuard::findOrFailForOwner(OwnerWriteGuardUuidFixture::class, 42, null))
        ->toThrow(AuthorizationException::class);
});
