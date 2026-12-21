<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\Permission as AuthzPermission;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentAuthz\Authz;
use AIArmada\FilamentAuthz\Concerns\HasPageAuthz;
use AIArmada\FilamentAuthz\Concerns\HasWidgetAuthz;
use AIArmada\FilamentAuthz\Facades\FilamentAuthz;
use AIArmada\FilamentAuthz\Forms\Components\PermissionTabFactory;
use AIArmada\FilamentAuthz\Resources\PermissionResource;
use AIArmada\FilamentAuthz\Resources\RoleResource;
use AIArmada\FilamentAuthz\Resources\UserResource;
use AIArmada\FilamentAuthz\Services\EntityDiscoveryService;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Widgets\Widget;

class DiscoveryOptInPage extends Page
{
    use HasPageAuthz;

    protected string $view = 'filament-authz::tests.page';
}

class DiscoveryPlainPage extends Page
{
    protected string $view = 'filament-authz::tests.page';
}

class DiscoveryOptInWidget extends Widget
{
    use HasWidgetAuthz;

    protected string $view = 'filament-authz::tests.widget';
}

class DiscoveryPlainWidget extends Widget
{
    protected string $view = 'filament-authz::tests.widget';
}

class DiscoveryCustomUser extends User {}

describe('unified discovery', function (): void {
    it('discovers only pages and widgets that opt in', function (): void {
        $panel = Panel::make()->id('unified-discovery')
            ->pages([DiscoveryOptInPage::class, DiscoveryPlainPage::class])
            ->widgets([DiscoveryOptInWidget::class, DiscoveryPlainWidget::class]);

        $discovery = app(EntityDiscoveryService::class);

        expect($discovery->discoverPages($panel)->pluck('class')->all())->toBe([DiscoveryOptInPage::class])
            ->and($discovery->discoverPages($panel)->pluck('permission')->all())->toBe(['page.discoveryOptInPage'])
            ->and($discovery->discoverWidgets($panel)->pluck('class')->all())->toBe([DiscoveryOptInWidget::class])
            ->and($discovery->discoverWidgets($panel)->pluck('permission')->all())->toBe(['widget.discoveryOptInWidget'])
            ->and(app(Authz::class)->getPages($panel)->pluck('permission')->all())->toBe(['page.discoveryOptInPage'])
            ->and(app(Authz::class)->getWidgetPermission(DiscoveryPlainWidget::class, $panel))->toBeNull()
            ->and(app(Authz::class)->getPagePermission(DiscoveryOptInPage::class, $panel))->toBe('page.discoveryOptInPage');
    });

    it('merges catalog model actions and extra actions into resource discovery', function (): void {
        app(PermissionCatalog::class)->registerModelActions(RoleResource::getModel(), ['export']);
        config()->set('filament-authz.resources.extra_actions', [
            RoleResource::class => ['purge'],
        ]);

        $panel = Panel::make()->id('catalog-resources')->resources([RoleResource::class]);

        $resources = app(Authz::class)->getResources($panel);
        $role = $resources->firstWhere('class', RoleResource::class);
        $discoveryRole = app(EntityDiscoveryService::class)->discoverResourceEntities($panel)
            ->firstWhere('class', RoleResource::class);

        expect($role)->not->toBeNull()
            ->and($role['permissions'])->toHaveKeys(['role.viewAny', 'role.export', 'role.purge'])
            ->and($role['actions'])->toHaveKey('export')
            ->and($role['model'])->toBe(RoleResource::getModel())
            ->and($discoveryRole['permissions'])->toBe($role['permissions'])
            ->and(app(Authz::class)->getResourcePermissions(RoleResource::class, $panel))->toHaveKey('role.export');
    });

    it('exposes catalog capabilities through discovery and discovered names', function (): void {
        app(PermissionCatalog::class)->registerCapability('signal-report.deliverEmail', 'Deliver email', 'Signals');
        config()->set('authz.custom_permissions', [
            'signal-report.export' => 'Export report',
        ]);

        expect(app(EntityDiscoveryService::class)->discoverCapabilities())->toMatchArray([
            'signal-report.deliverEmail' => 'Deliver email',
            'signal-report.export' => 'Export report',
        ])
            ->and(FilamentAuthz::getAllPermissions())->toContain('signal-report.deliverEmail')
            ->and(PermissionTabFactory::getDiscoveredPermissionNames())->toContain('signal-report.deliverEmail');
    });

    it('derives the user resource subject from the configured user model', function (): void {
        config()->set('filament-authz.user_resource.model', DiscoveryCustomUser::class);
        setPermissionsTeamId(null);

        $panel = Panel::make()->id('custom-user-resources')->resources([UserResource::class]);
        $resource = app(EntityDiscoveryService::class)->discoverResourceEntities($panel)
            ->firstWhere('class', UserResource::class);

        expect($resource)->not->toBeNull()
            ->and($resource['subject'])->toBe('DiscoveryCustomUser')
            ->and($resource['permissions'])->toHaveKeys(['discovery-custom-user.viewAny']);

        $user = User::factory()->create();
        $this->actingAs($user);
        $check = new ReflectionMethod(UserResource::class, 'checkAbility');
        $check->setAccessible(true);

        $user->givePermissionTo(AuthzPermission::findOrCreate('user.viewAny', 'web'));

        expect($check->invoke(null, 'viewAny'))->toBeFalse();

        $user->givePermissionTo(AuthzPermission::findOrCreate('discovery-custom-user.viewAny', 'web'));

        expect($check->invoke(null, 'viewAny'))->toBeTrue();
    });

    it('matches discovery subjects for role, permission, and user resources when subject mode is resource', function (): void {
        config()->set('filament-authz.resources.subject', 'resource');
        config()->set('filament-authz.user_resource.model', DiscoveryCustomUser::class);
        setPermissionsTeamId(null);

        $user = User::factory()->create();
        $this->actingAs($user);

        expect(FilamentAuthz::getResourceSubject(RoleResource::class))->toBe('Role')
            ->and(FilamentAuthz::getResourcePermission(RoleResource::class, 'viewAny'))->toBe('role.viewAny')
            ->and(FilamentAuthz::getResourceSubject(PermissionResource::class))->toBe('Permission')
            ->and(FilamentAuthz::getResourcePermission(PermissionResource::class, 'viewAny'))->toBe('permission.viewAny')
            ->and(FilamentAuthz::getResourceSubject(UserResource::class))->toBe('User')
            ->and(FilamentAuthz::getResourcePermission(UserResource::class, 'viewAny'))->toBe('user.viewAny');

        $user->givePermissionTo(AuthzPermission::findOrCreate('role.viewAny', 'web'));
        $user->givePermissionTo(AuthzPermission::findOrCreate('discovery-custom-user.viewAny', 'web'));

        expect(RoleResource::canViewAny())->toBeTrue()
            ->and(UserResource::canViewAny())->toBeFalse();

        $user->givePermissionTo(AuthzPermission::findOrCreate('user.viewAny', 'web'));

        expect(UserResource::canViewAny())->toBeTrue();
    });
});
