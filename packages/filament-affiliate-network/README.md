# Filament Affiliate Network

Filament admin plugin for managing AIArmada affiliate network marketplace.

## Installation

```bash
composer require aiarmada/filament-affiliate-network
```

## Configuration

Register the plugin in your Filament panel:

```php
use AIArmada\FilamentAffiliateNetwork\FilamentAffiliateNetworkPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            FilamentAffiliateNetworkPlugin::make(),
        ]);
}
```

## Features

### Admin Resources
- **Sites** - Manage merchant domains and verification, catalog sync, token rotation
- **Offers** - Create and manage affiliate offers, fees, volume tiers, money legs
- **Categories** - Organize offers into categories
- **Applications** - Review affiliate applications

### Merchant Portal
- Dashboard with site/offer performance
- Offer management
- Affiliate approval workflow

See [installation](docs/02-installation.md), [configuration](docs/03-configuration.md), and [usage](docs/04-usage.md).
