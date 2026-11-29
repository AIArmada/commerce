---
title: Multitenancy
---

# Multitenancy

The pricing package fully supports multitenancy through owner scoping, allowing different tenants (owners) to have their own isolated pricing data.

## Enabling Multitenancy

Enable owner scoping in your configuration:

```php
// config/pricing.php
'features' => [
    'owner' => [
        'enabled' => env('PRICING_OWNER_ENABLED', false),
        'include_global' => false,
        'auto_assign_on_create' => true,
    ],
],
```

Or via environment variable:

```bash
PRICING_OWNER_ENABLED=true
```

## How It Works

When multitenancy is enabled:

1. **All queries are automatically scoped** to the current owner context
2. **Writes are validated** to ensure data belongs to the correct owner
3. **Cross-tenant operations are prevented** by authorization checks
4. **Owner is automatically assigned** when creating new records

## Owner Context

The package uses `AIArmada\CommerceSupport\Support\OwnerContext` to resolve the current owner. There is no `set()`/`clear()` — use `withOwner()` for scoped work and `setForRequest()` from middleware:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

// Scoped work (any context: HTTP, console, queue)
$priceLists = OwnerContext::withOwner($tenant, fn () => PriceList::all());

// Explicit global work
PriceList::all(); // inside OwnerContext::withOwner(null, fn () => ...)

// HTTP middleware only
OwnerContext::setForRequest($tenant);

// Resolve current owner
$owner = OwnerContext::resolve();
```

> **warning**
> `setForRequest()` throws a `RuntimeException` outside an active HTTP request. Never use it as a general escape hatch.

## Querying with Owner Scope

### Automatic Scoping

When owner mode is enabled, queries are automatically scoped:

```php
// Automatically scoped to current owner
$priceLists = PriceList::all();
$prices = Price::where('amount', '>', 1000)->get();
```

### Explicit Scoping

Use the `forOwner` scope for explicit control:

```php
// Scope to specific owner
$lists = PriceList::forOwner($tenant)->get();

// Include global (ownerless) records
$lists = PriceList::forOwner($tenant, includeGlobal: true)->get();

// Global records only — owner = null means global-only, never "all owners"
$globalLists = PriceList::globalOnly()->get();

// Cross-tenant read: drop the global scope entirely (privileged)
$allLists = PriceList::withoutOwnerScope()->get();
```

## Sharing config and owner context

Owner scoping is configured per package and resolved through `commerce-support`:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

// Check if owner scoping is enabled
if (config('pricing.features.owner.enabled', false)) {
    // Owner scoping is active
}

// Check if global records should be included
$includeGlobal = config('pricing.features.owner.include_global', false);

// Resolve current owner
$owner = OwnerContext::resolve();

// Apply scoping to any query — models use the global scope automatically
$query = PriceList::forOwner($owner);
```

## Write Protection

The package enforces owner boundaries on all write operations:

### Creating Records

```php
// Owner is automatically assigned from context
$priceList = PriceList::create([
    'name' => 'Retail',
    'slug' => 'retail',
]);
// $priceList->owner_type = 'App\Models\Tenant'
// $priceList->owner_id = 'current-tenant-uuid'
```

### Updating Records

```php
// This will throw AuthorizationException if price list
// belongs to a different owner
$priceList->update(['name' => 'Updated Name']);
```

### Deleting Records

```php
// Protected against cross-tenant deletion
$priceList->delete(); // Validates owner first
```

## Validation on Foreign Keys

When saving prices or tiers, the package validates that related records belong to the same owner:

```php
// This validates:
// 1. Price list exists in owner scope
// 2. Priceable entity exists in owner scope (if it uses HasOwner)
$price = Price::create([
    'price_list_id' => $priceList->id,
    'priceable_type' => Product::class,
    'priceable_id' => $product->id,
    'amount' => 5000,
]);
```

Owner-scoped price and tier writes fail closed when the morph type is missing or cannot be resolved to an installed model class. A tenant price may reference an owned record from the same owner, or a global record when `include_global` is enabled. A global price may reference only global records; tenant-owned references are rejected. Non-Eloquent `Priceable` implementations remain valid shared types.

## Global Records

Global records (where `owner_type` and `owner_id` are `null`) are shared only when a query opts in via `include_global`. Plain owner-scoped reads never see them, and `owner = null` never means "all owners":

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

// Create a global price list inside an explicit global context
$globalList = OwnerContext::withOwner(null, fn () => PriceList::create([
    'name' => 'Default Retail',
    'slug' => 'default-retail',
    'is_default' => true,
]));

// Tenants see it only with include_global
PriceList::forOwner($tenant, includeGlobal: true)->get();
```

## Price Calculator with Multitenancy

The price calculator automatically respects owner scoping:

```php
$calculator = app(PriceCalculatorInterface::class);

// Context automatically uses current owner
// All price lookups are owner-scoped
$result = $calculator->calculate($product, 1, [
    'customer_id' => $customer->id,
]);
```

## Best Practices

1. **Always set owner context** in middleware before processing requests
2. **Use `forOwner()` scope** when querying across different contexts
3. **Test cross-tenant protection** with regression tests
4. **Be careful with global records** — they are only visible to a tenant that opts in with `include_global: true`
5. **Validate foreign IDs** even in Filament forms (defense-in-depth)

## Example: Middleware Setup

```php
namespace App\Http\Middleware;

use AIArmada\CommerceSupport\Support\OwnerContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetOwnerContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->user()?->tenant;

        if ($tenant) {
            OwnerContext::setForRequest($tenant);
        }

        return $next($request);
    }
}
```

> **info**
> `OwnerContext` stores HTTP state on the request attributes bag, which Octane clears between worker cycles. Console commands and queued jobs have no request, so they must use `OwnerContext::withOwner()` instead.
