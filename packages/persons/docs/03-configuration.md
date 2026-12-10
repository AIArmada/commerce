---
title: Persons Configuration
---

## Configuration file

Publish the config with:

```bash
php artisan vendor:publish --tag="persons-config"
```

## Table names

Table names are canonical literals shared by the models, relations, and
migrations (`persons`, `person_names`, `title_categories`, `titles`,
`title_issuers`, `title_assignments`, `credential_definitions`,
`credential_assignments`, `affiliations`, `affiliation_roles`). There is no
`database` config section and no table remapping.

> [!warning]
> Breaking change: installs that published the old `persons.database.table_prefix` / `persons.database.tables.*` keys must rename their tables to the canonical names (or point a connection prefix at them) before upgrading. The published config keys are ignored and removed.

## JSONB columns

All database JSON columns use PostgreSQL JSONB.

## Model overrides

The host application may subclass `Person`, the shared identity root. `Person` is resolved through `AIArmada\Persons\Support\ModelResolver`. The feature models (`PersonName`, `Title`, `TitleCategory`, `TitleIssuer`, `TitleAssignment`, `CredentialDefinition`, `CredentialAssignment`, `Affiliation`, `AffiliationRole`) are final and cannot be subclassed:

```php
'models' => [
    'person' => env('PERSONS_MODEL_PERSON', \AIArmada\Persons\Models\Person::class),
    'country' => env('PERSONS_MODEL_COUNTRY'),
    'institution' => env('PERSONS_MODEL_INSTITUTION'),
],
```

Leave `institution` unset when there is no host institution model. An
`institution_id` value is rejected until a valid Eloquent institution model is
configured; null remains valid.

## Optional integrations

```php
'integrations' => [
    'addressing' => [
        'enabled' => (bool) env('PERSONS_ADDRESSING_ENABLED', class_exists(\AIArmada\Addressing\Features\Geography\Api\GeographyAdminApi::class)),
    ],
],
```

- **addressing** — enables nationality/title/issuer country relations. It
  defaults on when the addressing Geography Api is available; the country model then resolves through the Api unless `PERSONS_MODEL_COUNTRY` overrides it and can be disabled with
  `PERSONS_ADDRESSING_ENABLED=false`.

When addressing is disabled, country pointers must remain null and any
configured country relation is fail-closed.

### Media

`spatie/laravel-medialibrary` is not required by the base package. Install it when you need media collections on your Person subclass.

```bash
composer require spatie/laravel-medialibrary
```

## Wiring events integration

The events package references persons only through its polymorphic `involveable`. Register the alias and the person class from the application's `AppServiceProvider::boot()`:

```php
use AIArmada\Persons\Models\Person;
use Illuminate\Database\Eloquent\Relations\Relation;

Relation::morphMap(['person' => Person::class]);
```
