---
title: Filament Cart Context
package: filament-cart
status: current
surface: filament
family: checkout-flow
keywords:
  - filament
  - cart-admin
  - abandonment
  - monitoring
---

# Filament Cart Context

## Snapshot
- Composer: `aiarmada/filament-cart`
- Role: Filament v5 admin adapter for cart snapshots, conditions, live monitoring, and abandonment operations.
- Triggers: filament, cart-admin, abandonment, monitoring
- Search first: `src/Resources, src/Pages, src/Widgets, config, docs`
- Related: `cart`, `signals`, `filament-signals`
- Paired: `cart` (core domain owner)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../cart/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Adapter only: no domain models/actions/calculations. Keep all business rules in `cart`.
- Filament tenancy is not a security boundary; revalidate every submitted ID server-side (owner scope).
- If behavior or calculations change, move them to `cart` and keep this package UI-only.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Cart condition UI factories compose native Filament actions, keep the distinct cart/item/custom/clear action names and owner-scoped search behavior, and resolve domain actions and rule factories at callback evaluation. Item choices exclude dynamic rules; all writes still go through owning Cart domain actions.

## Decide fast
- Use when: Cart admin/monitoring UI.
- Skip when: Cart math — see cart.
- Owner/security: Read-model with owner trait (mirrors core).

## Key surfaces
- Models: none; resources consume `AIArmada\\Cart\\Features\\Snapshots\\Models\\CartSnapshot`, `CartSnapshotItem`, and `CartSnapshotCondition`
- Actions/Services: `Actions/ApplyConditionAction`, `Actions/RemoveConditionAction`, `Actions/BuildCartExport`, `EntryPoints/Http/DownloadCart`
- Resources: `CartResource`, `CartItemResource`, `ConditionResource`
- Relation managers: `CartResource/RelationManagers/{ItemsRelationManager,ConditionsRelationManager}` — snapshot conditions are shown here, not as a separate resource
- Pages: `Pages/CartDashboard`, `Pages/LiveDashboardPage`
- Widgets: `Widgets/CartStatsWidget`, `Widgets/AbandonedCartsWidget`, `Widgets/RecentActivityWidget`
- Config `filament-cart.php` keys: `navigation.group`, `navigation.sort`, `resources.navigation_sort.{carts,cart_items,conditions}`, `pages.navigation_sort.{dashboard,live_dashboard}`, `polling_interval`, `features.{dashboard,monitoring,monitoring_permission}`, `widgets.{stats_overview,abandoned_carts}`, `notifications.abandoned_cart.*`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-synchronization.md`, `06-widgets.md`, `07-analytics.md`, `08-recovery.md`, `09-monitoring.md`, `10-multitenancy.md`
