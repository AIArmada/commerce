---
title: Promotions Context
package: promotions
status: current
surface: domain
family: growth-and-incentives
keywords:
  - promotion
  - discount
  - campaign
  - targeting
---

# Promotions Context

## Snapshot
- Composer: `aiarmada/promotions`
- Role: Automatic and code-based discount campaigns with targeting evaluation.
- Triggers: promotion, discount, campaign, targeting
- Search first: `src/Models, src/Actions, src/Services, config, docs`
- Related: `filament-promotions`, `pricing`, `products`
- Paired: `filament-promotions` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-promotions/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Fixed logical tables: `promotions` and `promotionables`; all model and migration access follows the Laravel connection prefix.
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-promotions`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- `is_currently_active` is an Eloquent accessor for operator reporting: the enabled flag is on and the end date has not passed, ignoring redemption usage caps. Canonical activity evaluation still enforces caps.
- Percentage discounts use integer half-up rounding consistent with vouchers; both fixed and percentage discounts clamp to the line price.
- The promotion service evaluates automatic, best, code-based and stackable campaigns for the supplied context. Issued-voucher tracking detection is scoped to the request/job, not the worker process, so migrations are detected on subsequent scopes.

## Decide fast
- Use when: Discount campaigns.
- Skip when: Price lists — see pricing; coupons/wallets — see vouchers.
- Owner/security: Owner-aware (disabled by default).

## Key surfaces
- Models: `Promotion`
- Actions/Services: `Actions/CreatePromotion`, `Actions/DeactivatePromotion`, `Actions/IssueVouchersFromPromotion`, `Services/PromotionService`, `Support/PromotionPerformanceInsights`
- Config `promotions.php`: `defaults` (→ `currency`), `features` (→ `owner.enabled`, `owner.include_global`, `owner.auto_assign_on_create`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-promotion-service.md`, `06-targeting.md`, `07-multitenancy.md`
