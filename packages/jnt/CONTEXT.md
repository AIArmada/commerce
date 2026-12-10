---
title: Jnt Context
package: jnt
status: current
surface: gateway
family: checkout-flow
keywords:
  - jnt
  - jt-express
  - waybill
  - tracking
  - carrier
---

# Jnt Context

## Snapshot
- Composer: `aiarmada/jnt`
- Role: J&T Express MY carrier adapter: orders, waybills, tracking, webhooks on top of shipping.
- Triggers: jnt, jt-express, waybill, tracking, carrier
- Search first: `src/Features/{Orders,Tracking,Waybills,Notifications}, src/Data, src/Drivers, src/Support, config, docs`
- Related: `filament-jnt`, `shipping`, `checkout`
- Paired: `filament-jnt` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-jnt/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-jnt`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Carrier, webhook and money contracts
- J&T API limits are validation boundaries: order id (`txlogisticId`) max 50 chars, remark max 300 chars, dimensions 0.01–999.99 cm, weight 1–999,999 g (0.01–999.99 kg), phone numeric 10–15 digits, Malaysian postcode exactly 5 digits. Monetary values range MYR 0.01–999,999.99, represented as 1–99,999,999 integer sen. `JntShippingCalculator` is the single cart integration path; monetary values remain integer minor units from configuration through the generated quote.
- J&T provides no address-validation API; the shipping driver does not offer address validation.
- J&T API results are success (1) or client errors (0, `145003xxx`, `999xxx`); there are no explicit server error codes, so server-error checks always return false. Error categories are authentication, validation, data and business logic.
- Webhooks: only `bizContent` is signed by J&T — discard all unsigned fields before processing. The signature is `base64(md5(content + private key))` (MD5 then Base64, via an overridden signature computation); verify before processing. Webhook and API-sync ingestion hash the same stable tracking-event identity tuple, so either path dedupes rows written by the other through the `event_hash` unique index. Tracking webhooks dispatch the canonical typed event for both known and unknown orders.
- The webhook test command is a CLI-only diagnostic posting a signed sample payload to an operator-supplied URL; never expose it over HTTP — signed payloads stay inside trusted environments.
- Spatie webhook config resolves by route name: keep `jnt.webhooks.status` as the route name. Spatie's shipped default config (`process_webhook_job = ''`) hard-fails at boot, so invalid entries are filtered defensively. Credential-bearing services resolve fresh on every `make()` so Octane workers and per-owner credential switching never reuse stale config.
- Owner tuples inherited from a parent order are assigned inside `creating` listeners, after `HasOwner` validates preset keys; `InheritedOwnerGuard` re-verifies inherited tuples against the ambient owner context so a child cannot silently persist into another owner's scope when auto-assign is disabled.
- `JntStatusMapper` implements both the shipping `StatusMapperInterface` and the carrier strategy seam for carrier-agnostic status normalization. Shipment notifications use a named mail recipient class (not an anonymous one) so queued notifications can serialize their notifiable.

## Decide fast
- Use when: J&T shipping execution.
- Skip when: Carrier-agnostic abstraction — see shipping.
- Owner/security: Owner-scoped (all 5 models).

## Key surfaces
- Models: `JntOrder`, `JntOrderItem`, `JntOrderParcel`, `JntTrackingEvent` (webhook log rows live in the shared `webhook_calls` table owned by commerce-support)
- Actions/Services: `Features/Orders/Actions/{CreateOrder,CancelStoredJntOrder,SyncOrderTracking}`, `Features/Tracking/Actions/{TrackParcel,ProcessTrackingWebhook,StoreJntWebhookLog,JntTrackingService}`, `Features/Tracking/Support/{JntStatusMapper,WebhookService}`, `Features/Waybills/Actions/{PrintWaybill,IssuePrintableWaybill}`, `Services/JntExpressService`
- Config `jnt.php`: `environment`, `api_account`, `owner`, `tracking`, `notifications`, `batch`, `shipping`, `http`, `webhooks`, `logging`
- Database identity: models own fixed logical tables `jnt_orders`, `jnt_order_items`, `jnt_order_parcels`, `jnt_tracking_events`; J&T webhook log rows (`jnt.webhooks.status`) are written/read through the Commerce Support Webhooks Api over the shared `webhook_calls` table. Physical prefixes come from the Laravel connection.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-tracking.md`, `06-webhooks.md`, `07-batch-operations.md`, `08-events.md`, `09-multitenancy.md`, `10-api-reference.md`, `11-testing-credentials.md`
