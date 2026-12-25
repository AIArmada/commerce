<laravel-boost-guidelines>
=== .ai/00-overview rules ===

# AI Guidelines Overview (Monorepo Contract)

These files are intentionally split by concern for easier maintenance. Read and apply all of them, and keep each rule in the narrowest subject file that fits it.

## Guideline Map

- `00-overview` — contract, runtime baseline, verification baseline, repo navigation.
- `general` — agent interaction, planning, change shape, proof, git safety.
- `development` — tooling scope, code conventions, compatibility policy.
- `no-comments` — comment hygiene, allowed exceptions, and mechanical enforcement.
- `no-leftovers` — removal of obsolete implementation, temporary artifacts, and stale documentation.
- `database` — schema, columns, lifecycle timestamps, migrations, persistence policy.
- `model` — Eloquent base contract, relations, state-machine wiring.
- `config` — config keys, section order, JSON column type.
- `packages` — package boundaries, shared foundations, money, reusable orchestration.
- `docs` — package documentation structure and style.
- `filament` — Filament adapter and navigation rules.
- `multitenancy` — owner boundary, scoping, and enforcement.
- `phpstan` — static analysis and runtime-extension safety.
- `spatie` — preferred Spatie packages.
- `test` — test execution, parallelism, coverage.

- Dune architecture guidance is provided by the root `aiarmada/dune` development dependency. Read `.agents/skills/dune-development/SKILL.md`; run `vendor/bin/dune rules`, `vendor/bin/dune inventory`, and `vendor/bin/dune doctor`. Commerce Support does not distribute Dune.
- For package work, follow the Commerce model, database, and owner-scoping policies. Refresh Commerce Boost guidelines with `php artisan commerce:boost-update`, then `vendor/bin/dune sync`; refresh the project rules index using `php artisan commerce:boost-index-rules`.

## Rule Hierarchy

- Follow the strictest rule when guidance overlaps: security > data isolation > correctness > style.
- If instructions conflict or cannot both be satisfied, say so explicitly, explain the conflict, and choose the safest alternative.

## Runtime Baseline

- Target PHP 8.6+ only.
- Use Filament v5 APIs.
- Assume long-lived workers. Avoid request-leaking static mutable state, prefer request-scoped or container-scoped state, and keep code safe under Laravel Octane.

## Verification Baseline

- Prefer per-package checks instead of repo-wide runs.
- When a guideline requires verification, run it if feasible. If not, say exactly what the user must run.

## Project References

- Issues are tracked in this repo's GitHub Issues. See `docs/agents/issue-tracker.md`.
- Use the canonical labels `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, and `wontfix`. See `docs/agents/triage-labels.md`.
- Treat this repo as multi-context: read `CONTEXT-MAP.md` first, then the relevant `CONTEXT.md` and ADRs. See `docs/agents/domain.md`.

## Package Contexts

- Every `packages/<pkg>` root must have a `CONTEXT.md`.
- Read the owning package's `CONTEXT.md` before code search or edits.
- Use the package context to route work quickly: identify the package role, search surface, related packages, and follow-up reads.
- `CONTEXT.md` is a routing document, not a full spec or changelog. Keep it short, stable, and easy to scan.
- Required frontmatter: `title`, `package`, `status`, `surface`, `family`.
- Standard section order:
  - `## Snapshot`
  - `## Read next`
  - `## Guardrails`
- `Snapshot` should name the Composer package, the package role, the best starting search paths, and the related packages.
- `Read next` should point to the package docs in this order: `01-overview`, `03-configuration`, `04-usage`, `99-troubleshooting`, then `02-installation` when setup or publishing is involved. Add sibling `CONTEXT.md` files when cross-package changes are likely.
- `Guardrails` should state the package's ownership boundary, the main surfaces it owns, what belongs in sibling packages, and any must-follow review rule such as revalidating IDs or updating docs in the same pass.
- `filament-*` packages are adapters, not domain owners.
- If a task crosses core and Filament boundaries, read both contexts before editing.
- Package docs under `docs/*.md` are canonical. When public behavior or config changes, update the owning package's docs in the same pass.

=== .ai/config rules ===

# Config Guidelines

## Key Discipline

- Keep config keys minimal. If a key is defined but never read, remove it.
- Prefer opinionated defaults over excessive `env()` usage. Use env vars only for secrets or deploy-time values.
- Config comments should be section headers only; inline comments are only for non-obvious values.

## Section Order

- Core packages: Database -> Credentials/API -> Defaults -> Features/Behavior -> Integrations -> HTTP -> Webhooks -> Cache -> Logging.
- Filament packages: Navigation -> Tables -> Features -> Resources.

## JSON Columns

- JSONB is mandatory for database JSON columns; do not expose a configurable JSON column type.

## Verification

- Find config reads: `rg -n -- "config\('" packages/*/src packages/*/config`
- Find unused keys (typical pattern): `rg -n -- "config\('pkg\." packages/*/config | cat`

=== .ai/database rules ===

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
- Reject plain JSON columns: `rg -n -- '->json\s*\(' packages/*/database tests/database`

=== .ai/development rules ===

# Development Guidelines

## Tooling and Scope

- Run tools such as Pint, PHPStan, and Pest only on modified packages.
- If touching `packages/*/src/**`, run Pint only on the changed files or at least only on the changed packages.
- Never run Pint repo-wide "just to be safe"; it creates noisy diffs across unrelated packages.
- Prefer the standard project-local binaries directly (`./vendor/bin/pest`, `./vendor/bin/phpstan`, `./vendor/bin/rector`, `./vendor/bin/pint`) in a normal local shell.
- Do not add or commit machine-specific launcher files or symlinks such as `php-local`; personal PHP/Herd wrappers belong in local shell config, not the repository.
- Keep tracked agent and MCP config repo-safe. Local development credential files like `auth.json` may exist on your machine, but they must stay ignored and never be committed.
- Do not commit absolute home-directory paths, personal `SITE_PATH` values, or other machine-specific local tool wiring.

## Code Conventions

- Use `CarbonImmutable` or other immutable date/time objects wherever possible; avoid mutable `Carbon` unless you have a strong reason.

## Compatibility Policy

- Breaking changes are allowed when they improve the system. Backward compatibility is not required unless a task explicitly asks for it.
- Do not add backward-compatibility shims, legacy aliases, or deprecated-code paths; remove the old path instead of keeping both.

=== .ai/docs rules ===

# Documentation Guidelines

## Location and Structure

- Put package docs in `packages/<pkg>/docs/`.
- Required files: `01-overview.md`, `02-installation.md`, `03-configuration.md`, `04-usage.md`, `99-troubleshooting.md`.
- Use Markdown with YAML frontmatter. Every file must include a `title:` entry.

## Writing Rules

- Examples must be copy-paste ready, including imports and namespaces where relevant.
- Cross-reference related docs using relative links.
- Call out breaking changes explicitly and explain the migration path.

## Callouts

- Use the docs callout syntax consistently when a callout improves readability.
- Supported variants: `info`, `warning`, `tip`, `danger`.

=== .ai/filament rules ===

# Filament Guidelines

## Platform Rules

- Filament v5 is the target surface. If v5 documentation is thin, the equivalent v4 examples are acceptable because the APIs are compatible.
- Use the official Filament plugins for Tags, Settings, Media, and Fonts when those capabilities are needed.
- Use the built-in `ImportAction`, `ExportAction`, and `ExportBulkAction` for Eloquent record imports and exports. For calculated non-record analytical results, use native Filament actions solely as transport to the owning domain's export contract; do not create synthetic Eloquent records or a parallel Filament export engine.

## Tenancy

- All queries and all action handlers must still obey the owner-scoping contract.

## Navigation

### Config Standard

Every `filament-*` package MUST use a nested `navigation.group` key in its config file:

```php
// config/filament-xxx.php
'navigation' => [
    'group' => 'Default Group Name',
],
```

Settings pages use `navigation.settings_group` instead of `navigation.group`.

### Resource/Page Standard

Every Resource or Page MUST use `getNavigationGroup()` reading from config. Do NOT use the `$navigationGroup` static property:

```php
public static function getNavigationGroup(): string | UnitEnum | null
{
    return config('filament-xxx.navigation.group');
}
```

### Navigation Sort

When navigation sort order is configurable, use `getNavigationSort()` reading from config:

```php
public static function getNavigationSort(): ?int
{
    return config('filament-xxx.navigation.sort');
}
```

### Run-time Overrides

The `CommerceNavigation` engine (from `commerce-support`) supports overriding any navigation setting at runtime via `commerce-support.filament.navigation.items.{FQCN}`. Config-driven navigation is the foundation that makes this work — the engine reads a resource's config default, then merges runtime overrides on top.

## Verification

- Verify no static `$navigationGroup` remains: `rg "static.*\$navigationGroup" packages/filament-*/src`
- Verify config uses nested key: `rg "'navigation_group'" packages/filament-*/config` (should be empty)

=== .ai/general rules ===

# General Guidelines (Monorepo-Specific)

Use this file for cross-cutting judgment, planning, and change execution.

## Interaction Discipline

- When the user asks a question or raises a concern, answer it directly. Do not jump to editing files unless they explicitly ask for changes.
- If you start editing before the user finishes their thought, stop. Revert the premature edit and let them finish.

## Plan Before Coding

- For non-trivial work such as multi-step changes, architecture decisions, or risky edits, write a brief plan before coding.
- State assumptions explicitly. If there are multiple interpretations, name them and ask instead of guessing.
- Push back when a request is unclear, internally inconsistent, or overcomplicated.

## Choose the Right Shape of Change

- Switch to architecture-first when copying the existing pattern would spread a known design problem, duplicate shared logic across packages, or create a fix that is locally correct but systemically wrong.
- When you switch, say so explicitly: name the local pattern you are not copying, explain why, propose the smallest shared correction, and list the surfaces that need verification.
- Stay architecture-first in scope, not in blast radius: prefer one well-placed shared primitive or boundary correction over a broad rewrite.

## Keep the Change Surgical

- Do not add speculative abstractions, configurability, or error handling for impossible cases.
- If a 50-line fix is enough, do not write 200.
- Match existing style; do not refactor adjacent code, comments, or formatting.
- Clean up only your own mess.
- Mention unrelated dead code instead of deleting it.
- Remove only imports, variables, or functions your change makes unused.

## Proof

- Verify behavior before declaring done.
- Write a brief success criterion for multi-step work.
- Turn tasks into tests or checks when possible:
  - Add validation -> write failing tests first, then make them pass.
  - Fix a bug -> reproduce it with a test, then fix it.
  - Refactor -> verify behavior before and after.
- Every changed line should trace directly to the request.

## Git Safety

- Never use `git` to mass-delete, mass-revert, or bulk-reset work. No `git clean -fdx`, no `git reset --hard` across branches, no `git checkout -- .`, no `git push --force`, no `git push --delete` without explicit per-branch approval.
- Never run destructive git commands without explicit, per-command user approval.
- If a git operation would affect more than one commit, stop and ask first.
- `git stash` and `git stash pop` are safe. Avoid `git stash drop` and `git stash clear` — they permanently delete stashed work.

=== .ai/model rules ===

# Model Guidelines

## Base Model Contract

- Use `Illuminate\Database\Eloquent\Concerns\HasUuids`.
- Do not declare `protected $table`; implement `getTable()` so the default table name resolves from package config (prefixable and remappable per package).
- When a model has self-referencing relations, `getTable()` must also honor per-instance overrides (`return $this->table ?? <config resolution>;`): Laravel aliases the inner table via `setTable()` for self-join existence queries, and ignoring the alias silently misbinds the join to the outer table.

## Type Safety

- Type relations and collections with PHPDoc generics.

## Relationship Behavior

- Implement application-level cascades in `booted()` using delete or null-out behavior.
- Never rely on database cascades.

## Lifecycle

- When a model has a status or state machine, keep the enum, transition code, and lifecycle columns in sync.
- Keep the state-to-timestamp mapping centralised in the transition method or supporting trait.
- Use immutable date casts for lifecycle timestamps when the model supports them.
- Lifecycle column naming and timestamp shape are defined in the database guidelines.

=== .ai/multitenancy rules ===

# Multitenancy Guidelines

## Boundary and Trust

- Every package that stores tenant-owned data must define an explicit tenant boundary and enforce it on every read and write path.
- Multi-tenancy primitives live in `commerce-support`.
- Filament form options are not security. Always validate on the server.
- `owner_type` / `owner_id` is the default tenant boundary tuple. If a package customizes the column names, it must preserve the same semantics through `HasOwner` and `ownerScopeConfig()`, and it must not reuse the boundary columns for unrelated meaning.

## Runtime Ownership

- Owner enforcement is activated by `commerce-support.owner.enabled`.
- Bind `AIArmada\CommerceSupport\Contracts\OwnerResolverInterface` to resolve the current owner. When owner mode is enabled, using `NullOwnerResolver` is invalid and should fail fast.
- Use `OwnerContext::withOwner($owner, fn () => ...)` for scoped work and `OwnerContext::withOwner(null, fn () => ...)` for explicit global work.
- Use `OwnerContext::setForRequest()` only from middleware or framework integrations. Do not use it as a generic escape hatch.
- Use `AIArmada\CommerceSupport\Middleware\NeedsOwner` on routes or surfaces that must not proceed without a resolved owner.

## Data Model

- Tenant-owned tables use `$table->nullableMorphs('owner')`.
- Tenant-owned models use `HasOwner` from `commerce-support`.
- When scoping is package-configurable, implement `ownerScopeConfig()` via `HasOwnerScopeConfig` and set the package config key.
- Non-tenant ownership concepts such as wallet holder, payee, or actor must use different column names and relationships.

## Ownership Semantics

- Owner-scoped reads require either a resolved owner or explicit global context.
- Persisted owner tuples are immutable after creation. Owned rows must not be promoted, demoted, or reassigned by editing `owner_type` or `owner_id` directly.
- New owned rows may inherit the current owner automatically when `auto_assign_on_create` is enabled.
- Global writes are privileged. Mutating persisted global rows requires explicit global context.
- Helper methods such as `removeOwner()` are only safe on unsaved or new models.
- Default enforcement is a global `OwnerScope` when the model's owner scoping config is enabled.
- Default include-global is `false` unless business rules require otherwise.
- `owner = null` means global-only records, not "all owners".
- Cross-tenant or system operations are allowed only when the call site uses an explicit, greppable opt-out.
- Code that reads or mutates global rows must enter explicit global context instead of relying on a missing owner.

## Query And Write Enforcement

- Tenant-owned `HasOwner` models should rely on `commerce-support`'s `OwnerScope` rather than package-local ad hoc scoping logic.
- Intentionally cross-tenant work must use an explicit opt-out such as `->withoutOwnerScope()` or `withoutGlobalScope(OwnerScope::class)`.
- For inbound IDs on write paths, prefer `OwnerWriteGuard::findOrFailForOwner()` or `ResolveOwnedModelOrFailAction` over hand-rolled checks.
- Reads must be owner-enforced on every surface, UI and non-UI alike. Use `Model::forOwner($owner)` when intentionally selecting an owner context or including global rows, and use `Model::globalOnly()` for global-only records.
- Any inbound foreign IDs such as `location_id`, `order_id`, or `batch_id` must be validated as belonging to the current owner scope before attach or update.
- `DB::table(...)` paths touching tenant-owned data must apply `OwnerQuery::applyToQueryBuilder(...)` because Eloquent global scopes do not apply.
- If a package supports global rows, include-global behavior must be explicit and consistent.
- If you remove the global scope, immediately reapply scoping intentionally (`forOwner`, `globalOnly`, `OwnerQuery`, and so on) unless the operation is truly cross-tenant by design.

## HTTP, Filament, And Background Work

- Filament resources must return owner-safe queries from `getEloquentQuery()`.
- Validate IDs again inside `->action()` handlers for defense in depth, preferably with `OwnerWriteGuard` or `ResolveOwnedModelOrFailAction`.
- Scope relationship option queries and validate submitted IDs.
- Widgets, badges, counts, sums, exists checks, and other aggregates must be owner-scoped.
- Route model binding and download routes must not resolve cross-tenant rows for `HasOwner` models.
- Prefer hardened binding patterns where applicable, such as `OwnerRouteBinding::bind(...)`, an owner-safe query, or `ResolveOwnedModelOrFailAction`.
- Console commands, queued jobs, scheduled tasks, exports, reports, health checks, and webhooks must apply the same owner scoping as HTTP and Filament.
- Prefer `OwnerContextJob` for queued jobs, or implement `OwnerScopedJob` when you need an explicit owner payload contract.
- Commands and batch processing should iterate owners explicitly and wrap each unit of work in `OwnerContext::withOwner(...)`.
- Jobs and commands must not rely on ambient web auth to resolve the owner.

## Shared Infrastructure

- Use `OwnerCache` for tenant-sensitive cache keys. Never share raw cache keys across owners.
- Use `OwnerFilesystem` for tenant-sensitive file storage paths. Never concatenate raw `owner_id` paths manually.
- Use `OwnerScopeKey` when a package needs stable owner-specific cache or file prefixes.

## Verification

- Add at least one cross-tenant regression test proving reads are isolated and writes throw or abort.
- For `HasOwner` models, prefer reusing `commerce-support`'s `OwnerScopingContractTests` where practical.
- Grep for unscoped entry points:
  - `rg -n -- "::query\(|->query\(|getEloquentQuery\(" packages/<pkg>/src`
  - `rg -n -- "count\(|sum\(|avg\(|exists\(" packages/<pkg>/src`
  - `rg -n -- "DB::table\(" packages/<pkg>/src`
  - `rg -n -- "Route::.*\{.*\}" packages/<pkg>/routes`
  - `rg -n -- "withoutOwnerScope\(|withoutGlobalScope\(.*Owner" packages/<pkg>/src`
- Grep for non-standard tuple usage and confirm it is intentional and configured:
  - `rg -n -- "owner_type|owner_id|owner_type_column|owner_id_column" packages/<pkg>/src packages/<pkg>/config packages/<pkg>/database`

=== .ai/no-comments rules ===

# No-Comments Guidelines

## Policy

- Policy (~99% Comment Ban): Do not write narrating comments, section banners (`// ===`, `/* |---| */`), commented-out code, workaround sermons, or PR-feedback alibis (`// X said never do this`) while editing any PHP, JS, TS, or test file.

## Only Five Exceptions May Exist

1. Legal or license headers (`SPDX-License-Identifier`, copyright).
2. Verified non-obvious behavior forced by an external dependency, platform, vendor, database engine, or protocol we cannot reshape (e.g., UPU/USPS postal rules, PostgreSQL `jsonb`/savepoint/`FOR UPDATE` behavior, PHP integer-key coercion, CHIP/Stripe/J&T/Spatie/Filament/Livewire quirks). Must be true on a live path today.
3. Purely stylistic formatter ignores (`// prettier-ignore`, `// @formatter:off`). Never add correctness, type, or lint suppressions (`@phpstan-ignore*`, `phpcs:ignore`, `@psalm-suppress`, `eslint-disable`, `@ts-ignore`, `@ts-expect-error`).
4. Public API contract docblocks (`/** ... */` on contracts, public APIs, PHPStan generics/`@param`/`@return`/`@property`/`@method`, and non-banner option docs in `packages/*/config/*.php`).
5. Issue or RFC links explaining an unavoidable external constraint code cannot express.

## Editing Rules

- Our-Code Surprises Are Refactor Targets (`MUST KILL`): Never add a comment explaining why our own class, helper, or pipeline behaves surprisingly. Rename, extract, narrow the return type, or reshape the owning code so the behavior is obvious without prose.
- Encode Claimed Constraints Instead of Prose: Never write `IMPORTANT`, `DO NOT REMOVE`, `DO NOT CHANGE`, `for now`, `too risky`, or `talk to X before changing` comments. Encode the invariant using the cheapest mechanical enforcer instead: stricter PHP types, runtime assertions (`LogicException`), Pest unit/architecture tests, or CI lint rules.
- Pre-Commit Self-Check: Before finishing any edit or opening a PR, audit `git diff` for newly introduced `//`, `#`, or `/* */` comments and strip anything not strictly covered by the five exceptions above.

=== .ai/no-leftovers rules ===

# No-Leftovers Guidelines

## Repository Hygiene

- Remove superseded implementation, tests, configuration, bindings, documentation and references in the same change. Do not retain legacy fallbacks, aliases, disabled tests or dead helpers.
- Do not commit backup files, scratch files, local debugging probes, agent memory, execution ledgers, or completed session handoffs.
- Track verified outstanding work in GitHub Issues. Keep temporary audit artifacts outside the repository; retire existing historical reports after reconciling their remaining findings.
- Preserve durable architectural decisions and current usage guidance in the owning package's canonical documentation. Do not retain entire completed plans merely as historical context; Git history preserves them.
- Keep host-specific requirements and business materials outside the generic package monorepo.
- Maintain one authoritative source for each contract or rule. Generate tool-specific copies only when discovery requires them.
- Preserve legitimate fixtures, public extension points, reproducible data-validation tooling, and active configuration. Prove that a candidate is obsolete before removing it; lack of internal callers alone does not establish that a public API is dead.

## Before Opening a Pull Request

- Inspect the changed paths and search for references to removed files, symbols and keys across source, tests, docs and tooling.
- Verify that no newly introduced temporary artifact, stale documentation, or compatibility path remains.
- Reconcile unresolved findings before deleting their only record, and run the relevant repository checks.

=== .ai/packages rules ===

# Packages Guidelines

## Package Boundaries

- Packages must work standalone. Prefer `suggest` over hard `require` for optional integrations.
- When related packages are installed together, auto-enable integrations in service providers with `class_exists()` checks.

## Shared Foundations

- Always check `commerce-support` for existing primitives, traits, helpers, and contracts before building custom logic or requiring an external package directly.
- If a capability is useful across packages now or soon, implement it in `commerce-support` so behavior stays consistent and maintainable long term.
- When a capability may grow variants, prefer stable extension seams such as contracts, metadata, hooks, domain events, resolvers, and support classes. Put shared seams in `commerce-support` when multiple packages may benefit.
- Prefer tagged registrars or contributor interfaces for optional integrations instead of hard-coded service-provider branching.
- Keep foundation service providers lean. If they start enumerating downstream packages, split the registration into registrars or support classes.

## Reusable Orchestration

- Prefer Laravel Actions for reusable orchestration that spans transactions, side effects, normalization, or multiple entry points.
- When orchestration repeats across HTTP, jobs, listeners, commands, or UI entry points, extract a reusable Action, Service, or Use Case.
- Keep trivial single-step handlers inline when extraction adds no clarity.
- Reuse existing Actions before creating new ones.

## Money

- Treat money as integer minor units plus an explicit currency code.
- Use `commerce-support` money primitives before rolling your own: `MoneyNormalizer` for normalization, `FormatsMoney` or Akaunting `money(..., ..., false)` for display or value formatting, and package or domain `Money` objects where contracts already expect them.

=== .ai/phpstan rules ===

# PHPStan Guidelines

## Baseline

- Level 8.
- Analyse per package, for example `packages/<pkg>/src`, not repo-wide.

## Rules

- Do not add new `ignoreErrors` entries unless root-cause fixes are exhausted.

## Runtime Extensions

- Before removing a method that static analysis reports as undefined, verify runtime extension sources first.
- Check `macro()` / `hasMacro()` registrations, package mixins or traits, and framework or plugin extension points.
- If the method is runtime-provided, preserve behavior and fix analysis with a narrow, targeted change.

## Verification

- Example: `./vendor/bin/phpstan analyse packages/<pkg>/src --level=8`

=== .ai/spatie rules ===

# Spatie Guidelines

## Preferred Packages

- DTOs: `spatie/laravel-data`
- Logging: `activitylog` for business events, `auditing` for compliance
- Webhooks: `spatie/laravel-webhook-client` for the idempotent job pattern
- Media: `spatie/laravel-medialibrary`
- Settings: `spatie/laravel-settings`
- Tags: `spatie/laravel-tags`
- States: `spatie/laravel-model-states`

=== .ai/test rules ===

# Testing Guidelines

## Parallelism

- Every Pest or PHPUnit invocation must include `--parallel`.
- This applies to single files, directories, package sweeps, and final verification runs.
- If a command does not support `--parallel`, use the closest parallel-capable equivalent instead of omitting it.

## References

- [Overview](https://filamentphp.com/docs/5.x/testing/overview)
- [Resources](https://filamentphp.com/docs/5.x/testing/testing-resources)
- [Tables](https://filamentphp.com/docs/5.x/testing/testing-tables)
- [Schemas](https://filamentphp.com/docs/5.x/testing/testing-schemas)
- [Actions](https://filamentphp.com/docs/5.x/testing/testing-actions)
- [Notifications](https://filamentphp.com/docs/5.x/testing/testing-notifications)

## Execution

- Do not run everything. Run tests per package or scope.
- Single file: `./vendor/bin/pest --parallel path/to/Test.php`
- Directory: `./vendor/bin/pest --parallel path/to/dir`
- Full suite: `./vendor/bin/pest --parallel ...` only for final verification.

## Coverage

- Always include `--parallel` when using `--coverage`.
- Command: `./vendor/bin/pest --coverage --parallel`
- Targets: Core >=80%, Filament >=70%, Support >=80%.
- Always pipe output with `2>&1 | tee /tmp/out.txt`.

=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.6. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php vendor/bin/testbench route:list`). Use `php vendor/bin/testbench list` to discover available commands and `php vendor/bin/testbench [command] --help` to check parameters.
- Inspect routes with `php vendor/bin/testbench route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php vendor/bin/testbench config:show app.name`, `php vendor/bin/testbench config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php vendor/bin/testbench tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php vendor/bin/testbench tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php vendor/bin/testbench make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php vendor/bin/testbench list` and check their parameters with `php vendor/bin/testbench [command] --help`.
- If you're creating a generic PHP class, use `php vendor/bin/testbench make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

## Testing

- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php vendor/bin/testbench make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== laravel/v13 rules ===

# Laravel 13

- This project uses the streamlined Laravel 11+ structure: register middleware, exceptions, and routing in `bootstrap/app.php` and service providers in `bootstrap/providers.php`. There is no `app/Http/Kernel.php` or `app/Console/Kernel.php`, and commands in `app/Console/Commands/` auto-register.

## Database

- When modifying a column, the migration must include all of the attributes that were previously defined on the column. Otherwise, they will be dropped and lost.

- Laravel allows limiting eagerly loaded records natively, without external packages: `$query->latest()->limit(10);`.

### Models

- Casts can and likely should be set in a `casts()` method on a model rather than the `$casts` property. Follow existing conventions from other models.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php vendor/bin/testbench make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php vendor/bin/testbench test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== aiarmada/dune/core rules ===

<!-- dune:guidelines:start -->

# Dune

Agent-first: minimize architectural ambiguity. One canonical path per responsibility. Prefer native Laravel features and APIs over custom alternatives unless native Laravel hurts performance. Laravel owns runtime behavior; Dune provides development-time navigation and proven structural boundaries, not runtime interpretation.
Composer require alone does not publish agent context. Read `bootstrap-and-conversion.md`; use `vendor/bin/dune install --dry-run`, then install. Use `dune-development`; sync after Boost.
Run `vendor/bin/dune rules`, inventory, doctor, diagnose. Dev-only; confirmed violations and tool failures block; verify unknown evidence; no suppressions or legacy. `vendor/bin/dune ci` enforces PHPStan Level 8 (only `missingType.generics` ignored), tests and native boundaries; run consumer-owned quality and behavioral checks as applicable.
Use the `dune-development` no-comments review before handing off source changes.

<!-- dune:guidelines:end -->

=== spatie/guidelines-skills/core rules ===

# Project Coding Guidelines

- This codebase follows Spatie's coding guidelines.
- Always activate the `spatie-laravel-php` skill when writing, editing, reviewing, or formatting Laravel or PHP code.
- Always activate the `spatie-javascript` skill when writing, editing, reviewing, or formatting JavaScript or TypeScript code.
- Always activate the `spatie-version-control` skill when creating commits, branches, or managing Git operations.
- Always activate the `spatie-security` skill when configuring security, signing commits, reviewing authentication, or setting up servers and databases.

=== spatie/laravel-activitylog/core rules ===

## Activitylog

- `spatie/laravel-activitylog` logs model events and manual activities to a database table, with subjects, causers, tracked attribute changes, and custom properties.
- Always activate the `activitylog-development` skill when working with activity logging or any code that uses the `LogsActivity`, `CausesActivity`, or `HasActivity` traits, `LogOptions`, the `Activity` model, or the `activity()` helper.
- If the skill is unavailable, read `vendor/spatie/laravel-activitylog/resources/boost/skills/activitylog-development/SKILL.md` before making changes.

=== spatie/laravel-medialibrary/core rules ===

## Media Library

- `spatie/laravel-medialibrary` associates files with Eloquent models, with support for collections, conversions, and responsive images.
- Always activate the `medialibrary-development` skill when working with media uploads, conversions, collections, responsive images, or any code that uses the `HasMedia` interface or `InteractsWithMedia` trait.
</laravel-boost-guidelines>
