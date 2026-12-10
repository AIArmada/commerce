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

## Additional compound and redemption contracts
- Percentage redemption recomputes the discount from the order subtotal if no allocated checkout amount was supplied, rather than recording zero. Reservations track checkout intent; locked redemption enforces usage limits and records committed usage. Wallet removal is only allowed for unredeemed entries.
- StackingPolicy is the canonical rule evaluator in priority order; use its canAdd, resolveConflict and getApplicationOrder operations rather than separate stacking logic.
- BOGO supports buy-two-get-one-free, buy-one-get-one-half-off and cheapest-item selection. Example: `{"buy":{"quantity":2,"product_matcher":{"type":"category","categories":["shirts"]}},"get":{"quantity":1,"discount":"100%","selection":"cheapest","product_matcher":{"type":"same_as_buy"}},"max_applications":3}`.
- Cashback credits after order completion rather than reducing the checkout total. Example: `{"rate":500,"rate_type":"percentage","max_cashback":5000,"min_order_value":10000,"credit_to":"wallet","credit_delay_hours":168,"requires_order_completion":true}`.
- Tiered vouchers apply different discount levels at cart value thresholds. Example: `{"tiers":[{"min_value":10000,"discount":"-5%","label":"Bronze"},{"min_value":20000,"discount":"-10%","label":"Silver"},{"min_value":50000,"discount":"-15%","label":"Gold"}],"calculation_base":"subtotal","apply_highest_only":true}`.

- Revocation and usage recording serialize on the same locked voucher row: revocation refuses an already-used voucher; a competing redemption after revocation sees the expired status and is rejected. Expiry remains idempotent for replay.

- Voucher liveness is active status within its wall-clock window and below the usage limit; the `live` scope composes that predicate on the query builder, counting usage rows in a correlated subquery. Only eligibility and remaining-use reads need the aggregate redemption count. Promotion relations resolve when the optional promotions package is installed. Conversion rate is redeemed applications divided by total applications (0–100, null when never applied); abandoned applications are applied minus redeemed, bounded at zero.
- A recipient assignment uses `metadata['assignee'] = ['type' => morph-class, 'id' => key]`; absence means unassigned, while a malformed present marker fails closed.
- Reservation release with no session ID clears only the effective owner's partition when owner scoping is enabled; supplying a session ID releases only that reservation.
- Voucher code lookups are cached owner-scoped without caching negative results. Eloquent writes invalidate the key through model events; integrations writing outside Eloquent must call `VoucherService::invalidate()` in the current owner scope after their write, or the cached lookup stays stale by contract.

## Database identity
- Voucher, VoucherUsage and VoucherWallet own the fixed logical tables `vouchers`, `voucher_usage` and `voucher_wallets`. All model and migration access follows the Laravel connection prefix. PostgreSQL GIN indexes use schema builder index algorithms; no package-level table remapping or raw physical identifier interpolation.

## Deletion atomicity
- Native Voucher deletion owns the same-model transaction around the actual Laravel parent lifecycle. DeleteVoucher owns the parent lock, owner/connection checks, exact row mutation, dependent cleanup and after-commit cache invalidation. Its native row operation requires a one-shot permit available only inside the model's protected deletion override; direct and bulk deletion cannot obtain it. Veto or failure rolls back the transaction, and dependent cleanup precedes the native deleted event.

## Decide fast
- Use when: Coupons, wallets, or stacking rules.
- Skip when: Auto discounts — see promotions.
- Owner/security: Owner-scoped (Voucher, Wallet; configurable).

## Key surfaces
- Models: Lifecycle owns `Features/Lifecycle/Models/{Voucher,VoucherUsage}`; Wallet owns `Features/Wallet/Models/VoucherWallet`.
- Actions/Services: `Actions/AddVoucherToWallet`, `Actions/ApplyVoucherToCart`, `Actions/CreateVoucher`, `Actions/ExpireVoucher`, `Actions/RecordVoucherUsage`, `Actions/RemoveVoucherFromCart`, `Actions/UpdateVoucher`, `Actions/ValidateVoucherCode`
- Config `vouchers.php`: `default_currency`, `code`, `stacking`, `validation`, `tracking`, `cache`, `owner`, `redemption`, `reservation`, `checkout`, `affiliates`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-cart-integration.md`, `06-voucher-wallet.md`, `07-multi-tenancy.md`, `08-manual-redemption.md`, `09-usage-tracking.md`, `10-api-reference.md`
