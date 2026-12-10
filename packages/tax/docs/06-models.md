---
title: Models
---

# Models

This guide provides detailed documentation for all Eloquent models in the Tax package.

> **warning - breaking change**
>
> `TaxClass`, `TaxExemption`, `TaxRate`, and `TaxZone` are now final classes with literal table names. Delete any host subclass of these models; there is no subclass or model-override configuration. Vary owner scoping through `tax.owner` config and custom attributes through the supported Actions and settings instead.

## TaxZone

Represents a legal tax jurisdiction. Addressing is the sole geographic reference system.

| Property | Description |
|---|---|
| `id`, `owner_type`, `owner_id` | UUID identity and owner scope |
| `name`, `code`, `description` | Jurisdiction metadata |
| `country_id` | Foreign key to the canonical Addressing country; null is global |
| `state_id` | Optional foreign key to an Addressing state in that country |
| `jurisdiction_level` | national, state, county, city, district |
| `is_additive` | Apply independently of the exclusive base jurisdiction |
| `requires_jurisdiction_confirmation` | Require trusted sourcing and collection decision |
| `priority`, `is_default`, `is_active` | Matching and fallback controls |
| `prices_include_tax`, `shipping_taxable` | Optional tax policy overrides |

The `tax_zone_areas` pivot links jurisdictions to one or more canonical Addressing areas. The application deletion lifecycle locks geography and rejects deletion of references used by any tax jurisdiction, regardless of owner. Tax zone saves and area attachments take shared locks on their geography references. Use `SaveTaxZoneAction` with `area_ids` to validate and atomically save coverage. All linked areas must be active and in the selected country. Use model deletion for countries, states and areas; bulk Eloquent deletion and truncation are rejected. Direct base-query or raw SQL writes bypass application integrity checks and are not supported for reference mutation.

```php
use AIArmada\Addressing\Data\AddressData;
use AIArmada\Addressing\Features\Geography\Api\AddressGeographyResolver;
use AIArmada\Tax\Models\TaxZone;

$geography = app(AddressGeographyResolver::class)->resolve(
    new AddressData(countryCode: 'MY', state: 'Selangor')
);

$zones = TaxZone::forGeography($geography)->get();
$zone->country;
$zone->state;
$zone->areas;
$zone->rates;
```

The canonical geographic resolver validates supplied area assignments, expands active containment ancestors and can use configured spatial boundaries. Postal information alone does not establish a legal tax boundary. `forGeography()` filters active jurisdictions by canonical IDs and orders them by priority. Owner-sensitive queries must also enforce the tax owner scope.


## TaxRate

Represents a tax percentage for a zone and class.

### Table Schema

```php
Schema::create('tax_rates', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->nullableMorphs('owner');
    $table->uuid('zone_id');
    $table->string('tax_class')->default('standard');
    $table->string('name');
    $table->text('description')->nullable();
    $table->unsignedInteger('rate');      // Basis points (600 = 6%)
    $table->boolean('is_compound')->default(false);
    $table->boolean('is_shipping')->default(true);
    $table->integer('priority')->default(0);
    $table->boolean('is_active')->default(true);
    $table->timestamps();
});
```

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `id` | string | UUID primary key |
| `zone_id` | string | Foreign key to TaxZone |
| `tax_class` | string | Class slug (`standard`, etc.) |
| `name` | string | Display name (e.g., "SST") |
| `description` | string\|null | Optional description |
| `rate` | int or float | Rate in basis points, with up to one fractional digit |
| `is_compound` | bool | Applied on (base + previous taxes) |
| `is_shipping` | bool | Applies to shipping |
| `priority` | int | Application order |
| `is_active` | bool | Rate is active |

> **info**
> `tax_class` accepts the reserved built-in slugs `standard`, `reduced`, `zero`, and `exempt` without a `tax_classes` row. Built-in slugs are canonicalised to lowercase on write; any other slug must reference at least one `TaxClass` row in the rate's owner scope.

### Reference Write Protection

`TaxRate` writes that create a rate or change `zone_id` or `tax_class` run in a transaction on the model connection. The referenced zone and class rows are locked (`FOR SHARE`) before the rate row is written, in a deterministic order, and the locks are held until the surrounding transaction commits or rolls back. A rate cannot be pointed at a missing or out-of-scope parent, and a concurrent class or zone deletion either waits for the write or the rate write fails.

The same protection applies to direct model writes (`TaxRate::create()`, `$rate->save()`, `$rate->update()`) and to `SaveTaxRateAction`. Reparenting a rate locks only the destination zone and class; it never locks the class or zone being left, so a deletion of the old parent cannot invert the lock order.

`TaxExemption` writes that create an exemption or change `tax_zone_id` use the same parent-first zone lock. Exemption lifecycle and bulk actions lock the exemption row before changing status.

> **warning**
> Query-builder writes such as `TaxRate::query()->update(...)` and `TaxRate::query()->insert(...)` bypass model events and reference locks. Use model writes or `SaveTaxRateAction` for changes to `zone_id` or `tax_class`.

### Rate Storage

Rates are stored as **basis points** (1/100th of a percentage point), with one fractional digit available for rates such as 997.5 bp (9.975%):

| Percentage | Basis Points |
|------------|--------------|
| 6% | 600 |
| 8.25% | 825 |
| 10% | 1000 |
| 20% | 2000 |

### Relationships

```php
$rate->zone; // TaxZone
```

### Scopes

```php
TaxRate::active();           // is_active = true
TaxRate::forClass('reduced'); // tax_class = 'reduced'
TaxRate::forZone($zoneId);   // zone_id = $zoneId
```

### Methods

```php
// Get rate as percentage (e.g., 6.00)
$rate->getRatePercentage(); // float

// Get rate as decimal (e.g., 0.06)
$rate->getRateDecimal(); // float

// Get formatted display (e.g., "6.00%")
$rate->getFormattedRate(); // string

// Calculate tax on exclusive amount
$rate->calculateTax(10000); // int: 600

// Extract tax from inclusive amount
$rate->extractTax(10600);   // int: 600

// No virtual TaxRate is created when no configured rate matches.
```

### Factory

```php
TaxRate::factory()->create();
TaxRate::factory()->forZone($zone)->create();
TaxRate::factory()->withRate(825)->create();  // 8.25%
TaxRate::factory()->sst()->create();          // 6% SST
TaxRate::factory()->gst()->create();          // 9% GST
TaxRate::factory()->vat()->create();          // 20% VAT
TaxRate::factory()->zero()->create();         // 0%
TaxRate::factory()->compound()->create();
TaxRate::factory()->notShipping()->create();
TaxRate::factory()->forClass('reduced')->create();
```

---

## TaxClass

Represents a tax category for products.

### Table Schema

```php
Schema::create('tax_classes', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->nullableMorphs('owner');
    $table->string('name');
    $table->string('slug');
    $table->text('description')->nullable();
    $table->boolean('is_default')->default(false);
    $table->boolean('is_active')->default(true);
    $table->integer('position')->default(0);
    $table->timestamps();
});
```

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `id` | string | UUID primary key |
| `name` | string | Display name |
| `slug` | string | URL-safe identifier |
| `description` | string\|null | Optional description |
| `is_default` | bool | Default class for products |
| `is_active` | bool | Class is active |
| `position` | int | Display order |

### Scopes

```php
TaxClass::active();   // is_active = true
TaxClass::default();  // is_default = true
TaxClass::ordered();  // ORDER BY position ASC
```

`TaxClass` exposes no `getDefault()` or `findBySlug()` helpers — use the scopes above
or a plain query:

```php
$default = TaxClass::default()->first();          // ?TaxClass
$class = TaxClass::where('slug', 'reduced')->first(); // ?TaxClass
```

### Factory

```php
TaxClass::factory()->create();
TaxClass::factory()->create([
    'name' => 'Digital Goods',
    'slug' => 'digital',
]);
```

### Deleting Classes

Both `$class->delete()` and `DeleteTaxClassesAction` are supported. Deletion runs in one transaction and locks every class in the affected owner scope (`FOR UPDATE`) once, ordered by `is_default` descending, then `position`, then `id`. Rates are reassigned before any class row is removed.

- A bulk deletion never reassigns a rate to another class that is part of the same deletion.
- Rates move to the first retained class in that order, or to the built-in `standard` slug when no class remains.
- Deleting an owner class changes only that owner's rates.
- Deleting a global class changes global rates to the retained global class. Owned rates that reference the global class move to the built-in `standard` slug, while owners that define their own class with the same slug keep their rates unchanged.
- The built-in slugs always remain valid, so deleting a class row whose slug is reserved cannot leave a dangling reference.

Deleting a global class requires explicit global owner context when owner mode is enabled. See [Multitenancy](07-multitenancy.md).

---

## TaxExemption

Represents a customer tax exemption.

### Table Schema

```php
Schema::create('tax_exemptions', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->nullableMorphs('owner');
    $table->uuidMorphs('exemptable');     // Customer, Group, etc.
    $table->foreignUuid('tax_zone_id')->nullable();
    $table->string('reason');
    $table->string('certificate_number')->nullable();
    $table->string('document_path')->nullable();
    $table->string('status')->default('pending');
    $table->text('rejection_reason')->nullable();
    $table->timestamp('verified_at')->nullable();
    $table->timestamp('starts_at')->nullable();
    $table->timestamp('expires_at')->nullable();
    $table->timestamp('revoked_at')->nullable();
    $table->timestamps();
});
```

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `id` | string | UUID primary key |
| `exemptable_type` | string | Entity model class |
| `exemptable_id` | string | Entity UUID |
| `tax_zone_id` | string\|null | Specific zone (null = all) |
| `reason` | string | Exemption reason |
| `certificate_number` | string\|null | Certificate identifier |
| `document_path` | string\|null | Uploaded document path |
| `status` | string | `pending`, `under_review`, `approved`, `rejected`, `expired`, `revoked` |
| `rejection_reason` | string\|null | Why rejected |
| `verified_at` | datetime\|null | Verification timestamp |
| `starts_at` | datetime\|null | Validity start |
| `expires_at` | datetime\|null | Validity end |
| `revoked_at` | datetime\|null | Revocation timestamp |

### Relationships

```php
$exemption->exemptable; // Polymorphic: Customer, User, etc.
$exemption->taxZone;    // ?TaxZone
```

### Scopes

```php
TaxExemption::active();     // Approved + valid dates
TaxExemption::pending();    // status = 'pending'
TaxExemption::approved();   // status = 'approved'
TaxExemption::forZone($id); // For specific zone or global
```

### Methods

```php
// Status checks
$exemption->isActive();    // bool
$exemption->isExpired();   // bool
$exemption->isPending();   // bool
$exemption->isApproved();  // bool
$exemption->isRejected();  // bool

// Zone check
$exemption->appliesToZone($zoneId); // bool

// Workflow (all delegate to the ModelStates state machine)
$exemption->approve();            // Sets approved + verified_at
$exemption->reject($reason);      // Sets rejected + rejection_reason
$exemption->markUnderReview();    // Sets under_review
$exemption->revoke();             // Sets revoked + revoked_at
$exemption->expire();             // Sets expired
```

### Factory

Supply an existing exemptable identity explicitly; the factory does not invent a host application's model or an unrelated ID.

```php
TaxExemption::factory()->forCustomer((string) $customer->getKey(), $customer->getMorphClass())->create();
TaxExemption::factory()->create([
    'exemptable_id' => $customer->id,
    'exemptable_type' => $customer->getMorphClass(),
    'reason' => 'Charity organization',
]);
```

---

## Traits & Concerns

All models use:

| Trait | Source | Purpose |
|-------|--------|---------|
| `HasUuids` | Laravel | UUID primary keys |
| `HasFactory` | Laravel | Factory support |
| `HasOwner` | commerce-support | Multi-tenancy |
| `HasOwnerScopeConfig` | commerce-support | Owner scope config |
| `LogsActivity` | spatie/activitylog | Audit trail |

### Table Name Resolution

Each model declares its fixed logical table with a literal `$table` property (for example `protected $table = 'tax_zones';`). Physical prefixes come from the Laravel database connection.

### Activity Logging

All models log changes to the `tax` log:

```php
public function getActivitylogOptions(): LogOptions
{
    return LogOptions::defaults()
        ->logOnly(['name', 'is_active', ...])
        ->logOnlyDirty()
        ->useLogName('tax');
}
```

---

## Contracts / Interfaces

### TaxRateApplierInterface

Responsible for applying one or more tax rates to an amount and computing the total tax with a breakdown.

```php
use AIArmada\Tax\Services\RateApplier\TaxRateApplierInterface;
use AIArmada\Tax\Models\TaxRate;
use Illuminate\Database\Eloquent\Collection;

class TaxCalculator
{
    public function __construct(
        private TaxRateApplierInterface $rateApplier
    ) {}

    public function calculate(
        int $amountInCents,
        Collection $rates,
        bool $pricesIncludeTax
    ): array {
        return $this->rateApplier->apply(
            amountInCents: $amountInCents,
            rates: $rates,
            pricesIncludeTax: $pricesIncludeTax
        );
    }
}
```

#### Method

```php
public function apply(
    int $amountInCents,
    Collection $rates,
    bool $pricesIncludeTax
): array{
    total: int,
    primary_rate: TaxRate|null,
    breakdown: array<int, array{
        name: string,
        rate: int,
        amount: int,
        is_compound: bool
    }>
}
```

#### Implementation

The default implementation is `StandardRateApplier`:

```php
use AIArmada\Tax\Services\RateApplier\StandardRateApplier;

// Resolved automatically by the container
$applier = app(TaxRateApplierInterface::class); // StandardRateApplier
```

It handles:
- **Non-compound rates** — applied to the base amount
- **Compound rates** — applied to (base + previously applied taxes)
- **Tax-inclusive pricing** — extracting tax from inclusive amounts

### TaxZoneResolverInterface

Responsible for resolving a `TaxZone` from a zone ID and/or address context.

```php
use AIArmada\Tax\Services\ZoneResolver\TaxZoneResolverInterface;

class CheckoutService
{
    public function __construct(
        private TaxZoneResolverInterface $zoneResolver
    ) {}

    public function resolveForOrder(Order $order): ?TaxZone
    {
        return $this->zoneResolver->resolve(
            zoneId: $order->tax_zone_id,
            context: [
                'shipping_address' => $order->shippingAddress?->toArray() ?? [],
                'billing_address' => $order->billingAddress?->toArray() ?? [],
            ]
        );
    }
}
```

#### Method

```php
public function resolve(?string $zoneId, array $context): ?TaxZone;
```

#### Resolution Chain

The default resolver chain (`CompositeZoneResolver`) tries each strategy in order:

1. **ZoneIdResolver** — returns the zone by exact UUID if `$zoneId` is provided
2. **AddressZoneResolver** — matches zones against the shipping/billing address
3. **DefaultZoneResolver** — returns the zone marked with `is_default = true`
4. Falls back to the configured `fallback_zone_id` or `unknown_zone_behavior`

#### Custom Implementation

Swap the resolver at the container level:

```php
// In a service provider
$this->app->singleton(
    TaxZoneResolverInterface::class,
    CustomTaxZoneResolver::class
);
```

### Zone Deletion

Use `DeleteTaxZonesAction` to delete zones in a transaction. `CascadeTaxZoneDeletionAction` locks the zone row (`FOR UPDATE`) before checking exemptions and deleting dependent rates, and holds that lock until the transaction commits. It refuses to delete a zone referenced by any exemption, including historical records. Deactivate such zones instead to preserve their audit history and exemption boundaries.

Exemption requests and updates reject nonexistent or inaccessible zones and expiry dates at or before the start date.

No database-level foreign key constraints are used.
