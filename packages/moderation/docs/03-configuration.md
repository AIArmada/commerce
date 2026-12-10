---
title: Configuration
---

# Configuration

`config/moderation.php` controls owner mode and the default block duration.

## Database

Table names are canonical literals shared by the models and migrations (`moderation_blocks`, `moderation_actions`). There is no `database` config section and no table remapping.

> **warning**
>
> Breaking change: installs that published the old `moderation.database.*` keys or set `MODERATION_TABLE_PREFIX`, `MODERATION_TABLE_BLOCKS`, or `MODERATION_TABLE_ACTIONS` must rename their tables to the canonical names before upgrading. The published config keys are ignored and removed.

## Owner scoping

```php
'owner' => [
    'enabled' => env('MODERATION_OWNER_ENABLED', true),
    'include_global' => env('MODERATION_OWNER_INCLUDE_GLOBAL', false),
    'auto_assign_on_create' => env('MODERATION_OWNER_AUTO_ASSIGN_ON_CREATE', true),
],
```

- `owner.enabled` turns owner-aware validation and scoping on or off
- `owner.include_global` explicitly includes global moderation rows in owner queries
- `owner.auto_assign_on_create` controls inheritance of the current owner on new rows
- When enabled, blocks and moderation actions inherit the current owner and are isolated by the global owner scope

## Defaults

```php
'defaults' => [
    'block_duration_days' => (int) env('MODERATION_BLOCK_DURATION_DAYS', 30),
],
```

- `defaults.block_duration_days` sets the fallback expiry for new blocks when no explicit expiry is passed

## Actors

```php
'actors' => [
    'allowed_types' => [
        App\Models\Admin::class,
    ],
],
```

- `actors.allowed_types` restricts which model classes may be resolved as `blockedBy`/`actionedBy` actors from an ID plus class name
- Empty (the default) allows any `Model` subclass; owner-scoped actors are still validated against the current owner
- Listing classes rejects anything else with an `InvalidArgumentException`; morph-map aliases resolve to their mapped class before the check, so allowlisting the class also covers its alias
