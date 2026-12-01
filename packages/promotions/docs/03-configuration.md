---
title: Configuration
---

# Configuration

The promotions package exposes database and owner-scoping settings.

## Full configuration

```php
// config/promotions.php
return [
    'database' => [
        'json_column_type' => env('PROMOTIONS_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'promotions' => 'promotions',
            'promotionables' => 'promotionables',
        ],
    ],

    'defaults' => [
        'currency' => 'MYR',
    ],

    'owner' => [
        'enabled' => env('PROMOTIONS_OWNER_ENABLED'),
        'include_global' => env('PROMOTIONS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('PROMOTIONS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],
];
```

## Owner defaults

- The package inherits global owner settings when its own keys are unset; explicitly set `owner.enabled` to override the global value. Once enabled, reads and writes are owner-aware.
- `include_global = false` is fail-closed; owner-scoped queries do not include global rows unless explicitly requested.
- `auto_assign_on_create = true` assigns owner automatically when an owner context exists.

The three owner settings are nullable environment overrides.

Promotion owner tuples are enforced by the model and by the order-redemption listener. Cross-owner administration must enter an explicit `OwnerContext::withOwner(...)` scope.

## Database settings

- `database.tables.*` overrides table names.
- `database.json_column_type` is read by the promotions migrations and defaults to `jsonb`.

## Defaults

- `defaults.currency` is a literal `'MYR'`, not env-driven. All `discount_value`
  amounts for `PromotionType::Fixed` are integer minor units.

## Environment overrides

If needed, override in your app-level published config. The package itself does not ship a `promotions.targeting.*` config section.

## Accessing config in code

```php
$table = config('promotions.database.tables.promotions');
$scope = \AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory::fromConfig('promotions.owner');
$ownerEnabled = $scope->enabled;
$includeGlobal = $scope->includeGlobal;
```

## Evaluation time and usage limits

`PromotionService::getApplicablePromotions()` delegates to the canonical `getApplicablePromotionsAsOf()` with the current instant, so current checkout totals are preserved through the single implementation. Use `getApplicablePromotionsAsOf()` directly for reports and historical evaluation. Per-customer limits are checked against owner-scoped order discount allocations when the Orders package is available. If Orders is not installed, the service logs a skip reason and continues without throwing.

Usage redemption uses an atomic increment-or-reject update. Call `tryIncrementUsage()` when the caller needs a boolean result; `incrementUsage()` throws a `LogicException` when the configured usage limit has already been reached.
