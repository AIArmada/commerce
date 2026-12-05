<?php

declare(strict_types=1);

use AIArmada\FilamentAuthz\FilamentAuthzPlugin;
use AIArmada\FilamentAuthz\Resources\RoleResource;
use Filament\Panel;

describe('Multi-Panel Support', function (): void {
    it('can be scoped to tenant', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->scopeToTenant();

        expect($plugin->isScopedToTenant())->toBeTrue();
    });

    it('can disable tenant scoping', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->scopeToTenant(false);

        expect($plugin->isScopedToTenant())->toBeFalse();
    });

    it('can use closure for tenant scoping', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->scopeToTenant(fn () => true);

        expect($plugin->isScopedToTenant())->toBeTrue();
    });

    it('returns null panel when not registered', function (): void {
        $plugin = FilamentAuthzPlugin::make();

        expect($plugin->getPanel())->toBeNull();
    });
});

describe('Plugin Configuration', function (): void {
    it('registers the role resource only when enabled', function (): void {
        $plugin = FilamentAuthzPlugin::make();
        $enabledPanel = Panel::make()->id('roles-enabled');
        $disabledPanel = Panel::make()->id('roles-disabled');

        $plugin->roleResource()->register($enabledPanel);
        $plugin->roleResource(false)->register($disabledPanel);

        expect($enabledPanel->getResources())->toContain(RoleResource::class)
            ->and($disabledPanel->getResources())->not->toContain(RoleResource::class);
    });

    it('can use fluent interface chaining', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->roleResource()
            ->permissionResource()
            ->navigationGroup('Access Control')
            ->navigationIcon('heroicon-o-lock-closed')
            ->navigationSort(5)
            ->gridColumns(3)
            ->checkboxListColumns(4)
            ->resourcesTab()
            ->pagesTab()
            ->widgetsTab()
            ->customPermissionsTab()
            ->scopeToTenant();

        expect($plugin)->toBeInstanceOf(FilamentAuthzPlugin::class);
        expect($plugin->getNavigationGroup())->toBe('Access Control');
        expect($plugin->getNavigationIcon())->toBe('heroicon-o-lock-closed');
        expect($plugin->getNavigationSort())->toBe(5);
        expect($plugin->getGridColumns())->toBe(3);
        expect($plugin->getCheckboxListColumns())->toBe(4);
        expect($plugin->isScopedToTenant())->toBeTrue();
    });
});
