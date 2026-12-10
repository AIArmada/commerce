---
title: Inventory Context
package: inventory
status: current
surface: domain
family: catalog-and-identity
keywords:
  - stock
  - warehouse
  - allocation
  - fifo
  - replenishment
  - reservation
---

# Inventory Context

## Snapshot
- Composer: `aiarmada/inventory`
- Role: Multi-location stock: levels, movements, allocations, batches/serials, costing (FIFO/WA/standard), replenishment.
- Triggers: stock, warehouse, allocation, fifo, replenishment, reservation
- Search first: `src/Models, src/Actions, src/Services, config, docs`
- Related: `filament-inventory`, `cart`, `orders`, `shipping`
- Paired: `filament-inventory` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-inventory/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-inventory`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Reservation and hierarchy contracts
- Checkout reservation locks serialize concurrent reservations of the same reference. Nullable owner components cannot alone enforce global reference uniqueness; the distributed service lock remains the serializer even with the partial unique index as an additional database guard.
- Scoped capacity is domain-neutral, durable and concurrency-safe: every writer acquires the pool row lock; each reference transition is serialized using a distributed cache lock. No dates, media, ticketing or other domain interpretation belong in this service.
- Location hierarchy depth is capped at 100; deeper paths are treated as corrupt or cyclic. The updating hook records the previous path so the saved hook can rewrite descendants without recursion.
- Backorder fulfillment/cancellation may be partial, with locked transitions; serial and batch operations retain existing lifecycle, location and warranty semantics.
- Order bridges: on confirmed payment, deduction commits the checkout reservation group when one still holds stock (an expired reservation already released its units, so the caller falls back to direct deduction for orders without allocations). On cancellation, pending cart allocations are released and stock already shipped is restored with a return movement.
- Composite demand expands to component quantities multiplied by package count and merges per actual inventory model across the whole cart (standalone and component lines for one SKU never allocate twice); allocation and deduction happen exactly once per stock identity. Services without a product-type column must not be read through an undefined attribute under strict Eloquent.
- KPI definitions: turnover is COGS / average inventory value; days on hand is (average inventory / COGS) × days in period; fill rate is completely filled orders / total orders; stockout rate counts calendar days with shipment-driven depletion, not stockout duration; accuracy is correct counts / total counts. Cost layers are consumed only under the caller's write transaction and row lock, and `InventoryService::bootstrapAtDefault` creates a level only when none exists in the writable owner scope — it never replenishes.

- Inventory factories resolve the default polymorphic product type lazily from `inventory.models.product`, or the installed Products model, respecting the morph map. Standalone consumers without Products must configure a model or supply an explicit inventoryable type. Supply a real inventoryable ID when testing model relations or real inventory operations; factory-generated UUIDs are suitable only for isolated record tests.

## Model state contracts
- Trait initialization can run before `HasAttributes` merges `casts()`. `HasStates::initializeHasStates()` merges the model casts itself so the state caster resolves the morph alias instead of the raw state FQN.

## Decide fast
- Use when: Stock, allocation, costing, or replenishment.
- Skip when: Admin UI — see filament-inventory.
- Owner/security: Custom InventoryOwnerScope; key inventory.owner.

## Key surfaces
- Models: `InventoryAllocation`, `InventoryBackorder`, `InventoryBatch`, `InventoryCostLayer`, `InventoryDemandHistory`, `InventoryLevel`, `InventoryLocation`, `InventoryMovement`, `InventoryOperation`, `InventoryReorderSuggestion`, `InventoryReservation`, `InventorySerial`, `InventorySerialHistory`, `InventoryStandardCost`, `InventorySupplierLeadtime`, `InventoryValuationSnapshot` (all 16 are owner-scoped)
- Actions/Services: `Actions/AdjustInventory`, `Actions/AllocateStock`, `Actions/ApproveReorderSuggestion`, `Actions/CheckLowInventory`, `Actions/CommitStock`, `Actions/CreateBackorder`, `Actions/CreateBatch`, `Actions/CreateValuationSnapshot`
- Config `inventory.php`: `database` (→ `table_prefix`, `tables.*`), `defaults` (→ `currency`), `models` (→ `product`, `variant`), `default_reorder_point`, `allocation_strategy`, `allocation_ttl_minutes`, `allow_split_allocation`, `owner` (→ `enabled`, `include_global`, `auto_assign_on_create`), `cart` (→ `enabled`, `validate_on_add`, `auto_allocate_on_add`, `reserve_on_checkout`, `block_checkout_on_insufficient`, `allow_backorder`, `max_backorder_quantity`, `allocation_metadata_key`, `backorder_metadata_key`), `payment` (→ `auto_commit`, `events`), `orders` (→ `enabled`), `events` (→ `low_inventory`, `out_of_inventory`), `cleanup` (→ `keep_expired_for_minutes`)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: none — the five canonical docs cover this package
