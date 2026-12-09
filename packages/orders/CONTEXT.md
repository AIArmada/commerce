---
title: Orders Context
package: orders
status: current
surface: domain
family: checkout-flow
keywords:
  - order
  - refund
  - payment
  - invoice
  - state-machine
---

# Orders Context

## Snapshot
- Composer: `aiarmada/orders`
- Role: Order records, payments/refunds, notes, invoices, 12-state machine.
- Triggers: order, refund, payment, invoice, state-machine
- Search first: `src/Models, src/Actions, src/States, config, docs`
- Related: `filament-orders`, `checkout`, `shipping`, `docs`
- Paired: `filament-orders` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-orders/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-orders`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Lifecycle and refund contracts
- All six Orders tables have fixed logical names; deployment-wide physical prefixes use Laravel's database connection prefix, not package-level table overrides.
- Domain transition actions are immutable and invoked through their handle methods or the owning public contracts. The Spatie state graph supplies native state changes inside those actions, not a second custom transition implementation. Replaying the same payment action must retain the original caller model identity and the existing payment identity.
- Every refund path preserves parent order → refund → payment lock order. held_at is a toggle timestamp, cleared when a hold is released.
- Order deletion and owned-record cleanup are atomic. Paid or final orders must be cancelled/refunded rather than deleted; forced deletion is reserved for explicit retention or administrative work.
- Stage outbox rows in the caller transaction. Terminal suppression of unrelayed rows commits atomically with cancellation or full refund. Already-claimed worker rows revalidate terminal order state before dispatch and remain fenced by the claim token.
- Outbox relay delivery is at-least-once: the relay re-dispatches rows the live after-commit path never marked relayed (crash between commit and dispatch), so consumers must be idempotent. The sweep requeues rows stuck in relaying, purges relayed history past retention and reports dead rows for operator review; it never repairs or invents rows. Relay and sweep run cross-tenant and re-scope per row through one shared entry point.
- Refund capacity is bounded on both dimensions of received money: by the order's remaining refundable amount (paid minus settled minus pending) and, per allocation, by the referenced payment's own remaining amount. Large refunds split FIFO across the payments that actually received money, saturating at the order bound rather than overflowing an integer sum. Completing a pending refund only settles its existing reservation; allocation happens at registration.
- Partial payments are accepted: the order stays awaiting payment until accepted completed payments cover the order total, and only the settling payment transitions the order, stamps `paid_at` and stages fulfillment.
- `OrderFulfillmentRequired` is emitted by both the paid (`PaymentConfirmed`) and free (`FreeOrderConfirmed`) paths and carries no payment claim; invoice creation and payment-confirmation emails stay on `OrderPaid`.

## Decide fast
- Use when: Order lifecycle or money movement on orders.
- Skip when: Checkout orchestration — see checkout; admin UI — see filament-orders.
- Owner/security: Owner-scoped (all 6 models).

## Key surfaces
- Payments feature: `Features/Payments` owns payment and refund workflows, including settlement transitions.
- Outbox feature: `Features/Outbox` owns `order_outbox_messages`; lifecycle callers use `Contracts/OrderOutboxWriter`.
- Models: `Order`, `OrderItem`, `OrderNote`, `OrderPayment`, `OrderRefund`
- Actions/Services: `Features/Lifecycle/Actions/OrderCanceled`, `Features/Lifecycle/Actions/OrderCompleted`, `Support/AssertsOrderOwnerBoundary`, `Features/Documents/Actions/Concerns/BuildsOrderDocs`, `Actions/Concerns/BuildsOrderPdf`, `Features/Lifecycle/Actions/CreateOrder`, `Features/Lifecycle/Actions/CreateOrderFromCart`, `Features/Documents/Actions/CreateOrderInvoiceDoc`
- Config `orders.php`: `database`, `currency`, `company`, `owner`, `address_snapshots`, `order_number`, `invoice`, `integrations`, `audit`, `notifications`, `outbox`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-state-machine.md`, `06-api-reference.md`
