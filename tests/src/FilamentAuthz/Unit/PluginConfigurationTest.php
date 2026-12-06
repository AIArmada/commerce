<?php

declare(strict_types=1);

use AIArmada\FilamentAuthz\FilamentAuthzPlugin;
use AIArmada\FilamentAuthz\Resources\PermissionResource;
use AIArmada\FilamentAuthz\Resources\RoleResource;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Mockery\MockInterface;

it('honors explicit tab visibility overrides', function (): void {
    $plugin = FilamentAuthzPlugin::make();

    $plugin->resourcesTab()->pagesTab()->widgetsTab()->customPermissionsTab();

    expect($plugin->shouldShowResourcesTab())->toBeTrue()
        ->and($plugin->shouldShowPagesTab())->toBeTrue()
        ->and($plugin->shouldShowWidgetsTab())->toBeTrue()
        ->and($plugin->shouldShowCustomPermissionsTab())->toBeTrue();

    $plugin->resourcesTab(false)->pagesTab(false)->widgetsTab(false)->customPermissionsTab(false);

    expect($plugin->shouldShowResourcesTab())->toBeFalse()
        ->and($plugin->shouldShowPagesTab())->toBeFalse()
        ->and($plugin->shouldShowWidgetsTab())->toBeFalse()
        ->and($plugin->shouldShowCustomPermissionsTab())->toBeFalse();
});

describe('Permission Format Settings', function (): void {
    it('defaults the permission case to camel', function (): void {
        expect(FilamentAuthzPlugin::make()->getPermissionCase())->toBe('camel');
    });

    it('honors explicit permission format overrides', function (): void {
        $plugin = FilamentAuthzPlugin::make()->permissionSeparator(':');

        expect($plugin->getPermissionSeparator())->toBe(':');

        foreach (['snake', 'kebab', 'camel', 'pascal', 'upper_snake', 'lower'] as $case) {
            expect($plugin->permissionCase($case)->getPermissionCase())->toBe($case);
        }
    });
});

it('honors explicit and lazy discovery exclusions', function (): void {
    $plugin = FilamentAuthzPlugin::make()
        ->excludeResources([RoleResource::class, PermissionResource::class])
        ->excludePages([Dashboard::class])
        ->excludeWidgets([AccountWidget::class, FilamentInfoWidget::class]);

    expect($plugin->getExcludedResources())->toBe([RoleResource::class, PermissionResource::class])
        ->and($plugin->getExcludedPages())->toBe([Dashboard::class])
        ->and($plugin->getExcludedWidgets())->toBe([AccountWidget::class, FilamentInfoWidget::class]);

    $plugin->excludeResources(fn (): array => [RoleResource::class])
        ->excludePages(fn (): array => [Dashboard::class])
        ->excludeWidgets(fn (): array => [AccountWidget::class]);

    expect($plugin->getExcludedResources())->toBe([RoleResource::class])
        ->and($plugin->getExcludedPages())->toBe([Dashboard::class])
        ->and($plugin->getExcludedWidgets())->toBe([AccountWidget::class]);
});

describe('Navigation Settings', function (): void {
    it('can register navigation', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->registerNavigation();

        expect($plugin->shouldRegisterNavigation())->toBeTrue();
    });

    it('can disable navigation registration', function (): void {
        $plugin = FilamentAuthzPlugin::make()
            ->registerNavigation(false);

        expect($plugin->shouldRegisterNavigation())->toBeFalse();
    });
});

describe('Scope Option Configuration', function (): void {
    it('preserves lazy role scope option closures until the role resource resolves them', function (): void {
        $resolver = static fn (): array => ['scope-id' => 'Shared Scope'];
        $plugin = FilamentAuthzPlugin::make()
            ->roleScopeOptionsUsing($resolver);

        /** @var Panel&MockInterface $panel */
        $panel = Mockery::mock(Panel::class);
        $panel->shouldReceive('resources')->andReturn($panel);

        $plugin->register($panel);

        expect(config('filament-authz.role_resource.scope_options'))->toBe($resolver);
    });
});
