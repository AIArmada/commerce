---
title: Seating Installation
---

## Requirements

- PHP 8.6+
- Laravel 13.x
- `aiarmada/commerce-support`

## Installation

```bash
composer require aiarmada/seating
```

The package registers itself via `SeatingServiceProvider` and publishes its migrations and config automatically.

## Publishing

```bash
# Config
php artisan vendor:publish --tag=seating-config

# Migrations (auto-discovered, but can be published if needed)
php artisan vendor:publish --tag=seating-migrations
```

## Upgrading from the legacy layout

This release is a breaking Modular Dune reorganization. Legacy namespaces
directly under `AIArmada\Seating` are removed:

| What you used | Use now |
|---|---|
| `AIArmada\Seating\Models\SeatMap`, `SeatSection`, `Seat` | `AIArmada\Seating\Features\Maps\Models\*` |
| `AIArmada\Seating\Models\SeatHold`, `SeatAllocation` | `AIArmada\Seating\Features\Reservations\Models\*` |
| `AIArmada\Seating\Actions\*` | `AIArmada\Seating\Features\Maps\Actions\*` or `Features\Reservations\Actions\*` |
| `AIArmada\Seating\Enums\SeatingMode` | `AIArmada\Seating\Contracts\SeatingMode` |
| `AIArmada\Seating\Livewire\SeatMap` | `AIArmada\Seating\EntryPoints\Livewire\SeatMap` |
| `AIArmada\Seating\Console\Commands\ReleaseExpiredHoldsCommand` | `AIArmada\Seating\Features\Reservations\EntryPoints\Console\ReleaseExpiredHoldsCommand` |

Stored polymorphic values (`seat_maps.seatable_type`, `seat_holds.held_by_type`,
`seat_allocations.allocated_to_type`, and every `owner_type`) are not rewritten.
Audit them and register explicit morph-map keys or apply reviewed SQL updates,
following the same cutover rules documented in
`ticketing/docs/99-troubleshooting.md#legacy-namespaces-and-persisted-polymorphic-types`.
Drain queues before deploying because old serialized job and listener class
names no longer exist.

## Run Migrations

```bash
php artisan migrate
```
