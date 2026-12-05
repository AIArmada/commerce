<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Contracts\OwnerScopeConfigurable;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\CommerceSupport\Tests\OwnerResolvers\FixedOwnerResolver;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('owner_scope_fixtures');
    Schema::create('owner_scope_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('owner');
        $table->string('owner_scope')->default('global');
        $table->string('label');
        $table->timestamps();
    });
});

it('applies the owner scope and supports explicit opt-out', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-scope@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-scope@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerA, fn () => OwnerScopedFixture::query()->create([
        'label' => 'owner-a',
    ]));

    OwnerContext::withOwner($ownerB, fn () => OwnerScopedFixture::query()->create([
        'label' => 'owner-b',
    ]));

    OwnerContext::withOwner(null, function (): void {
        OwnerScopedFixture::query()->create([
            'label' => 'global',
        ]);
    });

    OwnerContext::withOwner($ownerA, function (): void {
        $scoped = OwnerScopedFixture::query()
            ->orderBy('label')
            ->pluck('label')
            ->all();

        expect($scoped)->toBe(['owner-a']);

        $unscoped = OwnerScopedFixture::query()
            ->withoutOwnerScope()
            ->orderBy('label')
            ->pluck('label')
            ->all();

        expect($unscoped)->toBe(['global', 'owner-a', 'owner-b']);
    });

    OwnerContext::withOwner($ownerB, function (): void {
        $forOwner = OwnerScopedFixture::query()
            ->withoutOwnerScope()
            ->forOwner()
            ->orderBy('label')
            ->pluck('label')
            ->all();

        expect($forOwner)->toBe(['owner-b']);
    });
});

it('scopes query builder owner columns with optional include-global', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-query@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-query@example.com',
        'password' => 'secret',
    ]);

    DB::table('owner_scope_fixtures')->insert([
        [
            'label' => 'owner-a',
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => $ownerA->getKey(),
        ],
        [
            'label' => 'owner-b',
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => $ownerB->getKey(),
        ],
        [
            'label' => 'global',
            'owner_type' => null,
            'owner_id' => null,
        ],
    ]);

    $scoped = OwnerQuery::applyToQueryBuilder(DB::table('owner_scope_fixtures'), $ownerB, true)
        ->orderBy('label')
        ->pluck('label')
        ->all();

    expect($scoped)->toBe(['global', 'owner-b']);
});

it('defaults to excluding global rows for models without explicit config', function (): void {
    config()->set('commerce-support.owner.enabled', true);

    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-default-include-global@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerA, fn () => OwnerScopedNoConfigFixture::query()->create([
        'label' => 'owner-a',
    ]));

    OwnerContext::withOwner(null, function (): void {
        OwnerScopedNoConfigFixture::query()->create([
            'label' => 'global',
        ]);
    });

    $scopedDefault = OwnerScopedNoConfigFixture::query()
        ->withoutOwnerScope()
        ->forOwner($ownerA)
        ->orderBy('label')
        ->pluck('label')
        ->all();

    expect($scopedDefault)->toBe(['owner-a']);

    $scopedWithGlobal = OwnerScopedNoConfigFixture::query()
        ->withoutOwnerScope()
        ->forOwner($ownerA, true)
        ->orderBy('label')
        ->pluck('label')
        ->all();

    expect($scopedWithGlobal)->toBe(['global', 'owner-a']);
});

it('resolves default, custom-column and live model owner scope configurations', function (): void {
    $default = OwnerScopeConfigFactory::forModelClass(OwnerScopedNoConfigFixture::class);
    $custom = OwnerScopeConfigFactory::forModelClass(CustomColFixture::class);

    expect($default)->toEqual(OwnerScopeConfigFactory::fromGlobal())
        ->and($custom->ownerTypeColumn)->toBe('tenant_type')
        ->and($custom->ownerIdColumn)->toBe('tenant_id');

    config()->set('dynamic_owner_scope_test.enabled', false);
    expect(OwnerScopeConfigFactory::forModelClass(OwnerScopedDynamicFixture::class)->enabled)->toBeFalse();

    config()->set('dynamic_owner_scope_test.enabled', true);
    expect(OwnerScopeConfigFactory::forModelClass(OwnerScopedDynamicFixture::class)->enabled)->toBeTrue();
});

it('fails fast when owner scope is used without an owner or explicit global context', function (): void {
    app()->instance(OwnerResolverInterface::class, new FixedOwnerResolver(null));

    expect(fn () => OwnerScopedFixture::query()->count())
        ->toThrow(RuntimeException::class, 'requires an owner context');
});

it('treats null owner overrides as explicit global context', function (): void {
    OwnerContext::withOwner(null, function (): void {
        OwnerScopedFixture::query()->create([
            'label' => 'global',
        ]);
    });

    expect(OwnerContext::withOwner(null, fn () => OwnerScopedFixture::query()->pluck('label')->all()))
        ->toBe(['global']);
});

it('restores nested owner overrides', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-nested-context@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Owner B',
        'email' => 'owner-b-nested-context@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerA, function () use ($ownerA, $ownerB): void {
        expect(OwnerContext::resolve()?->is($ownerA))->toBeTrue();

        OwnerContext::withOwner(null, function () use ($ownerB): void {
            expect(OwnerContext::isExplicitGlobal())->toBeTrue();

            OwnerContext::withOwner($ownerB, function () use ($ownerB): void {
                expect(OwnerContext::resolve()?->is($ownerB))->toBeTrue();
            });

            expect(OwnerContext::isExplicitGlobal())->toBeTrue();
        });

        expect(OwnerContext::resolve()?->is($ownerA))->toBeTrue();
    });

    expect(OwnerContext::hasOverride())->toBeFalse();
});

it('protects global rows from owner-context writes', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-global-write@example.com',
        'password' => 'secret',
    ]);

    $global = OwnerContext::withOwner(null, fn () => OwnerScopedFixture::query()->create([
        'label' => 'global',
    ]));

    OwnerContext::withOwner($ownerA, function () use ($global, $ownerA): void {
        $global->label = 'changed';

        expect(fn () => $global->save())->toThrow(AuthorizationException::class);
        expect(fn () => $global->delete())->toThrow(AuthorizationException::class);

        $global->owner_type = $ownerA->getMorphClass();
        $global->owner_id = $ownerA->getKey();

        expect(fn () => $global->save())
            ->toThrow(InvalidArgumentException::class, 'Owner cannot be assigned to a persisted global');
    });

    OwnerContext::withOwner(null, function () use ($global): void {
        $freshGlobal = $global->fresh();

        expect($freshGlobal)->not->toBeNull();

        $freshGlobal->label = 'changed';
        $freshGlobal->save();

        expect($freshGlobal->fresh()?->label)->toBe('changed');
    });
});

it('computes hidden owner scope keys from owner columns', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Owner A',
        'email' => 'owner-a-owner-scope-key@example.com',
        'password' => 'secret',
    ]);

    $owned = OwnerContext::withOwner($ownerA, fn () => OwnerScopedKeyFixture::query()->create([
        'label' => 'owned',
    ]));

    $global = OwnerContext::withOwner(null, fn () => OwnerScopedKeyFixture::query()->create([
        'label' => 'global',
    ]));

    expect($owned->getAttribute('owner_scope'))->toBeString()->not->toBe('global')
        ->and($global->getAttribute('owner_scope'))->toBe('global');
});

final class OwnerScopedFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: true, includeGlobal: false);
    }
}

final class OwnerScopedKeyFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;
    use HasOwnerScopeKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: true, includeGlobal: false);
    }
}

final class OwnerScopedNoConfigFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }
}

it('instance helpers honour custom owner column names', function (): void {
    Schema::dropIfExists('custom_col_fixtures');
    Schema::create('custom_col_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('tenant');
        $table->string('label');
        $table->timestamps();
    });

    $owner = User::query()->create([
        'name' => 'Custom Col Owner',
        'email' => 'custom-col-owner@example.com',
        'password' => 'secret',
    ]);

    $unsaved = new CustomColFixture(['label' => 'new']);
    $unsaved->assignOwner($owner);

    expect($unsaved->hasOwner())->toBeTrue()
        ->and($unsaved->isGlobal())->toBeFalse()
        ->and($unsaved->belongsToOwner($owner))->toBeTrue();

    $model = OwnerContext::withOwner($owner, fn () => CustomColFixture::query()->create(['label' => 'owned']));

    expect($model->hasOwner())->toBeTrue()
        ->and($model->isGlobal())->toBeFalse()
        ->and($model->belongsToOwner($owner))->toBeTrue();

    expect(fn () => $model->removeOwner())
        ->toThrow(InvalidArgumentException::class, 'Owner cannot be removed from a persisted');

    $unsaved2 = new CustomColFixture(['label' => 'new2']);
    $unsaved2->assignOwner($owner);
    $unsaved2->removeOwner();
    expect($unsaved2->isGlobal())->toBeTrue();

    Schema::dropIfExists('custom_col_fixtures');
});

it('owner() relation honours custom owner column names', function (): void {
    Schema::dropIfExists('custom_col_fixtures');
    Schema::create('custom_col_fixtures', function (Blueprint $table): void {
        $table->id();
        $table->nullableMorphs('tenant');
        $table->string('label');
        $table->timestamps();
    });

    $owner = User::query()->create([
        'name' => 'Relation Owner',
        'email' => 'relation-owner@example.com',
        'password' => 'secret',
    ]);

    $model = OwnerContext::withOwner($owner, fn () => CustomColFixture::query()->create(['label' => 'rel-test']));

    $resolved = $model->owner;

    expect($resolved)->not->toBeNull()
        ->and($resolved->getKey())->toBe($owner->getKey());

    Schema::dropIfExists('custom_col_fixtures');
});

final class CustomColFixture extends Model
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'custom_col_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(
            enabled: true,
            includeGlobal: false,
            ownerTypeColumn: 'tenant_type',
            ownerIdColumn: 'tenant_id',
        );
    }
}

it('resolves the owner scope config dynamically instead of freezing it at boot', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Dynamic Owner A',
        'email' => 'dynamic-owner-a@example.com',
        'password' => 'secret',
    ]);

    DB::table('owner_scope_fixtures')->insert([
        ['label' => 'dynamic-owned', 'owner_type' => $ownerA->getMorphClass(), 'owner_id' => $ownerA->getKey()],
        ['label' => 'dynamic-global', 'owner_type' => null, 'owner_id' => null],
    ]);

    config()->set('dynamic_owner_scope_test.enabled', false);

    expect(OwnerScopedDynamicFixture::query()->count())->toBe(2);

    config()->set('dynamic_owner_scope_test.enabled', true);

    expect(OwnerContext::withOwner($ownerA, fn (): int => OwnerScopedDynamicFixture::query()->count()))->toBe(1);
});

it('qualifies global-only owner columns on joined queries', function (): void {
    DB::table('owner_scope_fixtures')->insert([
        ['label' => 'joined-global', 'owner_type' => null, 'owner_id' => null],
        ['label' => 'joined-owned', 'owner_type' => 'user', 'owner_id' => '018f0000-0000-7000-8000-000000000390'],
    ]);

    $labels = OwnerContext::withOwner(null, fn (): array => OwnerScopedFixture::query()
        ->join('owner_scope_fixtures as related', 'related.id', '=', 'owner_scope_fixtures.id')
        ->globalOnly()
        ->orderBy('owner_scope_fixtures.label')
        ->pluck('owner_scope_fixtures.label')
        ->all());

    expect($labels)->toBe(['joined-global']);
});

final class OwnerScopedDynamicFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return OwnerScopeConfigFactory::fromConfig('dynamic_owner_scope_test');
    }
}

it('does not stamp an ambient owner scope key when auto assignment is disabled', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Manual Owner A',
        'email' => 'manual-owner-a@example.com',
        'password' => 'secret',
    ]);

    $record = OwnerContext::withOwner($ownerA, fn (): NonAutoAssignOwnerKeyFixture => NonAutoAssignOwnerKeyFixture::query()->create([
        'label' => 'manual',
    ]));

    expect($record->getAttribute('owner_type'))->toBeNull()
        ->and($record->getAttribute('owner_id'))->toBeNull()
        ->and($record->getAttribute('owner_scope'))->toBe('global');
});

final class NonAutoAssignOwnerKeyFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwner;
    use HasOwnerScopeKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(enabled: true, includeGlobal: false, autoAssignOnCreate: false);
    }
}

it('derives a standalone scope key from the persisted owner tuple', function (): void {
    $owner = User::query()->create([
        'name' => 'Standalone Key Owner',
        'email' => 'standalone-key-owner@example.com',
        'password' => 'secret',
    ]);

    $global = OwnerContext::withOwner($owner, fn () => StandaloneOwnerKeyFixture::query()->create([
        'label' => 'global-key',
    ]));
    $owned = OwnerContext::withOwner($owner, fn () => StandaloneOwnerKeyFixture::query()->create([
        'label' => 'owned-key',
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]));

    expect($global->getAttribute('owner_type'))->toBeNull()
        ->and($global->getAttribute('owner_id'))->toBeNull()
        ->and($global->getAttribute('owner_scope'))->toBe(OwnerScopeKey::GLOBAL)
        ->and($owned->getAttribute('owner_scope'))->toBe(OwnerScopeKey::forOwner($owner));
});

it('uses custom owner columns on a standalone scope key model', function (): void {
    Schema::table('owner_scope_fixtures', function (Blueprint $table): void {
        $table->nullableMorphs('tenant');
    });

    $owner = User::query()->create([
        'name' => 'Standalone Custom Key Owner',
        'email' => 'standalone-custom-key-owner@example.com',
        'password' => 'secret',
    ]);

    $record = OwnerContext::withOwner($owner, fn () => StandaloneCustomOwnerKeyFixture::query()->create([
        'label' => 'custom-key',
        'tenant_type' => $owner->getMorphClass(),
        'tenant_id' => $owner->getKey(),
    ]));

    expect($record->getAttribute('owner_type'))->toBeNull()
        ->and($record->getAttribute('owner_id'))->toBeNull()
        ->and($record->getAttribute('owner_scope'))->toBe(OwnerScopeKey::forOwner($owner));
});

final class StandaloneOwnerKeyFixture extends Model
{
    use HasOwnerScopeKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }
}

final class StandaloneCustomOwnerKeyFixture extends Model implements OwnerScopeConfigurable
{
    use HasOwnerScopeKey;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_scope_fixtures';
    }

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(
            enabled: true,
            ownerTypeColumn: 'tenant_type',
            ownerIdColumn: 'tenant_id',
            autoAssignOnCreate: false,
        );
    }
}
