# FilamentInventory Package Architecture

Namespace: `AIArmada\FilamentInventory`. Layout: `single`.

- Own durable writes in src/Actions or src/Persistence; use Drivers for external systems.
- Keep entry points thin and delegate durable mutations.
- Do not import host App classes, mutate application globals, call env outside config or add inline static-analysis suppressions.
- Keep Contracts and Data pure; no Eloquent, HTTP types, Actions or Drivers.
- Update consumers directly and delete superseded code. No compatibility shims or backfill.
- From the Commerce monorepo root, run `vendor/bin/dune architecture`, the root Level 8 PHPStan check, affected Pest tests and scoped Pint before declaring completion.
