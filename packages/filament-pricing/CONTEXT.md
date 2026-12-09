---
title: Filament Pricing Context
package: filament-pricing
status: current
surface: filament
family: catalog-and-identity
keywords:
  - filament
  - pricing-ui
  - simulator
---

# Filament Pricing Context

## Snapshot
- Composer: `aiarmada/filament-pricing`
- Role: Filament pricing admin: price lists, simulator, settings pages.
- Triggers: filament, pricing-ui, simulator
- Search first: `src/Resources, src/Pages, src/Widgets, config, docs`
- Related: `pricing`, `promotions`, `filament-promotions`
- Paired: `pricing` (core domain owner)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../pricing/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Adapter only: no domain models/actions/calculations. Keep all business rules in `pricing`.
- Filament tenancy is not a security boundary; revalidate every submitted ID server-side (owner scope).
- If behavior or calculations change, move them to `pricing` and keep this package UI-only.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: Pricing admin/simulator UI.
- Skip when: Price resolution — see pricing.
- Owner/security: Owner-aware simulator + relation managers.

## Key surfaces
- Resources: `PriceListResource`
- Pages: `Pages/ManagePricingSettings`, `Pages/PriceSimulator`
- Widgets: `Widgets/PricingStatsWidget`
- Relation managers: `PricesRelationManager`, `TiersRelationManager`
- Policies: `PriceListPolicy`, `PricePolicy`, `PriceTierPolicy`
- Config `filament-pricing.php` keys: `navigation.group`, `navigation.settings_group`, `authorization.settings_ability`, `resources.navigation_sort.price_lists`, `pages.navigation_sort.{settings,price_simulator}`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-resources.md`, `06-pages-widgets.md`, `07-multitenancy.md`

## Server-side UI boundaries
- Price simulation validates input on the server even when the Livewire form is bypassed. Invalid input produces no result and never reaches the calculator.
- Catalog morph references (priceable and tierable type/id pairs) submitted by relation managers require an allowed type and an owner-scoped existing target; revalidate on submission.
- Pricing settings are a single global Spatie settings row, shared by all tenants. The configured global ability is required both when opening and saving the settings page.
