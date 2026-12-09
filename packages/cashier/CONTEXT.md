---
title: Cashier Context
package: cashier
status: current
surface: billing-abstraction
family: payments-and-documents
keywords:
  - billing
  - subscription
  - invoice
  - stripe
  - multi-gateway
  - billable
---

# Cashier Context

## Snapshot
- Composer: `aiarmada/cashier`
- Role: Unified multi-gateway billing abstraction over Stripe (laravel/cashier) and CHIP-style providers.
- Triggers: billing, subscription, invoice, stripe, multi-gateway, billable
- Search first: `src/Actions, src/Drivers, src/Contracts, src/Checkout, config, docs`
- Related: `filament-cashier`, `cashier-chip`, `chip`
- Paired: `filament-cashier` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-cashier/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-cashier`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: One billing API across Stripe + CHIP.
- Skip when: CHIP-only recurring — see cashier-chip; direct gateway calls — see chip.
- Owner/security: No HasOwner models; `BillingOwnerScope` + `OwnerScopedQuery` enforce billable and subscription boundaries.

## Key surfaces
- Queries: `Queries/CustomerSubscriptionsQuery` supplies the customer portal; `Queries/OwnerSubscriptionsQuery`, `Queries/FindOwnerSubscription`, and `Queries/BillableOptionsQuery` own admin/owner-wide lookup and billable options; `Queries/BillingAnalyticsQuery` owns active counts and MRR.
- Support DTOs: `UnifiedInvoice`, `UnifiedSubscription`
- Actions/Services: `Actions/CancelSubscription`, `Actions/CreatePayment`, `Actions/CreateSubscription`, `Actions/ReplayWebhook`, `Actions/RefundPayment`, `Actions/SyncWebhook`, `Support/BillingOwnerScope`, `Support/CartIntegrationRegistrar`, `Support/CartManagerWithPayment`, `Support/GatewayDetector`
- Config `cashier.php`: `models`, `billable`, `default`, `currency`, `locale`, `gateways`, and cart metadata/integration switches

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-subscriptions.md`, `06-payments.md`, `07-multi-gateway.md`, `08-webhooks.md`

## Runtime contracts
- The unified Cashier gateway layer owns no subscription tables: Stripe and CHIP persist through their respective gateway packages (`subscriptions` and `chip_subscriptions`). Stripe migrations may be published or loaded conditionally when its package is installed.
- Cashier snapshots its boot-time billable model, subscription inactivity policies and currency formatter; Octane request receipt restores these defaults, forgets resolved drivers and clears the gateway facade instance. The gateway manager resolves configured drivers only when their required packages are available.
- Gateway native billable capability must be proved by provider-specific traits: CHIP `invoices()` expects an integer limit, whereas Stripe expects booleans and parameter arrays. Do not dispatch a same-named hook to the other provider; native subscription relations must return the correct provider model. Provider-native hooks are intentionally distinct from the unified `BillableContract` API. Gateway listings have a default bounded cap; amounts formatted by the base gateway are in minor currency units.
- Webhook handlers verify the raw request body before dispatch and process only the decoded verified payload. Stripe replay re-fetches the event from its API. Ownership-denied reads preserve the null/404-compatible return contract while emitting distinct security logs.
- CHIP purchases represent payments, checkout sessions and invoices; subscriptions are stored locally; recurring tokens represent payment methods. Payment-method setup uses a zero-amount purchase with `skip_capture`. The CHIP billing portal is self-hosted and accepts only relative or same-host absolute URLs.
- Optional Cart integration registers config-gated listeners for payment success/failure, preserves cart metadata, commits inventory and clears cart on success, releases inventory on failure and records affiliate conversions. Its `CartManagerWithPayment` decoration is guarded against repeat wrapping in Octane; it forwards other calls and exposes `checkout()` and `checkoutWithGateway()`.
- The unified `Billable` trait is used alongside (never instead of) the gateway-native traits (`Laravel\Cashier\Billable` for Stripe, CashierChip `Billable` for CHIP). Gateway identifiers live on `{gateway}_id` columns unless a native adapter exposes its own accessor.
- CHIP adapter limits mirror the provider: no draft status, direct PDF URLs or proration; 3DS is handled inside CHIP via the checkout redirect; amounts convert from CHIP major-unit decimals to minor units; subscriptions are managed locally (immediate cancel is the local cancelNow). Coupons and promotion codes delegate to the cashier-chip vouchers integration. CHIP checkout price strings are `name:amountInMinorUnits` — anything else must go through `product()` so a purchase never posts zero — while Stripe resolves a pre-configured `price_id` from item attributes and carries the billing interval on the price (the builder interval hook is a contract-required no-op).
- Payment and subscription events cross the queue boundary with scalar snapshots only; queued listeners must re-resolve the live gateway payment/subscription. `WebhookReceived`'s HTTP request is sync-only context and is never queued (listeners receive gateway name and payload; event type is read from provider payload keys — Stripe `type`, CHIP `event`). `StripePayment` resolves its latest charge once per instance and honors an already-expanded charge object.
- `SubscriptionPolicy::viewAny` controls only the list surface; owner-wide lists apply `view()` per row. `viewBillable` defaults to self-only — hosts letting billing administrators manage other billables must override it explicitly. Owner-wide subscription scans read newest-first with a bounded per-gateway scan before policy filtering, by design. `ActionGuard` validates gateway names from config deliberately, without depending on the container binding it guards, and `NativeMethodOrigin` proves which provider trait won an `insteadof` conflict by comparing the reflected method file with the provider trait file.
