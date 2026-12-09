---
title: Filament Addressing Configuration
---

## Config File

The config file is:

```txt
config/filament-addressing.php
```

Sections are ordered as:

1. Navigation
2. Features
3. Resources

## Navigation

```php
'navigation' => [
    'enabled' => true,
    'group' => 'Addressing',
    'sort' => 80,
    'icons' => [
        'countries' => 'heroicon-o-globe-alt',
        'states' => 'heroicon-o-map',
        'cities' => 'heroicon-o-building-office',
        'areas' => 'heroicon-o-map',
        'addresses' => 'heroicon-o-map-pin',
        'snapshots' => 'heroicon-o-document-text',
        'postal_codes' => 'heroicon-o-envelope',
        'resolution_gaps' => 'heroicon-o-exclamation-circle',
    ],
],
```

Use this to control menu visibility, grouping, ordering, and icons.

The `enabled` flag controls whether the adapter registers the resource with the Filament panel. The `sort` value is the base order for country, state, city, area, postcode, address, snapshot, and resolution gap resources.
Each resource reads its icon from `navigation.icons.*`.

## Tables

This package has no `tables` config section. Table behaviour is configured per resource through the `resources.*` toggles below.

## Features

```php
'features' => [
    'country_editing' => false,
    'area_import' => true,
    'area_export' => true,
    'address_export' => false,
    'show_source_payload' => false,
    'postal_code_import' => false,
    'postal_code_export' => false,
    'gap_actions' => true,
],
```

### Country Editing

Keep disabled unless you want to allow safe editing of seeded ISO country/territory display metadata.

Country editing only becomes available when both `resources.countries.read_only` is `false` and `features.country_editing` is `true`.

Do not edit ISO2 or ISO3 values from the UI.

### Address Export

Keep disabled unless you want the central Address resource to expose a built-in export action.

Address exports honor the configured address model and are scoped to the current owner, matching the resource list query.

### Postcode Import And Export

Both default to disabled. Enable them to show import/export header actions on the postcode list. The importer delegates to core admin import orchestration; expected columns and round-trip boundaries are described in [Usage](./04-usage.md#manage-postcodes).

### Source Payloads

Area source payloads and metadata can be large and provider-specific. Keep hidden unless an admin/debug panel needs them. This setting controls their area detail display; source identity and sync time remain visible.

### Gap Actions

Enabled by default. Disable to hide the match-to-area and ignore row actions (plus bulk ignore) on the resolution gap list. The actions are also hidden when `resources.resolution_gaps.read_only` is `true`. Matching requires the existing gap edit permission plus area view and update authorization; area selections are filtered by area view authorization, and matching is blocked while the areas resource is read-only because it writes global area aliases.

## Resources

```php
'resources' => [
    'countries' => [
        'enabled' => true,
        'read_only' => true,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'states' => [
        'enabled' => true,
        'read_only' => false,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'cities' => [
        'enabled' => true,
        'read_only' => false,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'areas' => [
        'enabled' => true,
        'read_only' => false,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'postal_codes' => [
        'enabled' => true,
        'read_only' => false,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'resolution_gaps' => [
        'enabled' => true,
        'read_only' => false,
        'model' => null, // Uses the Addressing feature's configured resolution gap model.
    ],

    'addresses' => [
        'enabled' => false,
        'read_only' => false,
        'model' => null, // Defaults to the owning Addressing feature model; set a model class-string to override.
    ],

    'snapshots' => [
        'enabled' => false,
        'model' => null, // Defaults to the AddressLifecycle snapshot model.
    ],
],
```

> **danger**
> Do not enable `addresses` or `snapshots` in a tenant-aware application until owner-safe queries and policies have been verified.
