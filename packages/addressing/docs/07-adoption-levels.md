---
title: Adoption Levels
---

# Adoption Levels

## Purpose

This document defines exact adoption levels for packages using `aiarmada/addressing`.

Choose the level according to the address's ownership and lifetime.

## Level 0: No adoption

Use when the package does not handle address-like data.

Examples:

- packages that only handle UI theme
- packages that only handle unrelated content
- packages where `country` means localization and not address

Do not add `aiarmada/addressing` dependency.

## Level 1: AddressData only

Use when a package needs a normalized address value but does not need shared storage.

Typical uses:

- provider payload mapping
- tax context normalization
- gateway adapter input
- normalizing provider inputs into one shape

Example:

```php
use AIArmada\Addressing\Data\AddressData;

$address = AddressData::from([
    'street_address' => $client->street_address,
    'city' => $client->city,
    'state' => $client->state,
    'zip_code' => $client->zip_code,
    'countryCode' => $client->country_code,
]);
```

No migration required.

## Level 2: AddressData plus mapper/contracts

Use when a package talks to external providers or package-level interfaces.

Typical uses:

- JNT payload mapper
- Chip payload mapper
- cashier gateway billing payload
- commerce-support billing/shipping contracts

Example:

```php
use AIArmada\Addressing\Data\AddressData;

final class JntAddressMapper
{
    /**
     * @return array{address: string|null, city: string|null, state: string|null, postCode: string|null, countryCode: string|null}
     */
    public function toPayload(AddressData $address): array
    {
        return [
            'address' => $address->line1,
            'city' => $address->city,
            'state' => $address->state,
            'postCode' => $address->postcode,
            'countryCode' => $address->countryCode,
        ];
    }
}
```

No storage migration required.

## Level 3: AddressData JSON cast or snapshot

Use when the package stores historical or transaction-bound address data.

Typical uses:

- shipment origin/destination address JSON
- event published location snapshot
- order billing/shipping address snapshot
- gateway transaction address payload

Example JSON cast:

```php
use AIArmada\Addressing\Casts\AddressDataCast;
use Illuminate\Database\Eloquent\Model;

final class Shipment extends Model
{
    protected function casts(): array
    {
        return [
            'origin_address' => AddressDataCast::class,
            'destination_address' => AddressDataCast::class,
        ];
    }
}
```

Storage may remain package-local.

## Level 4: Address model and HasAddresses

Use when the package owns reusable, editable addresses.

Typical uses:

- customer saved address
- institution address
- masjid address
- venue address
- branch address

Example:

```php
use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use Illuminate\Database\Eloquent\Model;

final class Customer extends Model
{
    use HasAddresses;
}
```

Create address:

```php
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;

$address = Address::query()->create(AddressData::from([
    'line1' => 'Lot 12 Jalan Mawar',
    'city' => 'Kajang',
    'state' => 'Selangor',
    'postcode' => '43000',
    'countryCode' => 'MY',
])->toModelAttributes());

$customer->attachAddress($address, type: 'shipping', isPrimary: true);
```

This level is the canonical reusable-address path for customers and venues.

### Customer adoption status

`customers.Customer` uses `HasAddresses` for all customer address reads and
writes. Billing and shipping defaults are typed `addressables` pivots selected
through `primaryAddress()`; the cutover has no backfill or dual-read path.

## Level 5: Storage replacement

For Commerce packages, move all affected reads and writes to the canonical contract, update the owning base migration, delete superseded storage and callers, and verify on a freshly migrated PostgreSQL database. No backfill or compatibility bridge belongs in the package.

## Level selection matrix

| Address meaning | Adoption level |
|---|---:|
| Simple provider payload | Level 1 or 2 |
| Gateway adapter billing address | Level 2 |
| Shipment origin/destination JSON | Level 3 |
| Order billing/shipping address | Per-order `Address` copies (Level 4 mechanics, Level 3 intent) |
| Event published address | Level 3 |
| Customer saved address | Level 4 |
| Venue/institution address | Level 4, then Level 5 |
| Config company/vendor address string | Level 1 optional |
| IP resolved location | Do not use full AddressData; use ResolvedLocationData |

