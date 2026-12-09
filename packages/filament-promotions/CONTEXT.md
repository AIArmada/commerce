---
title: Filament Promotions Context
package: filament-promotions
status: current
surface: filament
family: growth-and-incentives
keywords:
  - filament
  - promotions-ui
---

# Filament Promotions Context

## Snapshot
- Composer: `aiarmada/filament-promotions`
- Role: Filament admin for promotions + issue-vouchers actions.
- Triggers: filament, promotions-ui
- Search first: `src/Resources, src/Widgets, config, docs`
- Related: `promotions`, `filament-pricing`
- Paired: `promotions` (core domain owner)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../promotions/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Adapter only: no domain models/actions/calculations. Keep all business rules in `promotions`.
- Filament tenancy is not a security boundary; revalidate every submitted ID server-side (owner scope).
- If behavior or calculations change, move them to `promotions` and keep this package UI-only.
- Update `docs/*.md` in the same pass when public behavior or config changes.
- `CachedPromotionInsights` is an owner-scoped, short-TTL `OwnerCache` cache in front of the promotion analytics engine (which aggregates orders on every call); the engine remains the source of truth.

## Decide fast
- Use when: Promotion admin UI.
- Skip when: Discount math — see promotions; pricing UI — see filament-pricing.
- Owner/security: Filament adapter.

## Key surfaces
- Resources: `PromotionResource` (declared `final` — not subclassable)
- Relation managers: `PromotionResource/RelationManagers/IssuedVouchersRelationManager`
- Widgets: `Widgets/PromotionStatsWidget` (panel-level), `Widgets/TopPromotionsUsageChart` (`ListPromotions::getHeaderWidgets()`)
- Actions/Support: `Actions/IssuePromotionVouchersAction`, `Actions/IssuePromotionVouchersFromListAction`, `Support/CachedPromotionInsights`
- Config `filament-promotions.php` keys (navigation only): `navigation.group`, `resources.navigation_sort.promotions` — no `tables` or `features` key ships or is read

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
