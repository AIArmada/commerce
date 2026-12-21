---
title: Usage
---

# Usage

After registering `FilamentPersonsPlugin`, the configured resources appear in
the navigation group from `filament-persons.navigation.group`.

## Resources

- **Persons** — manage identity records and their names, title assignments,
  credential assignments, and affiliations through relation managers.
- **Titles** — manage title names, categories, usage position, language, and
  ordering.
- **Title issuers** — manage issuer names and issuer types.
- **Credential definitions** — manage credential names, short forms, fields,
  languages, and credential types.

The resource form and table surfaces use the domain relationships supplied by
`aiarmada/persons`. Configure morph aliases and optional country resolution in
the domain package rather than in this adapter.

Title and credential assignments share one form between create and edit:
expiry must fall on or after the awarded/obtained date, and duplicates are
rejected with a validation error. Affiliation institutions resolve from
`persons.models.institution` when configured (owner-aware when the institution
model is owner-scoped).

The affiliation institution picker reads its display value from
`filament-persons.resources.institution.label_column` (default `name`) and
searches only `filament-persons.resources.institution.search_columns` (default:
the label column). Configure both when your institution model uses different
attributes, including UUID identifiers. PostgreSQL case-insensitive literal search treats `%`, `_`, and backslashes as ordinary characters.

## Authorization

Every resource gates access through its model policy (`FilamentGate` / `PermissionKey::forModel`) abilities:

| Resource | Ability prefix |
|----------|----------------|
| Persons | `person.*` |
| Titles | `title.*` |
| Title issuers | `title-issuer.*` |
| Credential definitions | `credential-definition.*` |

Each prefix supports `viewAny`, `view`, `create`, `update`, and `delete`.

## Disabling a resource

Disable a resource in `config/filament-persons.php`, then clear cached panel
components if the panel is cached:

```php
'resources' => [
    'enabled' => [
        'credential_definition' => false,
    ],
],
```

The other resource flags may be configured independently.

## Featured people

The Persons table exposes a **Featured** column and ternary filter built from
the domain `is_featured` field. The Person form includes a **Featured** toggle;
applications can relabel or add helper text when the selection powers a
specific surface.

The table is reorderable by `order_column`. Reordering is authorized with the
same `person.update` ability as editing, checked with `FilamentGate`, so only
administrators who can curate people can change the order. Filter the table to
**Featured** before dragging to keep the curated list in view; the reorder
request persists the new positions through the Sortable APIs.

The standard Persons list uses the domain reorder action, preserving filtered-out featured positions. Reorder mode lists featured records only. Applications overriding the list page must route `reorderTable()` through that action, enforce their curation authorization, and record application audit outcomes through its transactional callback.
