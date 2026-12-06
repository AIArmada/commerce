# Database Guidelines

## Database Engine
- PostgreSQL is the only supported relational database engine in Commerce-owned code, migrations and tests.
- Use PostgreSQL-native SQL and remove driver-specific compatibility branches rather than maintaining parallel implementations.
- Database tests must use isolated disposable PostgreSQL schemas; pure unit tests must not require database initialization.

## Primary Keys
- Use `uuid('id')->primary()` for primary keys.

## Foreign Key Columns
- Use `foreignUuid('col')` for foreign-key columns only.
- Do not add database foreign-key constraints.

## Integrity Rules
- Never add database foreign-key constraints or referential cascades. UUID reference columns use `foreignUuid()` without `constrained()`. Unique indexes, including PostgreSQL partial unique indexes, are permitted for business uniqueness.
- Enforce cascades and integrity in application logic through models, Actions, and services.
- Do not implement application soft deletion (`SoftDeletes`, `softDeletes()`, `softDeletesTz()`). Preserve externally defined lifecycle fields, including CHIP Send `deleted_at`, when required by the verified provider contract. A provider timestamp is not an Eloquent soft-delete mechanism.
- Before changing third-party integrations, compare the official versioned API contract and preserve required fields, signatures, identifiers, status semantics and payload formats. Generic installed skill examples do not override verified provider contracts or Commerce-owned database policy.

## Lifecycle Columns
- Lifecycle columns are always named `status`. The `state` column name is reserved for geographic address regions (province/state next to `city`/`postcode`) or for mirroring an external API field name.
- Record business-critical terminal transitions in dedicated `timestampTz` columns.
- Use `*_at` for the actual transition time and keep scheduled deadlines such as `expires_at` separate.
- Non-terminal states use toggle timestamps (set on entry, cleared on exit, e.g. `held_at`); terminal states record once and never clear.
- Binary active/inactive lifecycles may use a single toggle timestamp (`deactivated_at`/`hidden_at`) with a scope instead of a `status` column.
- Do not bury lifecycle events in JSON or booleans when the timestamp matters operationally.

## Migrations
- Keep migrations safe and idempotent.
- No `down()` method is required.
- Evolve schema by editing the owning migration in place; do not add a new migration file per schema change and do not drop and recreate tables to alter them.
- Do not write data backfills or migrations that reinterpret legacy semantics; new columns start clean with no legacy null meaning.

## JSON Columns
- Use PostgreSQL JSONB for all JSON columns in Commerce migrations and test schemas (`$table->jsonb(...)`). Do not add JSON type configuration or conditional JSON indexes.

## Verification
- Run `php .github/scripts/check-migration-policy.php` (CI also runs its fixtures).
- Reject foreign-key declarations and referential actions: `rg -ni -- '->\s*(foreign|constrained|cascadeOnDelete|restrictOnDelete|nullOnDelete|noActionOnDelete|onDelete|onUpdate)\s*\(|\bFOREIGN\s+KEY\b' packages/*/database`
- Ensure no soft deletes slipped in: `rg -n -- "softDeletes\(|SoftDeletes" packages/*/database packages/*/src`
- Reject plain JSON columns: `rg -n -- '->json\s*\(' packages/*/database demo/database tests/database`
