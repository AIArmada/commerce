---
title: Cashier Chip Context
package: cashier-chip
status: current
surface: gateway-billing
family: payments-and-documents
keywords:
  - chip-billing
  - recurring
  - subscription
  - renewal
  - billable
  - webhook
---

# Cashier Chip Context

## Snapshot
- Composer: `aiarmada/cashier-chip`
- Role: Cashier-style recurring billing on CHIP with app-managed renewals, billables, invoices.
- Triggers: chip-billing, recurring, subscription, renewal, billable, webhook
- Search first: `src/Subscription, src/Billing, src/Actions, config, docs`
- Related: `filament-cashier-chip`, `cashier`, `chip`
- Paired: `filament-cashier-chip` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-cashier-chip/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-cashier-chip`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Recurring billing and owner contracts
- Boot-time Cashier defaults are snapshotted at boot and restored before each Octane request, so defaults never leak across requests.
- Billable customer models may carry no owner tuple. Ownership is proven in order: the model's own owner tuple (global-only rows under explicit global context), self-identity (same class and key as the owner), an owned CHIP customer link, then an owned subscription; anything else fails closed with no rows. A null owner is explicit global context (all rows on tuple-less models). Override via `cashier-chip.owner.customer_resolver`.
- CHIP has no native subscriptions, balances or proration: status sync recalculates from local state (active includes trial and grace period), balance accessors return a formatted zero / `0` for API compatibility, and proration must be handled at the application level.
- Subscription totals count unknown (`null`) item prices as zero for display/reporting only; money movement must check `hasUnknownPrices()` first and fail closed. Voucher-backed coupon percentages are stored in basis points (`1000` = 10.00%).
- Recurring cards are captured on preauthorization without a charge; CHIP exposes card digits as the trailing digits of `transaction_data.extra.masked_pan`. Stored payment-method metadata retains only minimal identifying fields because CHIP payloads are large and carry PII.
- Redirect/callback URLs handed to CHIP must be absolute http(s) URLs; `cashier-chip.redirects.allowed_hosts` further restricts hosts (empty list allows any host).
- Gateway access and payment-behavior settings are separate canonical traits: `InteractsWithChip` provides the CHIP client, `InteractsWithPaymentBehavior` controls subscription payment-failure handling. `FakeChipClient` is the canonical test-double data store; `FakeChipCollectService` is the typed drop-in service double wrapping it.

## Decide fast
- Use when: Subscriptions billed through CHIP.
- Skip when: Stripe billing — see cashier; one-off CHIP collect — see chip.
- Owner/security: Owner-scoped (Subscription, SubscriptionItem, StoredPaymentMethod, RenewalAttempt).

## Key surfaces
- Actions/Services: `Actions/CancelChipSubscription`, `Actions/ChargeChipCustomer`, `Actions/ClaimRenewalAttempt`, `Features/Subscriptions/Actions/CreateChipSubscription`, `Actions/RefundChipPayment`, `Actions/SyncChipPurchaseStatus`
- Config `cashier-chip.php`: `owner`, `billing`, `renewals` (fallback defaults), `currency`, `currency_locale`; tables are canonical `cashier_chip_*` literals (no database prefix config)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-customers.md`, `06-charges.md`, `07-checkout.md`, `08-payment-methods.md`, `09-subscriptions.md`, `10-webhooks.md`, `11-testing.md`, `12-api-reference.md`
