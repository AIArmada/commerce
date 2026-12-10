---
title: Pricing Context
package: pricing
status: current
surface: domain
family: catalog-and-identity
keywords:
  - price
  - price-list
  - tier
  - resolution
---

# Pricing Context

## Snapshot
- Composer: `aiarmada/pricing`
- Role: Price lists, tiers, priority price-resolution engine.
- Triggers: price, price-list, tier, resolution
- Search first: `src/Models, src/Actions, src/Services, config, docs`
- Related: `filament-pricing`, `products`, `promotions`, `customers`
- Paired: `filament-pricing` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-pricing/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-pricing`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Price list activation/deactivation keeps `is_active` and `deactivated_at` synchronized; cart buyable quotes use the canonical pricing calculator. Tier descriptions display quantity ranges and discount descriptions.
- `PricingSettings`: ISO 4217 default currency, display decimal places/tax inclusion, rounding (`up`, `down`, `half_up`, `half_down`), minimum/maximum order values in minor units, and promotional/tier/customer-group feature switches. Amount formatting accepts minor units.
- `PromotionalPricingSettings`: flash sale enablement and default duration in hours, maximum discount percentage, promotion stacking and maximum count, original-price display and countdown display.

## Decide fast
- Use when: Price resolution or list/tier management.
- Skip when: Discount campaigns — see promotions; vouchers — see vouchers.
- Owner/security: Owner-scoped (all 3; pricing.owner).

## Key surfaces
- Models: `Price`, `PriceList`, `PriceTier`
- Actions/Services: `Actions/ApplyPromotionalAdjustment`, `Services/PriceCalculator`, `Support/CustomerPriceResolver`, `Support/PromotionalPriceResolver`, `Support/SegmentPriceResolver`, `Support/TierResolver`
- Config `pricing.php`: `defaults` (→ `currency`), `features` (→ `promotional.enabled`, `owner.enabled`, `owner.include_global`, `owner.auto_assign_on_create`); table names are canonical literals (`prices`, `price_lists`, `price_tiers`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-models.md`, `06-multitenancy.md`, `07-contracts-dtos.md`
