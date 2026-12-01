<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Illuminate\Database\Eloquent\Model;

beforeEach(function (): void {
    config()->set('commerce-support.owner', [
        'enabled' => null,
        'include_global' => null,
        'auto_assign_on_create' => null,
        'owner_type_column' => null,
        'owner_id_column' => null,
    ]);
    config()->set('owner-factory-test.owner', []);
});

it('uses canonical defaults when every tier is unset', function (): void {
    expect(OwnerScopeConfigFactory::fromGlobal())->toEqual(new OwnerScopeConfig)
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner'))->toEqual(new OwnerScopeConfig)
        ->and(OwnerScopeConfigFactory::forModelClass(OwnerFactoryImplicitModel::class))->toEqual(new OwnerScopeConfig);
});

it('inherits all five global settings', function (): void {
    config()->set('commerce-support.owner', [
        'enabled' => true,
        'include_global' => true,
        'auto_assign_on_create' => false,
        'owner_type_column' => 'tenant_type',
        'owner_id_column' => 'tenant_id',
    ]);

    $expected = new OwnerScopeConfig(true, true, null, 'tenant_type', 'tenant_id', false);

    expect(OwnerScopeConfigFactory::fromGlobal())->toEqual($expected)
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner'))->toEqual($expected)
        ->and(OwnerScopeConfigFactory::forModelClass(OwnerFactoryImplicitModel::class))->toEqual($expected);
});

it('preserves both boolean values and resolves null package values independently', function (): void {
    config()->set('commerce-support.owner', [
        'enabled' => true,
        'include_global' => false,
        'auto_assign_on_create' => true,
        'owner_type_column' => 'global_type',
        'owner_id_column' => 'global_id',
    ]);
    config()->set('owner-factory-test.owner', [
        'enabled' => false,
        'include_global' => true,
        'auto_assign_on_create' => false,
        'owner_type_column' => 'package_type',
        'owner_id_column' => null,
    ]);

    expect(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner'))
        ->toEqual(new OwnerScopeConfig(false, true, null, 'package_type', 'global_id', false));

    config()->set('commerce-support.owner.enabled', false);
    config()->set('owner-factory-test.owner.enabled', true);

    expect(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner')->enabled)->toBeTrue();

    config()->set('owner-factory-test.owner.enabled', null);

    expect(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner')->enabled)->toBeFalse();
});

it('prioritizes explicit model overrides over package and global configuration', function (): void {
    config()->set('commerce-support.owner.enabled', true);
    config()->set('owner-factory-test.owner', [
        'enabled' => true,
        'include_global' => false,
        'auto_assign_on_create' => true,
        'owner_type_column' => 'package_type',
        'owner_id_column' => 'package_id',
    ]);

    expect(OwnerScopeConfigFactory::forModelClass(OwnerFactoryExplicitModel::class))
        ->toEqual(new OwnerScopeConfig(false, true, null, 'model_type', 'model_id', false))
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner', enabled: true, includeGlobal: false)->enabled)->toBeTrue();

    config()->set('owner-factory-test.owner.enabled', false);

    expect(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner', enabled: true)->enabled)->toBeTrue();
});

it('inherits individual settings when overrides are partial', function (): void {
    config()->set('commerce-support.owner.enabled', true);
    config()->set('commerce-support.owner.include_global', false);
    config()->set('owner-factory-test.owner.include_global', true);

    expect(OwnerScopeConfigFactory::forModelClass(OwnerFactoryPackageModel::class))
        ->toEqual(new OwnerScopeConfig(true, true));
});

it('normalizes string booleans without treating false as truthy', function (): void {
    config()->set('commerce-support.owner.enabled', 'true');
    config()->set('owner-factory-test.owner.enabled', 'false');
    config()->set('owner-factory-test.owner.auto_assign_on_create', 'false');

    expect(OwnerScopeConfigFactory::fromGlobal()->enabled)->toBeTrue()
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner')->enabled)->toBeFalse()
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner')->autoAssignOnCreate)->toBeFalse();
});

it('inherits global settings when package values are blank', function (string $blank): void {
    config()->set('commerce-support.owner', [
        'enabled' => true,
        'include_global' => true,
        'auto_assign_on_create' => false,
        'owner_type_column' => 'tenant_type',
        'owner_id_column' => 'tenant_id',
    ]);
    config()->set('owner-factory-test.owner', [
        'enabled' => $blank,
        'include_global' => $blank,
        'auto_assign_on_create' => $blank,
        'owner_type_column' => $blank,
        'owner_id_column' => $blank,
    ]);

    expect(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner'))
        ->toEqual(new OwnerScopeConfig(true, true, null, 'tenant_type', 'tenant_id', false));
})->with(['', '   ']);

it('uses canonical defaults when global values are blank', function (string $blank): void {
    config()->set('commerce-support.owner', [
        'enabled' => $blank,
        'include_global' => $blank,
        'auto_assign_on_create' => $blank,
        'owner_type_column' => $blank,
        'owner_id_column' => $blank,
    ]);

    expect(OwnerScopeConfigFactory::fromGlobal())->toEqual(new OwnerScopeConfig)
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner'))->toEqual(new OwnerScopeConfig);
})->with(['', '   ']);

it('trims configured and explicit values without discarding false', function (): void {
    config()->set('commerce-support.owner', [
        'enabled' => ' true ',
        'include_global' => ' true ',
        'auto_assign_on_create' => ' false ',
        'owner_type_column' => ' tenant_type ',
        'owner_id_column' => ' tenant_id ',
    ]);
    config()->set('owner-factory-test.owner', [
        'enabled' => ' false ',
        'owner_type_column' => ' package_type ',
    ]);

    expect(OwnerScopeConfigFactory::fromGlobal())
        ->toEqual(new OwnerScopeConfig(true, true, null, 'tenant_type', 'tenant_id', false))
        ->and(OwnerScopeConfigFactory::fromConfig('owner-factory-test.owner', ownerIdColumn: ' model_id '))
        ->toEqual(new OwnerScopeConfig(false, true, null, 'package_type', 'model_id', false));
});

it('rejects blank explicit column names', function (string $blank): void {
    expect(fn () => OwnerScopeConfigFactory::fromConfig(ownerTypeColumn: $blank))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => OwnerScopeConfigFactory::fromConfig(ownerIdColumn: $blank))
        ->toThrow(InvalidArgumentException::class);
})->with(['', '   ']);

it('caches property metadata per model but reads live static overrides', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    try {
        expect(OwnerFactoryMutableModel::ownerScopeConfig()->enabled)->toBeFalse();

        OwnerFactoryMutableModel::$ownerScopeEnabled = true;

        expect(OwnerFactoryMutableModel::ownerScopeConfig()->enabled)->toBeTrue()
            ->and(OwnerFactoryMutableChild::ownerScopeConfig()->enabled)->toBeFalse();

        OwnerFactoryMutableModel::$ownerScopeEnabled = false;
        OwnerFactoryMutableChild::$ownerScopeEnabled = true;

        expect(OwnerFactoryMutableModel::ownerScopeConfig()->enabled)->toBeFalse()
            ->and(OwnerFactoryMutableChild::ownerScopeConfig()->enabled)->toBeTrue();

        OwnerFactoryMutableModel::$ownerScopeEnabled = null;
        config()->set('commerce-support.owner.enabled', true);

        expect(OwnerFactoryMutableModel::ownerScopeConfig()->enabled)->toBeTrue();
    } finally {
        OwnerFactoryMutableModel::$ownerScopeEnabled = null;
        OwnerFactoryMutableChild::$ownerScopeEnabled = false;
    }
});

final class OwnerFactoryImplicitModel extends Model {}

final class OwnerFactoryPackageModel extends Model
{
    use HasOwnerScopeConfig;

    protected static string $ownerScopeConfigKey = 'owner-factory-test.owner';
}

final class OwnerFactoryExplicitModel extends Model
{
    use HasOwnerScopeConfig;

    protected static string $ownerScopeConfigKey = 'owner-factory-test.owner';

    protected static bool $ownerScopeEnabled = false;

    protected static bool $ownerScopeIncludeGlobal = true;

    protected static bool $ownerScopeAutoAssignOnCreate = false;

    protected static string $ownerScopeOwnerTypeColumn = 'model_type';

    protected static string $ownerScopeOwnerIdColumn = 'model_id';
}

class OwnerFactoryMutableModel extends Model
{
    use HasOwnerScopeConfig;

    public static ?bool $ownerScopeEnabled = null;
}

final class OwnerFactoryMutableChild extends OwnerFactoryMutableModel
{
    public static ?bool $ownerScopeEnabled = false;
}
