# Filament Promotions

A Filament v5 plugin for managing promotional discounts in your admin panel.

## Features

- **Full CRUD** — Create, view, edit, and delete promotions
- **Rich Table** — Sortable, filterable promotion list with badges
- **Promotion Types** — Percentage and fixed amount
- **Usage Tracking** — Monitor promotion usage statistics
- **Owner Scoping** — Multi-tenant support out of the box
- **Stats Widget** — Dashboard overview of promotion metrics

## Requirements

- PHP 8.5+
- Laravel 13+
- Filament 5.0+
- aiarmada/promotions package

## Installation

```bash
composer require aiarmada/filament-promotions
```

Register the plugin in your Filament panel:

```php
use AIArmada\FilamentPromotions\FilamentPromotionsPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            FilamentPromotionsPlugin::make(),
        ]);
}
```

Optionally publish the config:

```bash
php artisan vendor:publish --tag=filament-promotions-config
```

## Configuration

See the [configuration guide](docs/03-configuration.md) and [shipped configuration](config/filament-promotions.php).

## Usage

### Managing Promotions

The plugin provides a `PromotionResource` with:

- **List View** — Table with search, filters, and bulk actions
- **Create View** — Form to create new promotions
- **Edit View** — Update existing promotions

### Promotion Types

The domain `PromotionType` enum (`aiarmada/promotions`) includes:

| Type | Label | Icon | Color |
|------|-------|------|-------|
| `Percentage` | Percentage Off | receipt-percent | success |
| `Fixed` | Fixed Amount | currency-dollar | primary |

### Stats Widget

The plugin registers `PromotionStatsWidget` automatically.

## Multi-tenancy

The resource uses core `promotions.owner` settings and excludes global rows from tenant-scoped resource queries. See the [troubleshooting guide](docs/99-troubleshooting.md#check-owner-scoping).

## License

MIT License. See [LICENSE](LICENSE) for details.
