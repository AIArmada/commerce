---
title: Checkout Context
package: checkout
status: current
surface: orchestrator
family: checkout-flow
keywords:
  - checkout
  - session
  - steps
  - payment-resolver
  - orchestration
---

# Checkout Context

## Snapshot
- Composer: `aiarmada/checkout`
- Role: Checkout orchestration: session → validate → price/tax → pay → create order → reserve stock → complete.
- Triggers: checkout, session, steps, payment-resolver, orchestration
- Search first: `src/Actions, src/Persistence, src/Runtime, src/Drivers, src/Services, config, docs`
- Related: `cart`, `orders`, `shipping`, `chip`, `cashier`, `docs`

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. related package contexts when the change crosses boundaries
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- Update `docs/*.md` in the same pass when public behavior or config changes.
- Payment callbacks and webhooks are gateway-specific routes; do not infer a gateway from request headers or payload shape.
- Checkout payment references are namespaced as `chk_<session-uuid>` and always carry the selected gateway.
- Stripe webhook verification uses checkout's own `checkout.webhooks.stripe.secret`; missing production configuration fails closed.
- Global offer-product writes require an explicit global `OwnerContext`.

## Payment attempt and checkout safety contracts
- Reject nonexistent or cross-owner customer IDs before saved addresses can enter a checkout session; hosts must also authorize cart ownership against the authenticated actor. Pre-payment steps run in one transaction, payment gateway I/O outside transactions, and post-payment/finalization in a second transaction after locking and re-reading the session.
- PaymentAttemptManager serializes claims, outcome recording, callbacks and cancellation under the session row lock. The payment_attempts generation and separate monotonic execution revision prevent stale sessions reopening, duplicate charges or late results replacing winners. Durable unknown/uncertain, known nonterminal and definitive failure outcomes drive every recovery decision.
- Freeze gateway, concrete provider, amount, currency, reference, idempotency key, payment method and complete request snapshot once per generation. Resolve the provider before persistence. Re-read frozen identity for adoption, callbacks, status queries, compensation and orphan handling; mutable selections only apply before a claim or when claiming a replacement. reconcilableGateway is a read-only hint; claim is authoritative. Provider fallback pairs the latest recorded provider with its payment when no frozen provider was captured.
- Classify recovery and callback ownership while holding the session lock. Before create response is recorded, trusted provider generation metadata must establish callback ownership; a null or retained previous payment ID is not proof. Ignore prior generation payment IDs. Verified callback success records the generation outcome without transitioning lifecycle; verification and finalization settle status separately. Definitive failure recorded under lock permits explicit retry with a new generation.
- Pending submitted refunds/voids must settle before fulfillment or replacement charge. A failure operation captures generation, payment identity and compensatable resources under row lock; gateway I/O follows outside the lock. Recheck the token against the fresh locked row before and after compensation. A replacement claim clears the token, converting stale operations into observers. Superseded compensation results belong only to attempt-scoped evidence, never the active compensation log or step map. Complete failure lifecycle only while ownership still holds.
- Failure origin captures claimed generation or observes the current generation for non-payment steps; an outdated claimed origin retains its original generation with zero revision, failing closed. Record gateway results only for the current execution revision; a callback, recovery or newer result may already own the outcome. Step start ownership check and beginStep share a row lock. Returned step maps and failures write only when the exact observed generation/revision or captured failure origin remains authorized. Copy committed maps into the caller for compensation bookkeeping if the pre-payment transaction rolls back; do not refresh away the in-memory map when checking callback completion.
- Completed/redirected sessions belong to the winner; status alone cannot authorize compensation on a claimed attempt. A later generation, definitive failure recorded by another flow or terminal state means ownership is lost. Observers replay completed payment/redirect, report reconciliation for uncertain or unrecorded outcomes, report known in-flight processing, or stay quiet. A losing flow must not reopen, compensate the winning payment or notify; only void a proven orphan of its own execution. Skip voiding a charge matching the winning payment or when an unknown winner is in flight. Keep orphan void tied to the losing processor/provider.
- Unwrap attempt-fenced errors at the public checkout boundary to preserve original exception semantics. Persist unverifiable payment evidence and structured logging without status transition or failure event; retain retryability. Re-lock and refresh the row to avoid lost updates of JSON state.
- Cashier requires a Billable customer; resolve the selected provider or current default and freeze it into the attempt identity. Stripe webhook event IDs are not payment IDs: prefer data.object.id and fall back to top-level IDs only for non-Stripe shapes. Compensation deduplicates completed refunds/voids by exact payment ID; replacement charges must remain independently compensatable.
- Voucher commitments are redeemed only after checkout has created its order. Discount evaluation runs before order creation and must not consume vouchers: consuming from a discount provider commit would attach usage to the checkout-session id or consume before payment can succeed.
- Composite carts are revalidated immediately before payment against the frozen composition; drift in live cart contents, catalog composition or computed price stops checkout for shopper review instead of charging an unseen total.
- CHIP purchases persist the attempt generation and gateway in purchase metadata (echoed on webhooks) so callbacks arriving before the create response bind to the owning attempt. The frozen claim idempotency key takes precedence; the fallback key is the bare session key on the first attempt and `:attempt:N` on retries, so CHIP creates a fresh purchase instead of returning a stale-amount original.
- Defense in depth: the pricing step rejects associated models whose owner tuple is inconsistent with the checkout session whether or not owner mode is enabled, blocking crafted `associated_model` payloads from resolving cross-tenant records.
- The session process guard is a container-scoped binding, never static mutable state, so in-flight tracking cannot leak across Octane requests. `CheckoutSessionStore::syncFromLocked` clears cached casts before `syncOriginal()`, otherwise Eloquent merges the caller's stale state back over the locked row.

## Decide fast
- Use when: End-to-end purchase flow across cart/pricing/shipping/payments/orders.
- Skip when: Single-domain rules — edit the owning package, not checkout.
- Owner/security: Sessions are owner-aware; re-enter owner context in webhooks.

## Key surfaces
- Models: `CheckoutSession` (runtime persistence model)
- Persistence: `CheckoutSessionStore` owns computed session writes; extension steps use `setStepData` on that store.
- Contracts and Data: immutable value types, pure compensation and inventory ports; framework-bound extension interfaces live in `Runtime/`.
- Drivers: payment, tax, shipping, inventory and discount integrations. Entry points: HTTP, webhook, queue and listener handlers.
- Actions/Services: `Actions/BuildCheckoutSessionViewData`, `Actions/CheckoutFinalizer`, `Actions/EnsureCheckoutOfferProduct`, `Actions/HandleCheckoutPaymentCallback`, `Actions/ProcessCheckoutPaymentNotification`, `Actions/ValidatePromoCodeAction`, `Services/CheckoutService`, `Services/CheckoutStepRegistry`
- Config `checkout.php`: `database`, `defaults`, `models`, `transformers`, `steps`, `create_order`, `owner`, `checkout_actor`, `integrations`, `payment`, `routes`, `redirects`, `response_mode`, `views`, `webhooks`, `documents`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-checkout-steps.md`, `06-payment-gateways.md`, `07-payment-flow.md`, `08-integrations.md`
