---
title: Configuration
---

# Configuration

The configuration file is located at `config/pricing.php`.

## Full Configuration

```php
<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    */
    'database' => [
        'tables' => [
            'prices' => 'prices',
            'price_lists' => 'price_lists',
            'price_tiers' => 'price_tiers',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */
    'defaults' => [
        'currency' => 'MYR',
    ],

    /*
    |--------------------------------------------------------------------------
    | Features/Behavior
    |--------------------------------------------------------------------------
    */
    'owner' => [
        'enabled' => env('PRICING_OWNER_ENABLED'),
        'include_global' => env('PRICING_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('PRICING_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'features' => [
        'promotional' => [
            'enabled' => env('PRICING_PROMOTIONAL_ENABLED', true),
        ],
    ],
];
```

## Configuration Options

### Database

| Key | Default | Description |
|-----|---------|-------------|
| `database.tables.prices` | `'prices'` | Table name for prices |
| `database.tables.price_lists` | `'price_lists'` | Table name for price lists |
| `database.tables.price_tiers` | `'price_tiers'` | Table name for price tiers |

### Defaults

| Key | Default | Description |
|-----|---------|-------------|
| `defaults.currency` | `'MYR'` | Default currency code (ISO 4217) |

### Features

| Key | Default | Description |
|-----|---------|-------------|
| `features.promotional.enabled` | `true` | Enable promotional adjustment resolution |
| `owner.enabled` | `null` (inherits) | Enable multitenancy/owner scoping |
| `owner.include_global` | `null` (inherits) | Include global (ownerless) records in queries |
| `owner.auto_assign_on_create` | `null` (inherits) | Auto-assign the resolved owner to newly created pricing records |

### Pricing Settings

Runtime settings are stored via Spatie Settings. Defaults from the settings migration:

| Setting | Default | Description |
|---------|---------|-------------|
| `pricing.defaultCurrency` | `'MYR'` | Default currency code (ISO 4217) |
| `pricing.decimalPlaces` | `2` | Price display decimals |
| `pricing.pricesIncludeTax` | `false` | Show prices inclusive of tax |
| `pricing.roundingMode` | `'half_up'` | Rounding mode |
| `pricing.minimumOrderValue` | `0` | Minimum order in minor units |
| `pricing.maximumOrderValue` | `10000000` | Maximum order in minor units |
| `pricing.promotionalPricingEnabled` | `true` | Enable promotional price resolution |
| `pricing.tieredPricingEnabled` | `true` | Enable tiered pricing |
| `pricing.customerGroupPricingEnabled` | `false` | Enable customer group pricing |

## Environment Variables

```bash
# Enable promotional adjustment resolution
PRICING_PROMOTIONAL_ENABLED=true

# Enable multitenancy
PRICING_OWNER_ENABLED=true
```

### PromotionalPricingSettings

| Property | Type | Default | Description |
|----------|------|---------|-------------|
| `flashSalesEnabled` | bool | `true` | Enable flash sales |
| `defaultFlashSaleDurationHours` | int | `24` | Default flash sale duration |
| `maxDiscountPercentage` | int | `90` | Maximum allowed discount % |
| `allowPromotionStacking` | bool | `false` | Allow multiple promotions |
| `maxStackablePromotions` | int | `2` | Max stackable promotions |
| `showOriginalPrice` | bool | `true` | Show strikethrough price |
| `showCountdownTimers` | bool | `true` | Show countdown for time-limited offers |

## Accessing Settings

```php
use AIArmada\Pricing\Settings\PricingSettings;
use AIArmada\Pricing\Settings\PromotionalPricingSettings;

$settings = app(PricingSettings::class);

// Read settings
$currency = $settings->defaultCurrency;
$isTieredEnabled = $settings->tieredPricingEnabled;

// Format amount using settings
$formatted = $settings->formatAmount(1999); // "RM19.99"

// Get currency symbol
$symbol = $settings->getCurrencySymbol(); // "RM"
```
