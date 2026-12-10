---
title: Persons Troubleshooting
---

## Country relation returns null despite `country_id` being set

The package does not hard-reference `AddressCountry`. Ensure:
1. `aiarmada/addressing` is installed
2. `PERSONS_ADDRESSING_ENABLED=true` is set
3. `persons.models.country` is configured
4. The row behind `nationality_country_id` exists (read through
   `Person::nationalityCountry()`)

## Formatted name is empty

Ensure the person's `name` column is not null — it's the fallback display value. Title-active query filters `status = 'active'`; verify the assignment is active.

## Polymorphic morph columns store FQCN instead of short alias

Register the morph map in `AppServiceProvider::boot()`:

```php
persons_register_morph_map('person');
```

Or manually:

```php
use AIArmada\Persons\Models\Person;
use Illuminate\Database\Eloquent\Relations\Relation;

Relation::morphMap(['person' => Person::class]);
```

## Table name collisions with other packages

Table names are canonical literals (`persons`, `person_names`, `titles`, and so on) and cannot be remapped through config. To avoid collisions with another package, run persons on a database connection with a table prefix, or rename the tables and point that connection at the renamed schema.

## Slug and primary uniqueness indexes

- `persons.slug` is unique when non-null using a partial `WHERE slug IS NOT NULL` unique index on PostgreSQL (multiple `NULL` slugs remain valid).
- `person_names` and `affiliations` enforce one primary per scope with partial unique indexes on PostgreSQL.
- Slug collisions resolve as `<slug>-<short-uuid>` with a numeric suffix; generation throws `LogicException` after 100 attempts.
- Primary replacement keeps its `lockForUpdate` demotion in a transaction; the partial unique is the database backstop, so a unique-violation on concurrent writes means retry the write.
