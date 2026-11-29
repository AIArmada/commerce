---
title: Multitenancy
---

# Multitenancy

The tax package supports multi-tenant architectures using the `commerce-support` owner scoping system, allowing tax zones and rates to be isolated by tenant (merchant, store, organisation).

## Enabling Owner Mode

```php
// config/tax.php
'features' => [
    'owner' => [
        'enabled' => env('TAX_OWNER_ENABLED', false),
        'include_global' => false,
    ],
],
```

```env
TAX_OWNER_ENABLED=true
```

> **warning**
> The default is `false` (single-tenant). Without enabling this, all tenants share the same tax zones and rates. Always set `TAX_OWNER_ENABLED=true` in multi-tenant deployments.

## Binding the Owner Resolver

Bind `OwnerResolverInterface` in `AppServiceProvider::register()`:

```php
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;

$this->app->bind(OwnerResolverInterface::class, function () {
    return new class implements OwnerResolverInterface {
        public function resolve(): ?\Illuminate\Database\Eloquent\Model
        {
            return auth()->user()?->currentTeam;
        }
    };
});
```

## How It Works

When `owner.enabled` is `true`:

1. `TaxZone` queries are automatically scoped to the resolved owner
2. New zones get `owner_type` / `owner_id` set automatically
3. If the owner cannot be resolved, the operation throws `NoCurrentOwnerException` rather than falling back to global reads. Use `OwnerContext::withOwner(null, ...)` for deliberate global work
4. Tax calculation uses only zones that belong to the current owner (plus global zones if `include_global` is configured)

## Owner-Scoped Models

| Model | Owner Columns |
|-------|--------------|
| `TaxZone` | `owner_type`, `owner_id` |
| `TaxRate` | `owner_type`, `owner_id` |
| `TaxExemption` | `owner_type`, `owner_id` |

All three read their boundary from `tax.features.owner`, so they are scoped independently
rather than inherited from `TaxZone`.

## Global Tax Zones

Tax zones with `owner_id = null` are **global**: they belong to no tenant, not to every
tenant (e.g. platform-wide national GST/SST rates). The default does **not** include global
zones in queries (`include_global = false`):

```php
use AIArmada\Tax\Models\TaxZone;

// Owner-only zones
$zones = TaxZone::forOwner($tenant)->get();

// Owner zones + global platform zones
$zones = TaxZone::forOwner($tenant, includeGlobal: true)->get();
```

> **info**
> `include_global` has no env override — set it directly in `config/tax.php`. Enable it if your deployment has shared platform tax zones (e.g. country-level rates) alongside per-tenant custom rates. `forOwner(null)` means global-only, not "all owners"; use `globalOnly()` to select global rows explicitly.

## Tax Calculation in Multi-Tenant Context

The tax calculator uses `OwnerContext::resolve()` internally. Ensure the owner context is set before calculating:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Tax\Facades\Tax;

// Owner context already set (e.g. via middleware) — just calculate
$result = Tax::calculateTax($amountInCents, 'standard', $zoneId, $context);

// Explicit context for background processing
OwnerContext::withOwner($tenant, function () use ($amountInCents, $zoneId, $context): void {
    $result = Tax::calculateTax($amountInCents, 'standard', $zoneId, $context);
});
```

## Querying with Owner Scope

```php
use AIArmada\Tax\Models\TaxZone;

// Automatically scoped (global scope applied)
$zones = TaxZone::query()->get();

// Explicit owner
$zones = TaxZone::forOwner($tenant)->get();

// Platform-wide zones only
$zones = TaxZone::globalOnly()->get();
```

## Write Path Validation

For inbound IDs on mutation paths (Filament actions, API handlers, jobs), resolve records with `OwnerWriteGuard` instead of raw `find()` lookups.

```php
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Tax\Models\TaxZone;

$zone = OwnerWriteGuard::findOrFailForOwner(
    TaxZone::class,
    $zoneId,
    owner: OwnerContext::CURRENT,
    includeGlobal: false,
);
```

This keeps tenant-context writes fail-closed and prevents cross-tenant/global-row mutation by submitted IDs.

## Global Classes and Reference Writes

When `include_global` is enabled, an owner can reference a global `TaxClass` from its own rates, but no owner can reference another owner's class. Rate writes lock every accessible class row for the submitted slug, so an owner class and a global class with the same slug are both protected from concurrent deletion.

Deleting a global class reassigns:

- global rates to the retained global class, or to the built-in `standard` slug when none remains,
- owned rates that reference the global class to the built-in `standard` slug,
- no rates for owners that define their own class with the same slug.

Deleting an owner class only reassigns that owner's rates within the same owner scope. Deleting a global class requires `OwnerContext::withOwner(null, ...)`; a tenant owner cannot delete a global row.

## Testing

```php
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;

it('scopes tax zones to owner', function () {
    config(['tax.features.owner.enabled' => true]);

    $teamA = Team::factory()->create();
    $teamB = Team::factory()->create();

    app()->instance(OwnerResolverInterface::class, new class($teamA) implements OwnerResolverInterface {
        public function __construct(private \Illuminate\Database\Eloquent\Model $owner) {}
        public function resolve(): ?\Illuminate\Database\Eloquent\Model { return $this->owner; }
    });

    TaxZone::factory()->create(['owner_type' => $teamA->getMorphClass(), 'owner_id' => $teamA->id]);
    TaxZone::factory()->create(['owner_type' => $teamB->getMorphClass(), 'owner_id' => $teamB->id]);

    expect(TaxZone::query()->count())->toBe(1);
});
```

Owner context is required for both item and shipping tax calculations when owner scoping is enabled, even when the applicable tax is disabled. Use an explicitly global context for intentional global calculations.
