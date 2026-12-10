---
title: Seating Usage
---

## Creating a Seat Map

```php
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Enums\SeatStatus;

$map = SeatMap::query()->create([
    'name' => 'Main Hall',
    'slug' => 'main-hall',
    'version' => 1,
]);

$section = SeatSection::query()->create([
    'seat_map_id' => $map->id,
    'code' => 'A',
    'name' => 'Orchestra',
    'sort_order' => 1,
    'capacity' => 120, // required: the column is NOT NULL with no default
]);

Seat::query()->create([
    'seat_section_id' => $section->id,
    'row_label' => 'A',
    'row_number' => 1,
    'column_number' => 1,
    'seat_label' => '1',
    'status' => SeatStatus::Available,
    'category' => 'standard',
]);
```

## Allocating Seats

```php
use AIArmada\Seating\Contracts\SeatAllocatorInterface;
use AIArmada\Seating\Contracts\SeatingMode;

$results = app(SeatAllocatorInterface::class)->allocate(
    mapId: $map->id,
    quantity: 2,
    mode: SeatingMode::Assigned,
    heldByType: 'cart',
    heldById: $cartId,
    reference: 'checkout-' . $checkoutId,
    categoryPreferences: ['vip'],
);
```

Each result is an `AllocationResult` DTO with `seatId`, `sectionCode`, `rowLabel`, `seatLabel`, and `category`.

`DefaultSeatAllocator` delegates to `ReservationsWriteApi::allocateHolds()`, which uses `EnsureSeatHoldAction`. The action excludes blocked seats, active allocations and unconverted unexpired holds, locks candidates in deterministic seat order, rechecks availability, and batch-inserts the holds. Shortfalls roll back without partial holds. `None` and `GeneralAdmission` return an empty list. The Livewire picker reads through `MapsApi` and `ReservationsApi`, and layout caching is owner-scoped inside the Maps feature.

## Livewire Component

```blade
<livewire:seating.seat-map :seatMapId="$seatMapId" :selectable="true" :showLegend="true" />
```

### Events

- `seat-picked` — dispatched when a seat is selected
- `seat-deselected` — dispatched when a seat is deselected
- `selection-cleared` — dispatched when all selections are cleared

### Properties

| Property      | Type    | Default | Description                              |
|---------------|---------|---------|------------------------------------------|
| `seatMapId`   | string  | null    | The seat map UUID                         |
| `selectable`  | bool    | true    | Allow seat selection                      |
| `showLegend`  | bool    | true    | Show the status legend                    |
| `category`    | string  | null    | Filter seats by category                  |
| `picked`      | array   | []      | Currently selected seat IDs (livewire)    |

## Console Command

```bash
php artisan seating:release-expired-holds
```

Options:

- `--chunk=500` — chunk size for batch deletion

## Seat status lifecycle

`seats.status` is a `string` column holding `SeatStatus` values, cast to the `SeatStatus` enum on the model (`'status' => SeatStatus::class`, default `Available`). Query via the retained `available()` scope rather than raw strings:

```php
use AIArmada\Seating\Enums\SeatStatus;
use AIArmada\Seating\Features\Maps\Models\Seat;

$open = Seat::query()->available()->get();
$seat->status === SeatStatus::Available;
```

## Custom Allocator

Implement `SeatAllocatorInterface` and bind it in the container:

```php
use AIArmada\Seating\Contracts\SeatAllocatorInterface;

app()->bind(SeatAllocatorInterface::class, MyCustomAllocator::class);
```
