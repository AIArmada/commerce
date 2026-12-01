<?php

declare(strict_types=1);

namespace Database\Seeders;

use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * 🔐 AUTHZ SHOWCASE SEEDER (SINGLE TENANCY)
 *
 * Creates a comprehensive permission and role structure demonstrating
 * the full power of the filament-authz package with realistic
 * commerce-focused access control.
 *
 * Single Tenancy: All roles/permissions belong to one tenant (admin@commerce.demo)
 */
final class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->command->info('🔐 Building Authorization System (Single Tenancy)...');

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
        $this->assignRolesToUsers();

        $this->command->info('   ✓ Authorization system complete');
    }

    private function createPermissions(): void
    {
        $resources = [
            'product' => 'Products - Core product catalog',
            'category' => 'Categories - Product organization',
            'order' => 'Orders - Customer purchases',

            'cart' => 'Carts - Shopping sessions',

            'voucher' => 'Vouchers - Discount codes',
            'voucher_usage' => 'Voucher Usage - Redemption tracking',
            'voucher_wallet' => 'Voucher Wallet - Saved vouchers',

            'inventory_location' => 'Inventory Locations - Warehouses',
            'inventory_level' => 'Inventory Levels - Stock quantities',
            'inventory_movement' => 'Inventory Movements - Stock history',
            'inventory_allocation' => 'Inventory Allocations - Reservations',

            'affiliate' => 'Affiliates - Partner management',
            'affiliate_attribution' => 'Affiliate Attribution - Visit tracking',
            'affiliate_conversion' => 'Affiliate Conversion - Sales tracking',

            'purchase' => 'Purchases - CHIP transactions',
            'subscription' => 'Subscriptions - Recurring billing',

            'shipment' => 'Shipments - J&T orders',

            'user' => 'Users - Customer accounts',
            'role' => 'Roles - Permission groups',
            'permission' => 'Permissions - Access rights',
        ];

        $actions = ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete'];

        foreach ($resources as $resource => $description) {
            foreach ($actions as $action) {
                Permission::firstOrCreate([
                    'name' => "{$resource}.{$action}",
                    'guard_name' => 'web',
                ]);
            }
        }

        $specialPermissions = [
            'inventory.transfer' => 'Transfer stock between locations',
            'inventory.adjust' => 'Make stock adjustments',
            'inventory.receive' => 'Receive new stock',
            'inventory.ship' => 'Process shipments',
            'inventory.allocate' => 'Allocate stock to orders',

            'voucher.redeem_manual' => 'Manually redeem vouchers',
            'voucher.bulk_create' => 'Bulk create vouchers',
            'voucher.analytics' => 'View voucher analytics',

            'affiliate.approve' => 'Approve affiliate applications',
            'affiliate.payout' => 'Process affiliate payouts',
            'affiliate.analytics' => 'View affiliate analytics',

            'order.cancel' => 'Cancel orders',
            'order.refund' => 'Process refunds',
            'order.fulfill' => 'Fulfill orders',

            'purchase.refund' => 'Refund purchases',
            'subscription.cancel' => 'Cancel subscriptions',

            'dashboard.view' => 'View admin dashboard',
            'analytics.view' => 'View analytics dashboards',
            'reports.export' => 'Export reports',

            'settings.manage' => 'Manage system settings',
            'audit.view' => 'View audit logs',
            'impersonate.user' => 'Impersonate users',
        ];

        foreach ($specialPermissions as $name => $description) {
            Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }

        $packagePermissionNames = [
            'shipping.shipments.view',
            'shipping.shipments.create',
            'shipping.shipments.update',
            'shipping.shipments.delete',
            'shipping.shipments.ship',
            'shipping.shipments.cancel',
            'shipping.shipments.print-label',
            'shipping.shipments.sync-tracking',

            'shipping.zones.view',
            'shipping.zones.create',
            'shipping.zones.update',
            'shipping.zones.delete',
            'shipping.zones.manage-rates',

            'shipping.returns.view',
            'shipping.returns.create',
            'shipping.returns.update',
            'shipping.returns.delete',
            'shipping.returns.approve',
            'shipping.returns.reject',
            'shipping.returns.receive',
            'shipping.returns.complete',

            'view_any_order',
            'view_order',
            'create_order',
            'update_order',
            'delete_order',
            'cancel_order',
            'refund_order',
            'add_order_note',

            'affiliates.payout.update',
            'affiliates.payout.export',
            'affiliates.fraud.update',
        ];

        foreach ($packagePermissionNames as $name) {
            Permission::firstOrCreate([
                'name' => $name,
                'guard_name' => 'web',
            ]);
        }
    }

    private function createRoles(): void
    {
        $superAdmin = Role::firstOrCreate([
            'name' => 'super_admin',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);

        $admin = Role::firstOrCreate([
            'name' => 'admin',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $admin->syncPermissions(Permission::where('name', 'not like', 'role.%')
            ->where('name', 'not like', 'permission.%')
            ->where('name', '!=', 'settings.manage')
            ->where('name', '!=', 'impersonate.user')
            ->get());

        $inventoryManager = Role::firstOrCreate([
            'name' => 'inventory_manager',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $inventoryManager->syncPermissions([
            'inventory_location.viewAny',
            'inventory_location.view',
            'inventory_location.create',
            'inventory_location.update',
            'inventory_level.viewAny',
            'inventory_level.view',
            'inventory_level.update',
            'inventory_movement.viewAny',
            'inventory_movement.view',
            'inventory_movement.create',
            'inventory_allocation.viewAny',
            'inventory_allocation.view',
            'inventory.transfer',
            'inventory.adjust',
            'inventory.receive',
            'inventory.ship',
            'product.viewAny',
            'product.view',
            'order.viewAny',
            'order.view',
            'order.fulfill',
            'dashboard.view',
        ]);

        $marketingManager = Role::firstOrCreate([
            'name' => 'marketing_manager',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $marketingManager->syncPermissions([
            'voucher.viewAny',
            'voucher.view',
            'voucher.create',
            'voucher.update',
            'voucher.delete',
            'voucher_usage.viewAny',
            'voucher_usage.view',
            'voucher.redeem_manual',
            'voucher.bulk_create',
            'voucher.analytics',
            'affiliate.viewAny',
            'affiliate.view',
            'affiliate.create',
            'affiliate.update',
            'affiliate_attribution.viewAny',
            'affiliate_attribution.view',
            'affiliate_conversion.viewAny',
            'affiliate_conversion.view',
            'affiliate.approve',
            'affiliate.analytics',
            'product.viewAny',
            'product.view',
            'category.viewAny',
            'category.view',
            'dashboard.view',
            'analytics.view',
            'reports.export',
        ]);

        $financeManager = Role::firstOrCreate([
            'name' => 'finance_manager',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $financeManager->syncPermissions([
            'purchase.viewAny',
            'purchase.view',
            'purchase.refund',
            'subscription.viewAny',
            'subscription.view',
            'subscription.cancel',
            'affiliate.viewAny',
            'affiliate.view',
            'affiliate_conversion.viewAny',
            'affiliate_conversion.view',
            'affiliate_conversion.update',
            'affiliate.payout',
            'order.viewAny',
            'order.view',
            'order.refund',
            'dashboard.view',
            'analytics.view',
            'reports.export',
        ]);

        $support = Role::firstOrCreate([
            'name' => 'customer_support',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $support->syncPermissions([
            'order.viewAny',
            'order.view',
            'order.cancel',
            'product.viewAny',
            'product.view',
            'category.viewAny',
            'category.view',
            'inventory_level.viewAny',
            'inventory_level.view',
            'cart.viewAny',
            'cart.view',
            'user.viewAny',
            'user.view',
            'voucher.viewAny',
            'voucher.view',
            'voucher.redeem_manual',
            'dashboard.view',
        ]);

        $viewer = Role::firstOrCreate([
            'name' => 'viewer',
            'guard_name' => 'web',
            ...$this->teamAttributes(),
        ]);
        $viewerPermissions = Permission::where('name', 'like', '%.viewAny')
            ->orWhere('name', 'like', '%.view')
            ->orWhere('name', '=', 'dashboard.view')
            ->orWhere('name', '=', 'analytics.view')
            ->get();
        $viewer->syncPermissions($viewerPermissions);
    }

    private function assignRolesToUsers(): void
    {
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
