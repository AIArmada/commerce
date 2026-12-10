---
paths:
  - packages/**
  - demo/app/Features/**
---

# Features

For Commerce packages, use the root Dune development skill and its canonical ownership and boundary rules. The demo remains independently governed by Commerce.

## Ownership and Laravel Composition
- Declare owned resources in each feature's schema 1 `feature.json` `owns` list. Declare deliberate public exports using exact relative paths where appropriate. Metadata is for development tooling only.
- Register feature service providers explicitly in the package's root provider. Use native Laravel bindings, contextual injection, events and tags for extensions; preserve existing runtime order and behavior.
- Keep writes within the owning capability, with explicit transaction, authorization and idempotency boundaries appropriate to the use case.

## Commerce Policies
- Follow `.ai/guidelines/model.blade.php`, `.ai/guidelines/database.blade.php` and `.ai/guidelines/multitenancy.blade.php` for UUIDs, config-backed `getTable()`, application-level cascades and tenant isolation.
- Keep entry points focused on transport, authorization and invoking domain behavior. Preserve route identities, middleware and authorization.
- Prefer constructor injection for actions. Use native Eloquent and Laravel facilities rather than redundant abstractions.
