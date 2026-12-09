---
title: Shipping Context
package: shipping
status: current
surface: domain
family: checkout-flow
keywords:
  - shipping
  - shipment
  - carrier
  - zone
  - rate
  - label
  - return
---

# Shipping Context

## Snapshot
- Composer: `aiarmada/shipping`
- Role: Carrier-agnostic shipping: shipments, zones, rates, labels, tracking, returns (Manager+drivers).
- Triggers: shipping, shipment, carrier, zone, rate, label, return
- Search first: `src/Features/{Rates,Shipments,Returns,Reporting}, src/Contracts, src/Drivers, config, docs`
- Related: `filament-shipping`, `jnt`, `orders`, `cart`
- Paired: `filament-shipping` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-shipping/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-shipping`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: Shipping abstraction or custom drivers.
- Skip when: J&T execution — see jnt.
- Owner/security: Owner-scoped (Shipment, Zone, RMA).

## Key surfaces
- Models: `ReturnAuthorization`, `ReturnAuthorizationItem`, `Shipment`, `ShipmentEvent`, `ShipmentItem`, `ShipmentLabel`, `ShipmentOperation`, `ShippingRate`, `ShippingZone`
- Actions/Queries: `Features/Rates/Actions/{CalculateShippingRate,WriteRateConfiguration}`, `Features/Shipments/Actions/{CreateShipment,ShipShipment,CancelShipment,GenerateLabel,RecordTrackingEvent,ReconcileShipmentOperation,TrackingAggregator}`, `Features/Returns/Actions/{ApproveReturnAuthorization,RejectReturnAuthorization,PackageReturns}`
- Config `shipping.php`: `database` (→ `table_prefix`, `tables.*`), `defaults` (→ `currency`, `weight_unit`, `origin.*`), `features` (→ `owner.*`), `drivers` (→ `default`, `manual`, `flat_rate`, `zone`), `zone_resolution` (→ `strategy`), `rate_shopping` (→ `strategy`, `cache_ttl`, `fallback_to_manual`, `concurrency_timeout`, `circuit_failure_threshold`, `circuit_cooldown_seconds`, `carrier_priority`), `free_shipping` (→ `enabled`, `threshold`), `tracking` (→ `sync_interval`, `max_tracking_age`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-custom-drivers.md`, `06-multitenancy.md`

## Runtime contracts
- `ShippingManager` is container-scoped: driver instances are cached only within the application/request scope to avoid rebuilding drivers without leaking them across Octane requests. Its default-driver override is also request-scoped.
- The manual shipping driver supports merchants handling shipment execution outside the shipping system.
- Zone, return and shipment policies treat permission as necessary but not sufficient when owner mode is enabled: the owner boundary must also pass, preventing cross-tenant IDOR. View abilities also allow the tenant owner (customer self-service).
- Destinations are validated against addressing profiles before zone matching. Zone matching trusts raw address fields, so a destination missing its country-required postcode would silently skip postcode zones and fall through to a default zone at the wrong rate; validation surfaces this at the commit point. When `aiarmada/addressing` is not installed the destination is unchecked (soft integration).
- Free-shipping eligibility delegates to the policy registry; the default threshold-based policy is registered automatically and merchants can add custom policies.
- Zone resolution is cached for the request lifetime keyed by address + owner, and batch rate-limiter keys carry an owner segment so one tenant's bulk sync cannot consume another tenant's carrier budget. Rate-shopping cache clearing flushes by tag on taggable stores and otherwise rotates a shared scope generation across instances; circuit record methods are public for concurrent child processes but callers should prefer the rate methods.
- `OrderFulfillmentHandler` bridges the orders fulfillment contract to shipping; when the inventory package is installed it uses `FulfillmentLocationService` to pick the ship-from warehouse.

## Tracking mapper registration
- ShippingManager owns the single scoped carrier status-mapper registry. TrackingAggregator reads that registry only when the carrier event lacks a normalized status; explicit normalized status takes precedence, and unmapped events retain the InTransit fallback. Register custom status mappers through the existing ShippingManager API before syncing tracking.
