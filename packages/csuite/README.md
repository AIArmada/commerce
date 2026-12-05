# AIArmada Commerce

[![Latest Version on Packagist](https://img.shields.io/packagist/v/aiarmada/commerce.svg?style=flat-square)](https://packagist.org/packages/aiarmada/commerce)
[![Total Downloads](https://img.shields.io/packagist/dt/aiarmada/commerce.svg?style=flat-square)](https://packagist.org/packages/aiarmada/commerce)

A curated checkout-and-fulfillment bundle for Laravel commerce applications.

## Overview

AIArmada Commerce is a modular e-commerce toolkit for Laravel applications. The metapackage installs the checkout-and-fulfillment foundation plus authorization; install other domains separately when they are part of the application.

## Requirements

| Requirement | Version |
|-------------|---------|
| PHP | 8.5+ |
| Laravel | 13.0+ |
| Filament | 5.0+ |

## Installation

Install the curated commerce bundle:

```bash
composer require aiarmada/commerce
```

Or install individual packages as needed (see below).

## Included Packages

The [Composer manifest](composer.json) defines the exact bundled packages. See the [package selection guide](docs/04-usage.md) for their responsibilities.

### Installed separately

The bundle intentionally excludes `signals` and `growth` (analytics), `membership` (entitlements), `moderation` (content blocks), and `references` (bibliographic data). Install those packages separately when your application needs those domains.

## Quick Start

### 1. Publish Configurations

```bash
php artisan vendor:publish --tag=cart-config
php artisan vendor:publish --tag=vouchers-config
php artisan vendor:publish --tag=chip-config
# ... etc
```

### 2. Run Migrations

```bash
php artisan migrate
```

### 3. Register Filament Plugins

```php
use AIArmada\CommerceSupport\Support\Filament\CommerceNavigationPlugin;
use AIArmada\FilamentCart\FilamentCartPlugin;
use AIArmada\FilamentVouchers\FilamentVouchersPlugin;
use AIArmada\FilamentDocs\FilamentDocsPlugin;
use AIArmada\FilamentAuthz\FilamentAuthzPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            CommerceNavigationPlugin::make(),
            FilamentCartPlugin::make(),
            FilamentVouchersPlugin::make(),
            FilamentDocsPlugin::make(),
            FilamentAuthzPlugin::make(),
            // ... other plugins
        ]);
}
```

### 4. Configure Payment Gateway

```bash
php artisan commerce:setup
```

## Documentation

See the [docs](docs/) folder for detailed documentation:

- [Installation](docs/02-installation.md) - Complete setup guide
- [Usage](docs/04-usage.md) - Package overview and selection
- [Configuration](docs/03-configuration.md) - Environment and config options
- [Troubleshooting](docs/99-troubleshooting.md) - Common bundle-install issues

## Individual Package Installation

Install only what you need:

```bash
# Cart functionality
composer require aiarmada/cart aiarmada/filament-cart

# Vouchers/discounts
composer require aiarmada/vouchers aiarmada/filament-vouchers

# Payment processing
composer require aiarmada/chip aiarmada/cashier aiarmada/cashier-chip

# Document generation
composer require aiarmada/docs aiarmada/filament-docs

# Shipping
composer require aiarmada/jnt aiarmada/filament-jnt
```

## License

The MIT License (MIT). See [LICENSE](../../LICENSE) for details.
