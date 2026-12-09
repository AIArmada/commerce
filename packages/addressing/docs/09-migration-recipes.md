---
title: Migration Recipes
---

# Migration Recipes

## Current identity and lineage rules

Table names are canonical literals. Models declare literal `protected $table`
values and migrations create the same names; there is no table-name
configuration map. A database connection `prefix` still applies physically
through Laravel's native connection handling.

Customer address adoption is complete: reads and writes use canonical
`addresses` and `addressables`, with no copy migration, backfill, or
dual-read bridge.

## Purpose

This document gives migration recipes for adopting `aiarmada/addressing` without accidental data loss.

## Scope

These examples describe canonical address storage and mapping. External applications with existing production data own their deployment plan. Commerce package changes edit the owning base migration directly, remove superseded storage and callers in the same change, and verify a fresh PostgreSQL schema. No data backfill, dual reads, or compatibility migration is introduced.

## Recipe 1: Normalize an external address record

Use at an application or provider boundary where input field names differ.

```php
use AIArmada\Addressing\Data\AddressData;

public function toAddressData(): AddressData
{
    return AddressData::from([
        'line1' => $this->line1,
        'line2' => $this->line2,
        'city' => $this->city,
        'state' => $this->state,
        'postcode' => $this->postcode,
        'countryCode' => $this->country,
    ]);
}
```

For external input with address-line field names:

```php
return AddressData::from([
    'address_line_1' => $this->address_line_1,
    'address_line_2' => $this->address_line_2,
    'city' => $this->city,
    'state' => $this->state,
    'postcode' => $this->postcode,
    'countryCode' => $this->country,
]);
```

`AddressData` has no `district` field: a `district` input key is silently
ignored. Carry legacy district values in `components` (for example
`'components' => ['district' => $this->district]`) or map them to a real
area assignment instead of dropping them.

## Recipe 2: Customer address storage

Customer saved addresses use canonical `addresses` and `addressables` and typed primary pivots. See the [usage guide](04-usage.md) for attachment examples.

## Recipe 3: Normalize an external record into a reusable Address

An external record with inline address fields can be mapped to an address attachment. The Events venue model already uses `HasAddresses`; do not recreate inline venue address columns.

### External input fields

```txt
<owners>.address_line_1
<owners>.address_line_2
<owners>.city
<owners>.district
<owners>.state
<owners>.postcode
<owners>.country
```

### Canonical owner model

```txt
<owners> use HasAddresses
```

### Attachment example

```php
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;

$address = Address::query()->create(AddressData::from([
    'address_line_1' => $owner->address_line_1,
    'address_line_2' => $owner->address_line_2,
    'city' => $owner->city,
    'state' => $owner->state,
    'postcode' => $owner->postcode,
    'countryCode' => $owner->country,
])->toModelAttributes());

$owner->attachAddress($address, type: 'venue', isPrimary: true);
```

Map the legacy `district` column explicitly (for example into `components` or
an area assignment): `AddressData::from()` has no `district` field and drops
the key.

### Keep event snapshots separate

Do not replace event location snapshots with live venue address. When publishing/approving an event, snapshot the resolved address.

## Recipe 4: Order address storage

Orders store one fresh addressing `Address` copy per order and type, created
at order time and attached through `HasAddresses`.

```php
use AIArmada\Orders\Contracts\OrderAdministration;

app(OrderAdministration::class)->addAddress((string) $order->getKey(), [
    'first_name' => 'Demo',
    'last_name' => 'Buyer',
    'line1' => '1 Jalan Demo',
    'city' => 'Kuala Lumpur',
    'postcode' => '50000',
    'country_code' => 'MY',
], 'shipping');

$shipping = $order->primaryAddress('shipping');
```

`addAddress()` normalizes the input, stores contact fields under
`metadata.order_contact`, and attaches the copy as the primary pivot for the
type. Historical order data never points at a mutable shared address.
Consumers that need tamper-proof history enable
`orders.address_snapshots.enabled`, which writes an additional immutable
`AddressSnapshot` (`order_billing` / `order_shipping`) per call.

## Recipe 5: Shipment JSON cast

Use when the package already has JSON columns.

### Migration

No migration required if columns already exist and contain compatible JSON.

Use PostgreSQL JSONB for any new JSON column in the owning base migration.

### Model

```php
use AIArmada\Addressing\Casts\AddressDataCast;

protected function casts(): array
{
    return [
        'origin_address' => AddressDataCast::class,
        'destination_address' => AddressDataCast::class,
    ];
}
```

## Recipe 6: Provider payload mapper

Use when the provider needs field names that differ from canonical address names.

```php
use AIArmada\Addressing\Data\AddressData;

final class ProviderAddressMapper
{
    public function toPayload(AddressData $address): array
    {
        return [
            'street_address' => $address->line1,
            'city' => $address->city,
            'state' => $address->state,
            'zip_code' => $address->postcode,
            'country' => $address->countryCode,
        ];
    }
}
```

Do not leak provider names back into the domain.

## Recipe 7: Config string to optional structured address

Keep string support:

```php
'vendor_address' => 'Unit 1, Kuala Lumpur, Malaysia',
```

Add optional structured support:

```php
'vendor_address_data' => [
    'line1' => 'Unit 1',
    'city' => 'Kuala Lumpur',
    'state' => 'Wilayah Persekutuan Kuala Lumpur',
    'postcode' => '50480',
    'countryCode' => 'MY',
],
```

Render:

```php
$address = is_array(config('cashier-chip.vendor_address_data'))
    ? AddressData::from(config('cashier-chip.vendor_address_data'))
    : null;
```

## Verification commands

Run only affected package checks.

```bash
./vendor/bin/pest --parallel tests/src/<Pkg>
./vendor/bin/phpstan analyse packages/<pkg>/src
./vendor/bin/pint --test packages/<pkg>/src
```

If a migration touches core addressing too, run both packages' relevant tests.
