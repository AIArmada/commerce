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
