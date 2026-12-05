---
title: Troubleshooting
---

# Troubleshooting

Common issues and solutions when working with filament-promotions.

## Plugin Not Appearing

### Check Registration

Ensure the plugin is registered in your panel provider:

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

### Clear Cache

```bash
php artisan cache:clear
php artisan config:clear
php artisan view:clear
```

### Check Service Provider

Verify the service provider is loaded:

```bash
php artisan package:discover --ansi
```

## Promotions Not Showing

### Check Database

Verify promotions exist:

```php
use AIArmada\Promotions\Models\Promotion;

Promotion::all();
```

### Check Owner Scoping

If owner scoping is enabled, verify the current owner context:

```php
// config/promotions.php
'owner' => [
    'enabled' => true,
],
```

The Filament resource explicitly excludes global rows from tenant-scoped queries even when the core package includes them. Select the intended owner context; do not bypass the resource scope to make records appear.

### Check Eloquent Query

Debug the resource query:

```php
use AIArmada\FilamentPromotions\Resources\PromotionResource as PromotionResource;

$query = PromotionResource::getEloquentQuery();
dump($query->toSql(), $query->getBindings());
```

## Type Enum Issues

### Using the PromotionType Enum

The domain `PromotionType` enum provides display helpers:

```php
use AIArmada\Promotions\Enums\PromotionType;

$type = PromotionType::Percentage;

$type->label();  // "Percentage Off"
$type->icon();   // "heroicon-o-receipt-percent"
$type->color();  // "success"
```

## Widget Not Displaying

### Check Plugin Registration

`PromotionStatsWidget` is always registered by the plugin — there is no
`features.widgets` toggle. If the widget is missing, check that the plugin is
registered and that the panel dashboard renders widgets.

## Form Validation Errors

### Unique Code Constraint

The promo code must be unique within its owner scope. The shipped form uses `OwnerUniqueRule::scopeToOwner()` and ignores the current record on edit. Inspect the [core usage guide](../../promotions/docs/04-usage.md#code-uniqueness-is-per-owner) rather than replacing it with an unscoped unique rule.

### Required Fields

These fields are required:
- `name`
- `type`
- `discount_value`

## Navigation Issues

### Wrong Group

Customize the navigation group:

```php
// config/filament-promotions.php
'navigation' => [
        'group' => 'Marketing'
    ],
```

Or set to `null` for root navigation.

### Wrong Order

Adjust navigation sort:

```php
'resources' => [
    'navigation_sort' => [
        'promotions' => 5, // Lower = higher position
    ],
],
```

## Performance Issues

### Slow Table Loading

For large datasets, consider:

1. Inspect the existing owner-scoped, 30-second cached navigation badge before changing it.
2. Profile the query before adding indexes.
3. Use pagination.

```php
// Disable the badge in your own resource (PromotionResource is final)
public static function getNavigationBadge(): ?string
{
    return null;
}
```

## Getting Help

1. Check the [documentation](01-overview.md)
2. Review [configuration options](03-configuration.md)
3. Search existing issues on GitHub
4. Open a new issue with:
   - PHP, Laravel, Filament versions
   - Package version
   - Minimal reproduction steps
   - Expected vs actual behavior
