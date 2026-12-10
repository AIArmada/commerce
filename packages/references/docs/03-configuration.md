---
title: Configuration
---

# Configuration

`config/references.php` controls the owner boundary and slug generation defaults.

## Database

Table names are canonical literals shared by the models, relations, and migrations (`references`, `reference_contributors`). There is no `database` config section and no table remapping.

> [!warning]
> Breaking change: installs that published the old `references.database.*` keys must rename their tables to the canonical names (or point a connection prefix at them) before upgrading. The published config keys are ignored and removed. The `references_table()` helper now returns its key unchanged.

## Owner scoping

```php
'owner' => [
    'enabled' => env('REFERENCES_OWNER_ENABLED', true),
    'include_global' => env('REFERENCES_OWNER_INCLUDE_GLOBAL', false),
    'auto_assign_on_create' => env('REFERENCES_OWNER_AUTO_ASSIGN_ON_CREATE', true),
],
```

- `owner.enabled` enables the shared `commerce-support` owner scope
- `owner.include_global` must be enabled explicitly when owner queries should include global rows
- `owner.auto_assign_on_create` controls inheritance of the current owner for new references
- Bind `OwnerResolverInterface` in the host application and use `OwnerContext::withOwner()` for scoped work

## Slug

```php
'slug' => [
    'source' => env('REFERENCES_SLUG_SOURCE', 'title'),
    'max_length' => (int) env('REFERENCES_SLUG_MAX_LENGTH', 200),
],
```

- `slug.source` selects the model attribute used to generate slugs
- `slug.max_length` caps the generated slug length

## Media

Media collections are registered on `Reference` and use `config('references.media.disk')`. Accepted mime types are JPEG, PNG, and WebP, with responsive images enabled.

Reference deletion uses the configured `media-library.media_model`. Media models without an explicit connection inherit the reference connection. An explicit media connection is supported only when it resolves to the same connection as the reference; a cross-connection media cascade is rejected before any rows are written because it cannot share the reference transaction.

| Collection | Cardinality |
| --- | --- |
| `front_cover` | single file |
| `back_cover` | single file |
| `gallery` | multiple files |
