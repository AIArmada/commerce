<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Authorization\PermissionCatalog;
use AIArmada\CommerceSupport\Authorization\PermissionKey;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

final class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->command->info('Building authorization system...');

        $singleTenantOwner = $this->resolveTenantOwner();

        $previousTeamId = getPermissionsTeamId();
        setPermissionsTeamId($singleTenantOwner);

        try {
            OwnerContext::withOwner($singleTenantOwner, function (): void {
                $this->createPermissions();
                $this->createRoles();
            });
        } finally {
            setPermissionsTeamId($previousTeamId);
        }

        $this->command->info('Authorization system complete');
    }

    private function createPermissions(): void
    {
        $names = array_values(array_unique([
            ...app(PermissionCatalog::class)->allPermissionNames(),
            ...$this->extraPermissionNames(),
        ]));

        foreach ($names as $name) {
            if (PermissionKey::isValid($name)) {
                Permission::firstOrCreate([
                    'name' => $name,
                    'guard_name' => 'web',
                ]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function extraPermissionNames(): array
    {
        $names = [];

        foreach ([
            ['inventory', 'transfer'],
            ['inventory', 'adjust'],
            ['inventory', 'receive'],
            ['inventory', 'ship'],
            ['inventory', 'allocate'],
            ['voucher', 'redeemManual'],
            ['voucher', 'bulkCreate'],
            ['voucher', 'analytics'],
            ['affiliate', 'approve'],
            ['affiliate', 'payout'],
            ['affiliate', 'analytics'],
            ['order', 'cancel'],
            ['order', 'refund'],
            ['order', 'fulfill'],
            ['order', 'addNote'],
            ['purchase', 'refund'],
            ['subscription', 'cancel'],
            ['dashboard', 'view'],
            ['analytics', 'view'],
            ['reports', 'export'],
            ['audit', 'view'],
            ['impersonate', 'user'],
        ] as [$subject, $action]) {
            $names[] = PermissionKey::for($subject, $action);
        }

        return $names;
    }

    private function createRoles(): void
    {
        Role::firstOrCreate([
            'name' => 'super_admin',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);

        $seeded = Permission::query()->pluck('name')->all();

        $admin = Role::firstOrCreate([
            'name' => 'admin',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $admin->syncPermissions(array_values(array_filter(
            $seeded,
            static fn (string $name): bool => ! str_starts_with($name, 'role.')
                && ! str_starts_with($name, 'permission.')
                && $name !== PermissionKey::for('impersonate', 'user'),
        )));

        $roles = [
            'inventory_manager' => [
                ['inventory-location', 'viewAny'],
                ['inventory-location', 'view'],
                ['inventory-location', 'create'],
                ['inventory-location', 'update'],
                ['inventory-level', 'viewAny'],
                ['inventory-level', 'view'],
                ['inventory-level', 'update'],
                ['inventory-movement', 'viewAny'],
                ['inventory-movement', 'view'],
                ['inventory-movement', 'create'],
                ['inventory-allocation', 'viewAny'],
                ['inventory-allocation', 'view'],
                ['inventory-allocation', 'create'],
                ['inventory', 'transfer'],
                ['inventory', 'adjust'],
                ['inventory', 'receive'],
                ['inventory', 'ship'],
                ['product', 'viewAny'],
                ['product', 'view'],
                ['order', 'viewAny'],
                ['order', 'view'],
                ['order', 'fulfill'],
                ['dashboard', 'view'],
            ],
            'marketing_manager' => [
                ['voucher', 'viewAny'],
                ['voucher', 'view'],
                ['voucher', 'create'],
                ['voucher', 'update'],
                ['voucher', 'delete'],
                ['voucher-usage', 'viewAny'],
                ['voucher-usage', 'view'],
                ['voucher', 'redeemManual'],
                ['voucher', 'bulkCreate'],
                ['voucher', 'analytics'],
                ['affiliate', 'viewAny'],
                ['affiliate', 'view'],
                ['affiliate', 'create'],
                ['affiliate', 'update'],
                ['affiliate-attribution', 'viewAny'],
                ['affiliate-attribution', 'view'],
                ['affiliate-conversion', 'viewAny'],
                ['affiliate-conversion', 'view'],
                ['affiliate', 'approve'],
                ['affiliate', 'analytics'],
                ['product', 'viewAny'],
                ['product', 'view'],
                ['category', 'viewAny'],
                ['category', 'view'],
                ['dashboard', 'view'],
                ['analytics', 'view'],
                ['reports', 'export'],
            ],
            'finance_manager' => [
                ['purchase', 'viewAny'],
                ['purchase', 'view'],
                ['purchase', 'refund'],
                ['subscription', 'viewAny'],
                ['subscription', 'view'],
                ['subscription', 'cancel'],
                ['affiliate', 'viewAny'],
                ['affiliate', 'view'],
                ['affiliate-conversion', 'viewAny'],
                ['affiliate-conversion', 'view'],
                ['affiliate-conversion', 'update'],
                ['affiliate', 'payout'],
                ['order', 'viewAny'],
                ['order', 'view'],
                ['order', 'refund'],
                ['tax', 'manageSettings'],
                ['tax-zone', 'viewAny'],
                ['tax-rate', 'viewAny'],
                ['tax-class', 'viewAny'],
                ['tax-exemption', 'viewAny'],
                ['dashboard', 'view'],
                ['analytics', 'view'],
                ['reports', 'export'],
            ],
            'customer_support' => [
                ['order', 'viewAny'],
                ['order', 'view'],
                ['order', 'cancel'],
                ['product', 'viewAny'],
                ['product', 'view'],
                ['category', 'viewAny'],
                ['category', 'view'],
                ['inventory-level', 'viewAny'],
                ['inventory-level', 'view'],
                ['cart', 'viewAny'],
                ['cart', 'view'],
                ['user', 'viewAny'],
                ['user', 'view'],
                ['voucher', 'viewAny'],
                ['voucher', 'view'],
                ['voucher', 'redeemManual'],
                ['dashboard', 'view'],
            ],
            'viewer' => [
                ['dashboard', 'view'],
                ['analytics', 'view'],
            ],
        ];

        foreach ($roles as $name => $pairs) {
            $role = Role::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
                ...$this->teamAttributes(),
            ]);

            $wanted = array_map(
                static fn (array $pair): string => PermissionKey::for($pair[0], $pair[1]),
                $pairs,
            );

            if ($name === 'viewer') {
                $wanted = array_values(array_filter(
                    $seeded,
                    static fn (string $permission): bool => str_ends_with($permission, '.viewAny')
                        || str_ends_with($permission, '.view'),
                ));
            }

            $role->syncPermissions(array_values(array_intersect($wanted, $seeded)));
        }
    }

    /**
     * @return array<string, int|string>
     */
    private function teamAttributes(): array
    {
        $registrar = app(PermissionRegistrar::class);

        if (! $registrar->teams) {
            return [];
        }

        $teamId = getPermissionsTeamId();

        if ($teamId === null) {
            return [];
        }

        $teamsKey = $registrar->teamsKey;

        return [$teamsKey => $teamId];
    }

    private function resolveTenantOwner(): User
    {
        return User::firstOrCreate(
            ['email' => 'admin@commerce.demo'],
            [
                'name' => 'Sarah Chen',
                'phone' => '+60123456789',
                'password' => bcrypt('password'),
                'email_verified_at' => now(),
            ]
        );
    }
}
