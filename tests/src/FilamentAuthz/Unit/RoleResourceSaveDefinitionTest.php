<?php

declare(strict_types=1);

use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\FilamentAuthz\Authz;
use AIArmada\FilamentAuthz\Concerns\HasPageAuthz;
use AIArmada\FilamentAuthz\Concerns\HasWidgetAuthz;
use AIArmada\FilamentAuthz\FilamentAuthzPlugin;
use AIArmada\FilamentAuthz\Forms\Components\PermissionTabFactory;
use AIArmada\FilamentAuthz\Resources\RoleResource;
use AIArmada\FilamentAuthz\Resources\RoleResource\Pages\CreateRole;
use AIArmada\FilamentAuthz\Resources\RoleResource\Pages\EditRole;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

class RoleSaveOptInPage extends Page
{
    use HasPageAuthz;

    protected string $view = 'filament-authz::tests.page';
}

class RoleSavePlainPage extends Page
{
    protected string $view = 'filament-authz::tests.page';
}

class RoleSaveOptInWidget extends Widget
{
    use HasWidgetAuthz;

    /** @var view-string */
    protected string $view = 'filament-authz::tests.widget';
}

class RoleSavePlainWidget extends Widget
{
    /** @var view-string */
    protected string $view = 'filament-authz::tests.widget';
}

/**
 * @param  list<class-string<Page>>  $extraPages
 * @param  list<class-string<Widget>>  $extraWidgets
 */
function registerRoleSavePanel(string $id, ?FilamentAuthzPlugin $plugin = null, array $extraPages = [], array $extraWidgets = []): Panel
{
    $panel = Panel::make()
        ->id($id)
        ->path($id)
        ->resources([RoleResource::class])
        ->pages([RoleSaveOptInPage::class, RoleSavePlainPage::class, ...$extraPages])
        ->widgets([RoleSaveOptInWidget::class, RoleSavePlainWidget::class, ...$extraWidgets]);

    if ($plugin !== null) {
        $panel->plugin($plugin);
    }

    app(PanelRegistry::class)->register($panel);
    Filament::setCurrentPanel($panel);
    app(Authz::class)->clearCache();

    return $panel;
}

beforeEach(function (): void {
    config()->set('authz.guards', ['web', 'api']);
    config()->set('authz.super_admin_role', 'super_admin');
    config()->set('authz.custom_permissions', []);
    config()->set('filament-authz.central_app', true);
    config()->set('filament-authz.scoped_to_tenant', false);
    config()->set('filament-authz.role_resource.tabs', [
        'resources' => true,
        'pages' => true,
        'widgets' => true,
        'custom_permissions' => true,
        'panels' => true,
        'direct_permissions' => true,
    ]);
    config()->set('filament-authz.resources.exclude', []);
    config()->set('filament-authz.pages.exclude', []);
    config()->set('filament-authz.widgets.exclude', []);
    config()->set('filament-authz.panels.exclude', []);
    setPermissionsTeamId(null);

    $this->actor = User::factory()->create();
    $this->actingAs($this->actor);
    Gate::define('role.viewAny', fn (User $user): bool => $user->is($this->actor));
    Gate::define('role.create', fn (User $user): bool => $user->is($this->actor));
    Gate::define('role.update', fn (User $user): bool => $user->is($this->actor));
    Gate::define('role.delete', fn (User $user): bool => $user->is($this->actor));
});

afterEach(function (): void {
    Filament::setCurrentPanel(null);
    app(Authz::class)->clearCache();
});

it('auto-persists offered discovered, catalog, custom, opt-in page/widget, and panel permissions on fresh DB create', function (): void {
    $panelId = 'role-save-fresh-' . Str::lower(Str::random(6));
    registerRoleSavePanel($panelId, FilamentAuthzPlugin::make());
    app(PermissionCatalog::class)->registerCapability('reports.exportSummary', 'Export summary', 'Reports');
    config()->set('authz.custom_permissions', [
        'billing.approveRefund' => 'Approve refund',
    ]);

    expect(Permission::query()->count())->toBe(0);

    $panelPermission = 'panel.' . Str::camel($panelId);
    $selected = [
        'role.viewAny',
        'page.roleSaveOptInPage',
        'widget.roleSaveOptInWidget',
        $panelPermission,
        'reports.exportSummary',
        'billing.approveRefund',
    ];

    $role = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'operations-manager',
        'guard_name' => 'web',
        'permissions_resource_' . md5(RoleResource::class) => ['role.viewAny'],
        'permissions_pages_test' => ['page.roleSaveOptInPage'],
        'permissions_widgets_test' => ['widget.roleSaveOptInWidget'],
        'permissions_panels' => [$panelPermission],
        'permissions_custom' => ['reports.exportSummary', 'billing.approveRefund'],
    ])->getKey())->firstOrFail();

    expect($role->permissions()->orderBy('name')->pluck('name')->all())->toBe(collect($selected)->sort()->values()->all())
        ->and(Permission::query()->where('guard_name', 'web')->count())->toBe(count($selected));

    $assignee = User::factory()->create();
    $assignee->assignRole($role);

    foreach ($selected as $permissionName) {
        expect($assignee->can($permissionName))->toBeTrue();
    }
});

it('creates and edits roles through Livewire pages on a fresh DB with unpersisted discovered permissions', function (): void {
    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    app(Authz::class)->clearCache();
    $resourceKey = 'permissions_resource_' . md5(RoleResource::class);
    $panelPermission = 'panel.admin';

    expect(Permission::query()->count())->toBe(0);

    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'livewire-editor',
            'guard_name' => 'web',
            $resourceKey => ['role.viewAny'],
            'permissions_panels' => [$panelPermission],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::query()->where('name', 'livewire-editor')->firstOrFail();

    expect($role->permissions()->orderBy('name')->pluck('name')->all())
        ->toBe(collect(['role.viewAny', $panelPermission])->sort()->values()->all());

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertFormSet([
            'name' => 'livewire-editor',
            'guard_name' => 'web',
            $resourceKey => ['role.viewAny'],
            'permissions_panels' => [$panelPermission],
        ])
        ->fillForm([
            $resourceKey => ['role.create'],
            'permissions_panels' => [],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->refresh()->permissions()->pluck('name')->all())->toBe(['role.create'])
        ->and(Permission::query()->where('name', 'role.create')->where('guard_name', 'web')->exists())->toBeTrue();
});

it('rejects tampered unknown permissions and malformed selections without creating rows', function (): void {
    $panelId = 'role-save-tamper-' . Str::lower(Str::random(6));
    registerRoleSavePanel($panelId, FilamentAuthzPlugin::make());

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-alone',
        'guard_name' => 'web',
        'permissions_custom' => ['totally.fake'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions do not exist for the selected guard.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-mixed',
        'guard_name' => 'web',
        'permissions_custom' => ['role.viewAny', 'totally.fake'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions do not exist for the selected guard.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-plain-page',
        'guard_name' => 'web',
        'permissions_pages_test' => ['page.roleSavePlainPage'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions do not exist for the selected guard.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-plain-widget',
        'guard_name' => 'web',
        'permissions_widgets_test' => ['widget.roleSavePlainWidget'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions do not exist for the selected guard.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-non-array',
        'guard_name' => 'web',
        'permissions_custom' => 'role.viewAny',
    ]))->toThrow(AuthorizationException::class, 'Invalid permission selection.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-non-string',
        'guard_name' => 'web',
        'permissions_custom' => [123],
    ]))->toThrow(AuthorizationException::class, 'Invalid permission selection.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'tamper-empty-string',
        'guard_name' => 'web',
        'permissions_custom' => ['   '],
    ]))->toThrow(AuthorizationException::class, 'Invalid permission selection.');

    expect(Role::query()->count())->toBe(0)
        ->and(Permission::query()->count())->toBe(0);
});

it('isolates panel exclusions across multiple panels including getPanels cache', function (): void {
    $panelAId = 'panel-iso-a-' . Str::lower(Str::random(6));
    $panelBId = 'panel-iso-b-' . Str::lower(Str::random(6));
    $panelAPerm = 'panel.' . Str::camel($panelAId);
    $panelBPerm = 'panel.' . Str::camel($panelBId);

    $pluginA = FilamentAuthzPlugin::make()
        ->excludeResources([RoleResource::class])
        ->excludePages([RoleSaveOptInPage::class])
        ->excludeWidgets([RoleSaveOptInWidget::class])
        ->excludePanels([$panelBId]);

    $pluginB = FilamentAuthzPlugin::make()
        ->excludePanels([$panelAId]);

    $panelA = registerRoleSavePanel($panelAId, $pluginA);
    $panelB = registerRoleSavePanel($panelBId, $pluginB);

    Filament::setCurrentPanel($panelA);
    expect(app(Authz::class)->getPanels()->pluck('permission')->all())
        ->toContain($panelAPerm)
        ->not->toContain($panelBPerm);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'iso-a-resource',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'iso-a-page',
        'guard_name' => 'web',
        'permissions_pages' => ['page.roleSaveOptInPage'],
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'iso-a-widget',
        'guard_name' => 'web',
        'permissions_widgets' => ['widget.roleSaveOptInWidget'],
    ]))->toThrow(AuthorizationException::class);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'iso-a-panel',
        'guard_name' => 'web',
        'permissions_panels' => [$panelBPerm],
    ]))->toThrow(AuthorizationException::class);

    Filament::setCurrentPanel($panelB);
    expect(app(Authz::class)->getPanels()->pluck('permission')->all())
        ->toContain($panelBPerm)
        ->not->toContain($panelAPerm);

    $roleB = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'iso-b-allowed',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
        'permissions_pages' => ['page.roleSaveOptInPage'],
        'permissions_widgets' => ['widget.roleSaveOptInWidget'],
        'permissions_panels' => [$panelBPerm],
    ])->getKey())->firstOrFail();

    expect($roleB->permissions()->orderBy('name')->pluck('name')->all())
        ->toBe(collect(['role.viewAny', 'page.roleSaveOptInPage', 'widget.roleSaveOptInWidget', $panelBPerm])->sort()->values()->all());
});

it('rejects permissions belonging to hidden tabs even if already persisted', function (): void {
    $panelId = 'role-save-hidden-' . Str::lower(Str::random(6));
    $panelPermission = 'panel.' . Str::camel($panelId);
    $plugin = FilamentAuthzPlugin::make()
        ->resourcesTab(false)
        ->panelsTab(false);

    registerRoleSavePanel($panelId, $plugin);
    config()->set('filament-authz.role_resource.tabs.direct_permissions', false);

    Permission::findOrCreate('role.viewAny', 'web');
    Permission::findOrCreate($panelPermission, 'web');
    Permission::findOrCreate('legacy.direct.permission', 'web');

    expect(PermissionTabFactory::isTabEnabled('resources'))->toBeFalse()
        ->and(PermissionTabFactory::isTabEnabled('panels'))->toBeFalse()
        ->and(PermissionTabFactory::isTabEnabled('direct_permissions'))->toBeFalse()
        ->and(PermissionTabFactory::getOfferedDiscoveredPermissionNames())->not->toContain('role.viewAny')
        ->and(PermissionTabFactory::getOfferedDiscoveredPermissionNames())->not->toContain($panelPermission);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'hidden-resource-tab',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions are not available in this panel.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'hidden-panels-tab',
        'guard_name' => 'web',
        'permissions_panels' => [$panelPermission],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions are not available in this panel.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'hidden-direct-tab',
        'guard_name' => 'web',
        'permissions_direct' => ['legacy.direct.permission'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions are not available in this panel.');
});

it('supports direct persisted permissions alongside discovered permissions, guard isolation, and detaching', function (): void {
    $panelId = 'role-save-direct-' . Str::lower(Str::random(6));
    registerRoleSavePanel($panelId, FilamentAuthzPlugin::make());

    Permission::findOrCreate('manual.persisted', 'web');
    Permission::findOrCreate('api.only.permission', 'api');

    expect(PermissionTabFactory::getDirectPermissionOptions('web'))->toHaveKey('manual.persisted')
        ->and(PermissionTabFactory::getDirectPermissionOptions('web'))->not->toHaveKey('api.only.permission');

    $role = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'mixed-direct-role',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
        'permissions_direct' => ['manual.persisted'],
    ])->getKey())->firstOrFail();

    expect($role->permissions()->orderBy('name')->pluck('name')->all())
        ->toBe(['manual.persisted', 'role.viewAny']);

    $updated = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'mixed-direct-role',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
        'permissions_direct' => [],
    ], $role)->getKey())->firstOrFail();

    expect($updated->permissions()->pluck('name')->all())->toBe(['role.viewAny']);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'wrong-guard-direct',
        'guard_name' => 'web',
        'permissions_direct' => ['api.only.permission'],
    ]))->toThrow(AuthorizationException::class, 'One or more selected permissions do not exist for the selected guard.');
});

it('supports multi-guard creation, null/empty/duplicate selections, scoped roles, and reserved super-admin restrictions', function (): void {
    $panelId = 'role-save-misc-' . Str::lower(Str::random(6));
    registerRoleSavePanel($panelId, FilamentAuthzPlugin::make());

    $apiRole = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'api-reader',
        'guard_name' => 'api',
        'permissions_resource' => ['role.viewAny', 'role.viewAny'],
        'permissions_custom' => null,
        'permissions_panels' => ['role.viewAny'],
    ])->getKey())->firstOrFail();

    expect($apiRole->guard_name)->toBe('api')
        ->and($apiRole->permissions()->pluck('name')->all())->toBe(['role.viewAny'])
        ->and(Permission::query()->where('name', 'role.viewAny')->where('guard_name', 'api')->exists())->toBeTrue()
        ->and(Permission::query()->where('name', 'role.viewAny')->where('guard_name', 'web')->exists())->toBeFalse();

    $emptyRole = Role::query()->whereKey(RoleResource::saveDefinition([
        'name' => 'empty-role',
        'guard_name' => 'web',
        'permissions_resource' => [],
        'permissions_custom' => null,
    ])->getKey())->firstOrFail();

    expect($emptyRole->permissions()->count())->toBe(0);

    expect(fn () => RoleResource::saveDefinition([
        'name' => 'invalid-guard-role',
        'guard_name' => 'nonexistent',
        'permissions_resource' => ['role.viewAny'],
    ]))->toThrow(InvalidArgumentException::class, 'A valid role name and configured guard are required.');

    expect(fn () => RoleResource::saveDefinition([
        'name' => '  super_admin  ',
        'guard_name' => 'web',
        'permissions_resource' => ['role.viewAny'],
    ]))->toThrow(AuthorizationException::class, 'Only a super admin may manage the reserved super-admin role.');

    $registrar = app(PermissionRegistrar::class);
    $previousTeams = $registrar->teams;
    $registrar->teams = true;
    config()->set('authz.scopes.enabled', true);

    try {
        $scope = AuthzScope::query()->create([
            'scopeable_type' => User::class,
            'scopeable_id' => $this->actor->getKey(),
            'label' => 'Primary Scope',
        ]);

        $scopedRole = Role::query()->whereKey(RoleResource::saveDefinition([
            'name' => 'scoped-editor',
            'guard_name' => 'web',
            $registrar->teamsKey => (string) $scope->getKey(),
            'permissions_resource' => ['role.create'],
        ])->getKey())->firstOrFail();

        expect((string) $scopedRole->getAttribute($registrar->teamsKey))->toBe((string) $scope->getKey())
            ->and($scopedRole->permissions()->pluck('name')->all())->toBe(['role.create']);
    } finally {
        $registrar->teams = $previousTeams;
        config()->set('authz.scopes.enabled', false);
    }
});
