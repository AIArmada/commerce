<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Api\AuthorizationApi;
use AIArmada\Authz\Features\Authorization\Authz as CoreAuthz;
use AIArmada\Authz\Services\PermissionKeyBuilder;
use AIArmada\FilamentAuthz\Authz;
use AIArmada\FilamentAuthz\Facades\FilamentAuthz;
use AIArmada\FilamentAuthz\Services\EntityDiscoveryService;
use Filament\Panel;
use Filament\PanelRegistry;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3) . '/Support/OctaneEventShims.php';

beforeEach(function (): void {
    $this->authz = new Authz(app(EntityDiscoveryService::class));
});

describe('Authz Service', function (): void {
    it('exposes discovery through the named FilamentAuthz facade', function (): void {
        $reflection = new ReflectionMethod(FilamentAuthz::class, 'getFacadeAccessor');

        expect(class_exists(FilamentAuthz::class))->toBeTrue()
            ->and(class_exists('AIArmada\\FilamentAuthz\\Facades\\Authz'))->toBeFalse()
            ->and($reflection->invoke(null))->toBe(Authz::class);
    });

    it('does not carry permission discovery cache into the next request lifecycle', function (): void {
        $first = app(Authz::class);
        expect($first)->toBe(app(Authz::class));
        $permissionCache = new ReflectionProperty(Authz::class, 'permissionCache');
        $permissionCache->setValue($first, [
            'page' => [
                'StalePage_default' => 'page.stale',
            ],
        ]);

        expect($first->getPagePermission('StalePage'))->toBe('page.stale');

        app()->forgetScopedInstances();

        $second = app(Authz::class);

        expect($second)->not->toBe($first)
            ->and($second->getPagePermission('StalePage'))->toBeNull();
    });

    it('can build permission keys', function (): void {
        $permission = $this->authz->buildPermissionKey('Order', 'view');

        expect($permission)->toBe('order.view');
    });

    it('builds canonical keys across core Authz, AuthorizationApi, FilamentAuthz, and EntityDiscoveryService', function (): void {
        $coreAuthz = app(CoreAuthz::class);
        $authorizationApi = app(AuthorizationApi::class);
        $filamentAuthz = app(Authz::class);
        $discovery = app(EntityDiscoveryService::class);

        $panel = Panel::make()->id('hook-panel')->path('hook-panel');
        app(PanelRegistry::class)->register($panel);
        config()->set('filament-authz.panels.prefix', 'panel');

        expect($coreAuthz->buildPermissionKey('Order', 'view'))->toBe('order.view')
            ->and($authorizationApi->buildPermissionKey('Order', 'view'))->toBe('order.view')
            ->and($filamentAuthz->buildPermissionKey('Order', 'view'))->toBe('order.view')
            ->and(app(PermissionKeyBuilder::class)->build('Order', 'view'))->toBe('order.view')
            ->and($discovery->discoverPanels()->pluck('permission')->all())->toContain('panel.hookPanel');
    });

    it('can get custom permissions from config', function (): void {
        config()->set('authz.custom_permissions', [
            'export_data' => 'Export Data',
            'approve_posts',
        ]);

        $custom = $this->authz->getCustomPermissions();

        expect($custom)->toBeArray();
        expect($custom)->toHaveKey('export_data');
        expect($custom['export_data'])->toBe('Export Data');
        expect($custom)->toHaveKey('approve_posts');
    });

    it('can clear cache', function (): void {
        $permissionCache = new ReflectionProperty(Authz::class, 'permissionCache');
        $discoveryCache = new ReflectionProperty(Authz::class, 'discoveryCache');

        $permissionCache->setValue($this->authz, ['page' => ['StalePage_default' => 'page.stale']]);
        $discoveryCache->setValue($this->authz, ['admin_resources' => collect()]);

        $this->authz->clearCache();

        expect($permissionCache->getValue($this->authz))->toBe([])
            ->and($discoveryCache->getValue($this->authz))->toBe([]);
    });

    it('returns empty collection when panel is null', function (): void {
        $resources = $this->authz->getResources(null);
        $pages = $this->authz->getPages(null);
        $widgets = $this->authz->getWidgets(null);

        expect($resources)->toBeEmpty();
        expect($pages)->toBeEmpty();
        expect($widgets)->toBeEmpty();
    });
});

describe('Permission Key Builder', function (): void {
    it('builds canonical kebab subject and camel action keys', function (string $subject, string $action, string $expected): void {
        $builder = new PermissionKeyBuilder;

        expect($builder->build($subject, $action))->toBe($expected);
    })->with([
        'multiword resource' => ['OrderItem', 'viewAny', 'order-item.viewAny'],
        'single word resource' => ['User', 'viewAny', 'user.viewAny'],
        'saved signal report' => ['SavedSignalReport', 'viewAny', 'saved-signal-report.viewAny'],
        'kebab subject single action' => ['signal-report', 'view', 'signal-report.view'],
        'page key' => ['page', 'SignalsDashboard', 'page.signalsDashboard'],
        'panel key' => ['panel', 'admin', 'panel.admin'],
        'dotted action preserved' => ['signal-report', 'deliver.email', 'signal-report.deliver.email'],
        'kebab action camelized' => ['commerce-support', 'delete-report', 'commerce-support.deleteReport'],
        'dotted subject and kebab action' => ['shipping.shipments', 'print-label', 'shipping.shipments.printLabel'],
    ]);
});

describe('request cache flushing', function (): void {
    it('clears the authz discovery caches without wiping the shared spatie cache store', function (string $eventClass): void {
        $authz = app(Authz::class);
        $discoveryCache = new ReflectionProperty(Authz::class, 'discoveryCache');
        $permissionCache = new ReflectionProperty(Authz::class, 'permissionCache');

        $registrar = app(PermissionRegistrar::class);
        $registrar->getCacheRepository()->put($registrar->cacheKey, 'sentinel');

        $discoveryCache->setValue($authz, ['admin_resources' => collect()]);
        $permissionCache->setValue($authz, ['page' => ['Stale_default' => 'page.stale']]);

        event(new $eventClass(app(), request()));

        expect($discoveryCache->getValue($authz))->toBe([])
            ->and($permissionCache->getValue($authz))->toBe([])
            ->and($registrar->getCacheRepository()->get($registrar->cacheKey))->toBe('sentinel');
    })->with([
        RequestReceived::class,
        RequestTerminated::class,
    ]);
});
