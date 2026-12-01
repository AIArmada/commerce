---
title: Troubleshooting
---

# Troubleshooting

## Common Issues

### Resources Not Appearing

**Symptom**: Price Lists don't show in navigation.

**Checks**:

1. Verify plugin is registered:
```php
// In your Panel provider
->plugins([
    FilamentPricingPlugin::make(),
])
```

2. Clear caches:
```bash
php artisan filament:clear-cached-components
php artisan cache:clear
```

3. If promotion administration is required, install the dedicated plugin:
```bash
composer show aiarmada/filament-promotions
```

### Promotions Administration

Promotion administration is not provided by Filament Pricing. Use the navigation/resource from `aiarmada/filament-promotions`.

### Price Simulator Not Available

**Symptom**: Price Simulator page doesn't appear.

**Cause**: Products package not installed.

**Solution**:
```bash
composer require aiarmada/products
```

### Customer Select Not Showing in Simulator

**Symptom**: Customer field is hidden in Price Simulator.

**Cause**: Customers package not installed.

**Solution**:
```bash
composer require aiarmada/customers
```

### Empty Product/Variant Selects

**Symptom**: Searchable selects return no results.

**Checks**:

1. **Owner scoping**: If multitenancy enabled, ensure owner context is set
```php
// Check owner context
dd(OwnerContext::resolve());
```

2. **Data exists**: Verify products exist in database
```php
Product::count();
```

3. **Owner assignment**: Verify products belong to current owner
```php
Product::forOwner()->count();
```

### Settings Not Saving

**Symptom**: Changes in Pricing Settings don't persist.

**Checks**:

1. Run settings migrations:
```bash
php artisan migrate
```

2. Check settings table:
```sql
SELECT * FROM settings WHERE group = 'pricing';
```

3. Verify settings class registration in Spatie settings config.

### Relation Managers Not Showing

**Symptom**: Prices/Tiers tabs missing on Price List view/edit.

**Cause**: Products package not installed.

**Check**:
```php
// In PriceListResource::getRelations()
// Returns [] unless both the Product and Variant models exist
if (! class_exists('\\AIArmada\\Products\\Models\\Product') || ! class_exists('\\AIArmada\\Products\\Models\\Variant')) {
    return [];
}
```

**Solution**:
```bash
composer require aiarmada/products
```

### Widget Shows Zero Stats

**Symptom**: PricingStatsWidget shows all zeros.

**Checks**:

1. Data exists:
```php
PriceList::active()->count();
```

2. Owner scoping correct:
```php
PriceList::forOwner($owner)->count();
```

3. Promotion stats (if expected):
```php
// Statistics are available only when the promotions package is installed.
class_exists(Promotion::class);
```

---

## Authorization Issues

### Cannot Create/Edit Records

**Symptom**: Getting authorization errors when saving.

**Checks**:

1. Filament policies configured correctly
2. Owner context is set for multitenancy
3. Record belongs to current owner

### Cross-Tenant Access Blocked

**Symptom**: `AuthorizationException` when accessing records.

**Cause**: Attempting to access record belonging to different owner.

**Solution**: This is expected behavior. Ensure correct owner context:
```php
use AIArmada\CommerceSupport\Support\OwnerContext;

OwnerContext::withOwner($correctTenant, fn () => /* ... */);
```

---

## Performance Issues

### Slow Product Searches

**Symptom**: Searchable selects are slow.

**Solutions**:

1. Add database indexes:
```sql
CREATE INDEX idx_products_name ON products (name);
CREATE INDEX idx_product_variants_sku ON product_variants (sku);
```

2. Limit search results (already set to 50)

3. Optimize search queries with specific columns

### Widget Polling Overhead

**Symptom**: Dashboard feels slow.

**Solution**: Increase polling interval:
```php
protected ?string $pollingInterval = '120s'; // Extend to 2 minutes
```

Or disable polling:
```php
protected ?string $pollingInterval = null;
```

---

## Debugging Tips

### Check Plugin Registration

```php
// In tinker
$panel = Filament::getPanel();
$plugins = $panel->getPlugins();
dd(array_keys($plugins));
// Should include 'filament-pricing'
```

### Verify Registered Resources

```php
$panel = Filament::getPanel();
$resources = $panel->getResources();
dd($resources);
```

### Check Owner Context in Requests

Add temporary debugging:
```php
// In a resource
public static function getEloquentQuery(): Builder
{
    logger('Owner Context', [
        'owner' => OwnerContext::resolve(),
        'enabled' => \AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory::fromConfig('pricing.owner')->enabled,
    ]);
    
    // ... rest of method
}
```

### Test Calculation Manually

```php
use AIArmada\Pricing\Contracts\PriceCalculatorInterface;

$calc = app(PriceCalculatorInterface::class);
$product = Product::first();

$result = $calc->calculate($product, 1);
dd($result->toArray());
```

---

## Getting Help

1. Check activity logs for price changes:
```php
$priceList->activities()->get();
```

2. Verify database state:
```sql
SELECT * FROM price_lists WHERE is_active = true;
SELECT * FROM prices WHERE price_list_id = 'uuid';
```

3. Test with multitenancy disabled:
```bash
# Temporarily
PRICING_OWNER_ENABLED=false
```
