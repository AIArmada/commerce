---
title: Installation
---

# Installation

## Requirements

- PHP 8.6+
- Laravel 13+
- Filament 5.0+
- `aiarmada/orders` package (installed automatically)

## Install via Composer

```bash
composer require aiarmada/filament-orders
```

This will automatically install the core `aiarmada/orders` package.

## Register the Plugin

Add the plugin to your Filament panel:

```php
// app/Providers/Filament/AdminPanelProvider.php

namespace App\Providers\Filament;

use AIArmada\FilamentOrders\FilamentOrdersPlugin;
use Filament\Panel;
use Filament\PanelProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            // ... other configuration
            ->plugins([
                FilamentOrdersPlugin::make(),
            ]);
    }
}
```

## Publish Configuration

```bash
php artisan vendor:publish --tag=filament-orders-config
```

This publishes `config/filament-orders.php`.

## Publish Views (Optional)

To customize widget and page templates:

```bash
php artisan vendor:publish --tag=filament-orders-views
```

## Run Core Package Migrations

Ensure the core orders package migrations are run:

```bash
php artisan migrate
```

## Authorization

The package uses Laravel's authorization system with canonical permission keys built by `PermissionKey::forModel(Order::class, '<action>')` (kebab-case subject, camelCase action, `.` separator):

```php
// Required abilities for orders
'order.viewAny'
'order.view'
'order.create'
'order.update'
'order.delete'
'order.cancel'   // For cancel action
'order.refund'   // For refund action
'order.addNote'  // For adding notes (or order.update)
```

### Using Spatie Permission

```php
// Create permissions
Permission::create(['name' => 'order.viewAny']);
Permission::create(['name' => 'order.view']);
Permission::create(['name' => 'order.create']);
Permission::create(['name' => 'order.update']);
Permission::create(['name' => 'order.delete']);
Permission::create(['name' => 'order.cancel']);
Permission::create(['name' => 'order.refund']);
Permission::create(['name' => 'order.addNote']);

// Assign to role
$role = Role::findByName('admin');
$role->givePermissionTo([
    'order.viewAny',
    'order.view',
    'order.create',
    'order.update',
    'order.delete',
    'order.cancel',
    'order.refund',
    'order.addNote',
]);
```

### Using Filament Authz

Standard resource permissions (`order.viewAny`, `order.view`, `order.create`, `order.update`, `order.delete`) are discovered automatically by `aiarmada/filament-authz`. Extra actions (`cancel`, `refund`, `addNote`) are registered on `PermissionCatalog` by `OrdersServiceProvider::packageBooted()`, so discovery emits `order.cancel`, `order.refund`, and `order.addNote` as well. Filament surfaces authorize through the order policies (for example `FilamentGate::allows('cancel', $order)`).

## Multi-tenancy Setup

If using multi-tenancy, configure the core orders package:

```php
// config/orders.php
'owner' => [
    'enabled' => true,
    'include_global' => false,
    'auto_assign_on_create' => true,
],
```

And ensure your panel has tenant support configured.

## Next Steps

- [Configuration](03-configuration.md)
- [Usage](04-usage.md)
- [Customization](05-customization.md)
