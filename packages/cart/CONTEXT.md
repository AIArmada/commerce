---
title: Cart Context
package: cart
status: current
surface: domain
family: checkout-flow
keywords:
  - cart
  - basket
  - cart-items
  - conditions
  - abandonment
  - migration
---

# Cart Context

## Snapshot
- Composer: `aiarmada/cart`
- Role: Cart domain and persistence: items, conditions, metadata, snapshots, migration on login, owner-aware storage.
- Triggers: cart, basket, cart-items, conditions, abandonment, migration
- Search first: `src/Models, src/Services, src/Actions, config, docs`
- Related: `filament-cart`, `checkout`, `signals`, `vouchers`
- Paired: `filament-cart` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-cart/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Cart uses five canonical logical tables: `carts`, `conditions`, `cart_snapshots`, `cart_snapshot_items`, `cart_snapshot_conditions`. Physical prefixes belong to the Laravel database connection. Storage and cleanup do not accept arbitrary table names.
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-cart`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Storage and concurrency contracts
- Database storage reads item, condition and metadata content with the optimistic-locking revision in one query. A replacement must be checked against the exact state from which it was derived.
- Storage owns atomic metadata merges and fresh-value mutations. Database and in-memory storage allow at most five fresh-read merge attempts before surfacing a conflict. Clearing metadata is a blind identifier-keyed write; clearing all content is a single operation.
- Identifier swaps must refuse an existing destination without changing either cart; use `MigrateGuestCartToUserAction` for merges. Cart deletion/clearing also deletes its normalized representation.
- All cart queries must retain identifier, instance and owner constraints. With no owner, operations are scoped to global carts only. Row locks honor configuration. Storage payload nesting is limited to 32.
- A unique-key insert conflict inside an enclosing PostgreSQL transaction must roll back only its savepoint, keeping the outer transaction usable for diagnostics and retries. Conflict diagnostics report the expected and current stored revisions (zero for a missing row).
- Storage `flush()` is a destructive all-cart operation, subject to its environment guard.
- Empty-cart cleanup must remain guarded by the revision committed by the emptying mutation; a newer write by a listener or concurrent request must not be erased.
- A revision pairs the cart row UUID with its version, so a snapshot taken before a delete-and-recreate cannot overwrite the replacement row. `CartRevision::none()` expects no row: the write is a creation and conflicts when a row already exists for the identifier/instance pair.
- Empty-cart modes: Destroy deletes the cart row with items, conditions and metadata; Clear keeps the row and removes all content; Preserve keeps the row with conditions and metadata intact (voucher codes, affiliate tracking) and removes only items.
- Two storage instances participate in one atomic transfer only when their backing keys match.
- Cart events dispatched inside a database transaction are queued until commit (`DB::afterCommit`); listeners never observe rolled-back state. `MarkCartConverted` is idempotent and applies its transition with a version-checked atomic update, so concurrent checkouts cannot both win.

- Guest migration reads the source snapshot before the target and atomically writes the target before consuming the exact source revision. A competing source write or second consumer conflicts rather than silently destroying source updates. Each bounded retry recomputes both snapshots and the merge. Fluent merge-strategy selection returns a separate immutable action retaining the same storage and factory dependencies.

## Condition and input contracts
- Restore persisted dynamic conditions once for each cart instance and rules factory. Mark modifications dirty and evaluate only when totals require it. Clear the dirty flag before evaluation to prevent recursion; use `getConditionsFromStorage()` during evaluation instead of the public `getConditions()`.
- Built-in rules cover inventory availability, customer eligibility, time windows, cart value thresholds and product/category restrictions. Preserve the Octane boot-time preset snapshot and restore it at each request boundary.
- Fees are applied to the total after discounts and taxes.
- Condition fixed-value syntax: integer strings denote minor units (`+5` means 5); decimal strings denote major units with half-up rounding (`+5.00` means 500); percentages denote rates. The distinction is intentional. Rule-context normalization trims/coerces boolean strings, numeric strings, JSON documents and comma-separated lists; literal commas require arrays or JSON. Rule-context nesting is limited to 32.
- Cart quantity boundaries accept integers or validated integer numeric strings; floats, booleans, arrays and nonnumeric strings raise a domain exception. Cart price boundaries accept integer minor units or decimal major units with half-up rounding; comma or space thousands grouping denotes major units (`1,000` means 100000 minor units). Decimal-comma locales are not supported.
- Item-condition remainder allocation assigns remainder minor units to the earliest units; disjoint ranges partition the exact line subtotal using integer arithmetic only.
- Condition providers apply by ascending priority: shipping 50–99, vouchers/discounts 100–149, tax 150–199, fees 200+.
- Cart never depends on a catalog package. A buyable supplies its own identity, currency, quantity rules, stock and normalized shipping/tax attributes; an optional `BuyablePriceResolver` supplies the same pricing policy used by checkout.

## Checkout, owner partitioning and snapshot contracts
- Checkout subtotal is the exact sum of yielded lines including rounding remainders. Discount is the nonnegative net cart-level reduction; positive net adjustments surface on the tax term. Checkout tax combines that surcharge with attribute-declared line taxes. Attribute rates mirror gateway-facing line rates, half-up; a line whose tax condition is already baked into its price reports zero rate and contributes no additional tax. Checkout total is the condition-adjusted total plus attribute-declared line taxes.
- The ambient cart manager re-resolves storage at every public entry point and partitions mutable state by owner tuple; switching A to B and back must restore A's own state without leaking it to B. Managers created with `forOwner()` remain pinned. Rebinding the cart factory retains registered providers, handlers and event settings. Shared identifier resolution uses authenticated user ID before guest session ID; UUIDs remain byte-for-byte intact and a missing identifier fails rather than degrading. `forgetIdentifier()` restores automatic resolution; `Cart::setIdentifier()` creates a new instance.
- Domain mutations and guest migration recompute from fresh snapshots after revision conflicts, with at most three attempts each. Guest reads use global storage. Hydrate items and conditions from one coherent snapshot without additional live reads; use `getItemsFromStorage()` during dynamic evaluation to prevent recursion. Stored conditions can be read without synchronizing registered providers.
- Snapshot cleanup belongs to the dedicated synchronization manager, not database cascade deletes. The unified snapshot listener deletes the normalized snapshot only on CartDestroyed; CartCleared and all other lifecycle, item and condition events sync the mirrored state (CartCleared mirrors the existing empty cart). Snapshot sync jobs coalesce to at most one pending job per cart and re-resolve the cart fresh at execution, so a coalesced job never stale-overwrites a snapshot.
- On login attempt the pre-login guest session id is stashed in the guest's own session and consumed from that same session on login; it is never keyed by a remotely supplied login identifier, so one session cannot plant a migration into another account's login.
- Condition numeric floats denote major units converted to minor units; operator/percentage strings retain their syntax. Multipliers and divisors are numeric factors, not money. Percentage computation uses integer arithmetic through `PercentageRate`; rounding is configured. Rule presets retain boot-time defaults across Octane request boundaries.

## Line totals and lazy evaluation
- Collection subtotal and total are equivalent because collections apply only item-level conditions; the corresponding without-condition methods use raw base prices. Cart subtotal also includes subtotal-targeted conditions, while cart total includes all phases. Savings is the raw subtotal minus the adjusted total. Raw amounts are minor units for events, storage and rule evaluation; rule evaluation uses the without-condition total to avoid recursion. Cart count counts total quantity, whereas item count counts distinct lines.
- Gateway line prices include item conditions. Effective unit price rounds down; use `getRawSubtotal()` for exact line totals and `getRawSubtotalForQuantity()` for an exact allocated quantity slice. The money trait implements the gateway line-item contract. Snapshot decimal condition display uses configured cart rounding; integer strings are already minor units.
- `PercentageRate` uses signed integer basis points (scale 10000, 10.50% = 1050); decimal and percent float conversions are for display only. Supported percentage string forms include signed suffix percentages and prefix percent notation. Preserve configured half-up and half-even rounding.
- Lazy subtotal evaluates only through CART_SUBTOTAL, whereas total/full result evaluates all phases; both reuse memoized results and the canonical eager pipeline phase processors and scope resolvers. Invalidate on item or condition modification; intermediate phase results are available without unnecessary full computation.
- Guarded empty-cart destroy/clear emits CartDestroyed/CartCleared only if the committed revision still matches and removal/clear actually applied. Application-level cleanup remains responsible for cart deletion rather than database cascade.
- Serialized cart items exclude subtotal: it is a calculated value computed on the fly, never persisted.

## Decide fast
- Use when: Cart CRUD, totals/conditions, guest→user migration.
- Skip when: Checkout orchestration or order lifecycle — see checkout/orders.
- Owner/security: Owner-aware (Condition, HasCartOwner); migrate guest carts on login.

## Key surfaces
- Models: `CartItem`, `CartModel`, `Condition`, `Features/Snapshots/Models/CartSnapshot`, `Features/Snapshots/Models/CartSnapshotItem`, `Features/Snapshots/Models/CartSnapshotCondition`
- Actions/Services: `Features/GuestMigration/Actions/MigrateCartOnLoginAction`, `Features/GuestMigration/Actions/MigrateGuestCartToUserAction`, `Services/BuiltInRulesFactory`, `Services/CartConditionResolver`, `Services/CartFactory`, `Features/GuestMigration/Services/CartMergeStrategyRegistry`, `Features/GuestMigration/Services/CartMigrationService`, `Services/RulePresets`
- Config `cart.php`: `database`, `money`, `empty_cart_behavior`, `migration`, `events`, `dynamic_rules_factory`, `conditions`, `snapshots`, `owner`, `limits`, `performance`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-conditions.md`, `06-dynamic-conditions.md`, `07-events.md`, `08-storage.md`, `09-multi-tenancy.md`, `10-api-reference.md`
