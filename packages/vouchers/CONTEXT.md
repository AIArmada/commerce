---
title: Vouchers Context
package: vouchers
status: current
surface: domain
family: growth-and-incentives
keywords:
  - voucher
  - coupon
  - wallet
  - redemption
  - stacking
---

# Vouchers Context

## Snapshot
- Composer: `aiarmada/vouchers`
- Role: Voucher issuance, cart-condition redemption, wallets, stacking, usage tracking.
- Triggers: voucher, coupon, wallet, redemption, stacking
- Search first: `src/Models, src/Actions, src/Services, config, docs`
- Related: `filament-vouchers`, `cart`, `checkout`, `affiliates`
- Paired: `filament-vouchers` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-vouchers/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-vouchers`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Voucher read and redemption contracts
- A past-due voucher reads as Expired even before a persisted transition, consistent with redemption validation; Expired remains terminal in the state graph.
- Depletion checks update status after usage is recorded and do not increment usage. Redemption truth comes from voucher usage rows; `usages_count` is only a query optimization.
- Stacking compares exclusion groups for mutual exclusivity and uses stacking priority for ordering.

## Cart integration and compound discount contracts
- Voucher data money fields use integer minor units; percentage fields use integer basis points (10.50% = 1050). Affiliate upline integer fields must remain validated while commission shares remain decimal ratios.
- Compound percentage configuration uses cart condition DSL strings such as `-10%`; convert to signed basis points once and round the minor-unit result half up without converting money to floats.
- Voucher condition providers bridge applied vouchers to cart conditions and revalidate applicability at checkout. Provider priority is after shipping (50–99) and before tax (150–199).
- Bundle discounts require the configured products together. A bundle-specific discount applies to bundle items, while a cart-wide discount can be unlocked by a qualifying bundle. Example bundle configuration: `{"required_products":[{"sku":"LAPTOP-001","quantity":1},{"sku":"MOUSE-001","quantity":1},{"sku":"KEYBOARD-001","quantity":1}],"discount":"-20%","discount_applies_to":"bundle","allow_multiples":false,"bundle_name":"Work From Home Kit"}`.
- Voucher cart integration supports applying, removing and checking vouchers through the cart condition system and preserves the stacking policy.

## Decide fast
- Use when: Coupons, wallets, or stacking rules.
- Skip when: Auto discounts — see promotions.
- Owner/security: Owner-scoped (Voucher, Wallet; configurable).

## Key surfaces
- Models: Lifecycle owns `Features/Lifecycle/Models/{Voucher,VoucherUsage}`; Wallet owns `Features/Wallet/Models/VoucherWallet`.
- Actions/Services: `Actions/AddVoucherToWallet`, `Actions/ApplyVoucherToCart`, `Actions/CreateVoucher`, `Actions/ExpireVoucher`, `Actions/RecordVoucherUsage`, `Actions/RemoveVoucherFromCart`, `Actions/UpdateVoucher`, `Actions/ValidateVoucherCode`
- Config `vouchers.php`: `database`, `default_currency`, `code`, `stacking`, `validation`, `tracking`, `cache`, `owner`, `redemption`, `reservation`, `checkout`, `affiliates`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-cart-integration.md`, `06-voucher-wallet.md`, `07-multi-tenancy.md`, `08-manual-redemption.md`, `09-usage-tracking.md`, `10-api-reference.md`
