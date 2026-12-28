---
title: Usage
---

# Usage

## Canonical API: Actions

The packages provides action classes for common operations. Use these instead of direct model queries to ensure events are dispatched and business rules are enforced.

### CreateProduct

```php
use AIArmada\Products\Actions\CreateProduct;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductType;

$product = app(CreateProduct::class)->execute([
    'name' => 'Basic T-Shirt',
    'slug' => 'basic-t-shirt',
    'sku' => 'TSHIRT-001',
    'type' => ProductType::Simple,
    'status' => ProductStatus::Active,
    'price' => 2999,
]);
```

### UpdateProduct

```php
use AIArmada\Products\Actions\UpdateProduct;

$product = app(UpdateProduct::class)->execute($product, [
    'name' => 'Updated T-Shirt',
    'price' => 2499,
]);
```

### UpdateProductStatus

```php
use AIArmada\Products\Actions\UpdateProductStatus;
use AIArmada\Products\Enums\ProductStatus;

app(UpdateProductStatus::class)->execute($product, ProductStatus::Active);
```

### Composite packages

```php
use AIArmada\Products\Actions\CreateCompositeProduct;
use AIArmada\Products\Actions\PublishCompositeProduct;
use AIArmada\Products\Actions\ReplaceProductComponents;
use AIArmada\Products\Enums\ProductStatus;

$package = app(CreateCompositeProduct::class)->handle([
    'name' => 'Work From Home Kit',
    'slug' => 'work-from-home-kit',
    'sku' => 'WFH-KIT',
    'status' => ProductStatus::Draft,
    'price' => 12999,
    'price_mode' => 'fixed',
], [
    ['component_product_id' => $mouse->id, 'quantity' => 2],
    ['component_product_id' => $keyboard->id, 'variant_id' => $keyboardUsVariant->id, 'quantity' => 1],
]);

app(ReplaceProductComponents::class)->handle($package, [
    ['component_product_id' => $mouse->id, 'quantity' => 3],
    ['component_product_id' => $keyboard->id, 'variant_id' => $keyboardUsVariant->id, 'quantity' => 1],
]);

$package = app(PublishCompositeProduct::class)->handle($package);
```

Replacement is transactional: every submitted row is validated before the old set is deleted. Draft packages may be empty; publishing requires at least one valid component. Composite children may themselves contain other composites; direct and indirect cycles are rejected. Use `sum` for catalog prices or optional per-component `unit_price` overrides, or `fixed` for the parent price. The parent never allocates or deducts inventory.

`CompositePackageService` exposes the current package state:

```php
use AIArmada\Products\Services\CompositePackageService;

$service = app(CompositePackageService::class);

$service->priceFor($package);
$service->availability($package); // finite bottleneck count, or null when unbounded
$service->availability($package, context: ['session' => 'morning']); // app-defined context
$snapshot = $service->snapshot($package); // canonical frozen composition
```

The default `StockBackedCompositeCapacityResolver` handles warehouse quantities directly. Applications can bind `CompositeCapacityResolverInterface` for context-dependent capacity. It receives an immutable `CompositeCapacityRequest` containing parent and component identities, quantity, metadata, context, and the observed stock availability. **This is an availability check, not a reservation**; applications must independently enforce concurrency-safe booking and allocations in their own checkout workflow.

Nested composites are flattened into purchasable leaf products; the product hierarchy never enters warehouse stock or shipments. Quantities multiply along each branch (2 × 3 units becomes 6), and finite availability groups identical leaf inventory identities across separate branches before evaluating capacity. Nested entries carry a `composition_path` with each traversed child product ID, component row ID, quantity, and optional `unit_price`/`metadata`; changing this ancestry changes the snapshot fingerprint and triggers checkout revalidation. The capacity resolver additionally receives this path through its generic context for nested leaves.

The core snapshot entry keys remain stable across cart, checkout, orders, shipping, and inventory: `product_id`, `variant_id`, `inventoryable_type`, `inventoryable_id`, `quantity`, `sku`, `name`, `weight` (grams), `dimensions` (centimetres), `requires_shipping`, and `tracks_inventory`. Optional `unit_price` and `metadata` survive snapshots. Untracked components are not reserved as warehouse stock; consuming applications handle any additional capacity reservations.

#### Scoped and shared capacity demands

When Products consume resource pools that are shared, windowed or weighted,
implement `CompositeCapacityDemandResolverInterface`. It extends the
`CompositeCapacityResolverInterface` for scoped or weighted pools.

```php
use AIArmada\Products\Contracts\CompositeCapacityDemandResolverInterface;
use AIArmada\Products\Data\CompositeCapacityDemand;
use AIArmada\Products\Data\CompositeCapacityRequest;

final class ScopedCapacityResolver implements CompositeCapacityDemandResolverInterface
{
    public function availableFor(CompositeCapacityRequest $request): ?int
    {
        return $this->demandFor($request)->available;
    }

    public function demandFor(CompositeCapacityRequest $request): CompositeCapacityDemand
    {
        $resourceKey = $this->resourceKey($request);
        $scopeKey = $this->scopeKey($request->context);

        return new CompositeCapacityDemand(
            resourceKey: $resourceKey,
            scopeKey: $scopeKey,
            unitsPerComponent: 1,
            available: $this->availableUnits($resourceKey, $scopeKey),
        );
    }
}

// In your service provider:
$this->app->bind(CompositeCapacityResolverInterface::class, ScopedCapacityResolver::class);
```

Composite availability now groups matching `(resourceKey, scopeKey)`
demands. Different Products consuming the same resource and scope share
one capacity constraint. The same Product in independent windows does not
compete across windows. `unitsPerComponent` expresses the number of pool
units consumed by each leaf component.

Nested component ancestry and optional edge metadata are passed in
`context['composition_path']`. Custom resolvers should return available
units for the *whole pool*, not one component's share; if observations
for the same pool differ, the lower value is used conservatively.

The legacy resolver still groups by inventoryable identity with an
unscoped key, preserving existing stock behavior. No reservation or
booking holds are performed by this read-only calculation.

#### Percentage-based composite pricing

`price_mode: percentage_discount` applies `discount_basis_points` to the
calculated subtotal of all component edges. 10000 basis points means a 100%
discount; 2000 means 20%. This uses integer minor units and half-up rounding
without overflowing the subtotal. A nested percentage package applies its
discount at that sub-package boundary before the outer parent is priced.
Per-edge `unit_price` overrides are included before the percentage is applied.

```php
$bundle = app(CreateCompositeProduct::class)->handle([
    'name' => 'Service Bundle',
    'slug' => 'service-bundle',
    'sku' => 'SERVICE-BUNDLE',
    'price_mode' => 'percentage_discount',
    'discount_basis_points' => 2000,
], [
    ['component_product_id' => $service->id, 'quantity' => 2],
]);
```

#### External Buyable components

A composite may contain Products, Product variants, nested Products and
**registered Eloquent Buyable models**, without copying foreign catalogue
rows into Products. External model classes must be explicitly registered in
`products.composite_buyable_types` as alias-to-class mappings, and must
implement `AIArmada\CommerceSupport\Contracts\Buyable`.

```php
// config/products.php
'composite_buyable_types' => [
    'external_slot' => App\Models\SellableSlot::class,
],

// Product component inputs:
[
    ['component_product_id' => $service->id, 'quantity' => 1],
    ['buyable_type' => 'external_slot', 'buyable_id' => $slot->getKey(), 'quantity' => 2],
]
```

The external Eloquent record must have an explicit matching `owner_type` and
`owner_id`, matching tax treatment and currency. Its type alias is allow-listed;
arbitrary PHP class names cannot be requested as components. External records
are currently **non-shipping leaves**; physical merchandise should use Product
components and standard warehouse fulfillment. Scoped capacity reservation of
non-Product services is supported separately through Inventory. Snapshot
entries include `buyable_type`, `buyable_id`, and a null `product_id` for such
leaves. Graph provenance, price, selected identity and quantities are frozen
in the composite fingerprint.

#### Variant-specific composite packages

A composite Product with `supports_variants: true` defines a separate
composition for each enabled Product Variant. Create the parent in Draft
status, add the variants, replace each variant's components, and then publish.

```php
$parent = app(CreateCompositeProduct::class)->handle([
    'name' => 'Service Tiers',
    'slug' => 'service-tiers',
    'sku' => 'SERVICE-TIERS',
    'supports_variants' => true,
    'price_mode' => 'sum',
]);

$bronze = Variant::create([
    'product_id' => $parent->id,
    'sku' => 'BRONZE-SERVICE',
    'name' => 'Bronze',
]);

app(ReplaceProductComponents::class)->handle($parent, [
    ['component_product_id' => $service->id, 'quantity' => 2],
], parentVariant: $bronze);

// Repeat for each enabled variant before publishing.
app(PublishCompositeProduct::class)->handle($parent);
$cart->addBuyable($bronze);
```

Variant-specific `price`, `price_mode` and `discount_basis_points` may override
the parent settings. Nested composites can select an exact child variant.
Only selected variants are sold, not their parent Product. Price,
availability, fulfillment flags, and fingerprint are derived from the exact
selected variant graph.

### GenerateVariants

```php
use AIArmada\Products\Actions\GenerateVariants;

$variants = app(GenerateVariants::class)->execute($product);
// Returns Collection<int, Variant>
```

Generation caps at `features.variants.max_generated` (default 200) and throws `VariantGenerationLimitExceeded` above it. Above `features.variants.queue_threshold` (default 50) the request dispatches `GenerateVariantsJob` and returns an empty collection; the job re-runs via `generateSynchronously()`. All inserts for one generation run inside a single `DB::transaction()`, so a collision in any combination — including matrices above 50 combinations — rolls the whole batch back instead of leaving partial variants.

Re-running generation is idempotent and identity-safe. Variants are matched by their combination key (product ID plus the sorted option-value IDs, built by `Variant::combinationKeyFor()`) instead of SKU text, so distinct option combinations are never merged into one variant. A matching key whose pivot membership also matches returns the existing variant; pivots edited outside the generator get their stale key repaired; a manually created variant without a key is adopted when its membership matches exactly. With the default `sku_pattern`, each generated SKU carries a bounded deterministic suffix derived from the combination key, so option codes that are ambiguous across option boundaries (`AB`/`AB-CD` against `-C`/`C`) still produce four distinct SKUs; a manual record occupying the exact generated SKU gets the opinionated hash disambiguation. The complete default-generated SKU is bounded to the 255-character `sku` column: the readable prefix is trimmed while the identity suffix is preserved and room is kept for the longest collision suffix, so even a maximum-length or multibyte parent SKU stays insertable. A custom `sku_pattern` is used verbatim: two distinct combinations that map to the same SKU, a candidate already held by a different record on the same or a sibling product, or a candidate that exceeds the 255-character sku column fails the whole batch before any write. Concurrent duplicate inserts resolve to the surviving row. Filament surfaces the cap as a danger notification (`VariantsRelationManager`).

### ApplyAttributeChanges

```php
use AIArmada\Products\Actions\ApplyAttributeChanges;

app(ApplyAttributeChanges::class)->execute($product, [
    'material' => 'Cotton',
    'care_instructions' => 'Cold wash only',
]);

// Also supports variant-level application:
app(ApplyAttributeChanges::class)->forVariant($variant, [
    'color' => 'Red',
]);
```

## Create a product in owner context

```php
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductType;
use AIArmada\Products\Models\Product;

$product = OwnerContext::withOwner($team, function () {
    return Product::query()->create([
        'name' => 'Basic T-Shirt',
        'slug' => 'basic-t-shirt',
        'sku' => 'TSHIRT-001',
        'type' => ProductType::Simple,
        'status' => ProductStatus::Active,
        'price' => 2999,
    ]);
});
```

## Fulfillment semantics vs capabilities

`ProductType` now describes the product's fulfillment/category semantics, while explicit booleans control runtime behavior.

- `type` answers **what it is**.
- `requires_shipping` answers **whether shipping is involved**.
- `supports_variants` answers **whether it can manage purchasable sub-items**.
- `tracks_inventory` answers **whether stock should be validated and consumed**.

This means:

- `Configurable` remains the type for physical configurable goods.
- `Digital` and `Service` default to non-shipping and untracked inventory.
- `Digital` can opt into variants and inventory when you need ticket-style or seat-style stock buckets.

```php
use AIArmada\Products\Enums\ProductStatus;
use AIArmada\Products\Enums\ProductType;
use AIArmada\Products\Models\Product;

// `slug` is NOT NULL with no default and is not auto-generated — always pass it.
$download = Product::query()->create([
    'name' => 'Digital Download',
    'slug' => 'digital-download',
    'type' => ProductType::Digital,
    'status' => ProductStatus::Active,
    'price' => 4900,
]);

$ticket = Product::query()->create([
    'name' => 'Workshop Ticket',
    'slug' => 'workshop-ticket',
    'type' => ProductType::Digital,
    'status' => ProductStatus::Active,
    'price' => 9700,
    'requires_shipping' => false,
    'supports_variants' => true,
    'tracks_inventory' => true,
]);

$shirt = Product::query()->create([
    'name' => 'Configurable T-Shirt',
    'slug' => 'configurable-t-shirt',
    'type' => ProductType::Configurable,
    'status' => ProductStatus::Active,
    'price' => 2999,
]);
```

In practice:

- the download remains unlimited by default,
- the ticket can have per-date or per-session variants with separate stock,
- the shirt stays the physical configurable product model.

## Create an intentional global record

```php
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Category;

$category = OwnerContext::withOwner(null, function () {
    return Category::query()->create([
        'name' => 'Global Category',
        'slug' => 'global-category',
    ]);
});
```

## Create variants and generate SKUs

```php
use AIArmada\Products\Models\Option;
use AIArmada\Products\Models\OptionValue;
use AIArmada\Products\Models\Variant;

$size = Option::query()->create([
    'product_id' => $product->id,
    'name' => 'Size',
    'position' => 1,
]);

$small = OptionValue::query()->create([
    'option_id' => $size->id,
    'name' => 'Small', // the option value IS the name; there is no `value` column
    'position' => 1,
]);

$variant = Variant::query()->create([
    'product_id' => $product->id,
    'price' => 3299,
]);

$variant->optionValues()->sync([$small->id]);
$variant->sku = $variant->generateSku();
$variant->save();
```

Options, option values, and variants share the product's owner tuple: an owned product accepts children from its own owner context and rejects a different explicit owner, while a global product requires explicit global context (`OwnerContext::withOwner(null, ...)`) and rejects tenant-owned children. `GenerateVariants` adopts these manual rows by exact option-value membership instead of inserting duplicates.

Use this pattern for digital ticketing as well. A `Digital` parent product can keep `requires_shipping = false` while variants represent seats, sessions, or event dates and still participate in inventory-aware flows.

## Work with categories and collections

```php
use AIArmada\Products\Models\Collection;

$product->categories()->sync([$category->id]);

$collection = Collection::query()->create([
    'name' => 'Featured Products',
    'slug' => 'featured-products',
    'type' => 'automatic',
    'conditions' => [
        ['field' => 'is_featured', 'value' => true],
    ],
]);

$matches = $collection->getMatchingProducts();
app(\AIArmada\Products\Actions\RebuildCollectionMembership::class)->execute($collection);
```

## Use custom attributes

```php
app(CustomAttributeValues::class)->set($product, 'material', 'Cotton');
app(CustomAttributeValues::class)->set($product, 'care_instructions', 'Cold wash only');

$material = $product->getCustomAttribute('material');
$attributes = $product->getCustomAttributesArray();
```

## Media helpers

```php
$product->addMedia($imagePath)->toMediaCollection('gallery');
$product->addMedia($heroPath)->toMediaCollection('hero');

$gallery = $product->getMedia('gallery');
$heroUrl = $product->getFirstMediaUrl('hero', 'detail');
```

## Money and status helpers

```php
$product->getFormattedPrice();
$product->getFormattedComparePrice();
$product->getFormattedCost();

$product->isActive();
$product->isDraft();
$product->isVisible();
$product->isPurchasable();
$product->isOnSale();
$product->getDiscountPercentage();
```

## Query with owner semantics

```php
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Products\Models\Product;

$ownerProducts = Product::query()->forOwner($team)->get();
$ownerAndGlobal = Product::query()->forOwner($team, includeGlobal: true)->get();
$globalOnly = Product::query()->globalOnly()->get();

$explicitGlobalRead = OwnerContext::withOwner(null, function () {
    return Product::query()->forOwner()->get();
});
```

Avoid using `withoutOwnerScope()` unless you are intentionally performing a documented system-level operation.

## Automatic collection conditions

Tag rules match the translated tag name in the current application locale. Category rules require a UUID belonging to a visible category. Saving a malformed category rule raises a validation error. Evaluating a malformed stored rule raises `InvalidArgumentException` before querying products.

## Composite updates and stock

When converting an active simple product to an active composite, supply the component list to `UpdateCompositeProduct`. The action prepares the graph before publishing within the same transaction. Variant stock helpers use the selected variant's component availability. Unbounded capacity still allows purchases.

**Schema change** — Existing installations must replace both component identity constraints with the partial unique indexes in the product components migration. Resolve duplicate memberships before applying the indexes. An absent parent or component variant now participates in uniqueness.

## Catalog currency and identity

Import, export and fixed-amount bulk edits use each product's currency precision. An import without a currency uses the existing product's currency on update and the configured catalog default on creation. A JPY price of `1234` and a KWD price of `1.234` both store 1234 minor units.

Generated category slugs are unique within the owner and parent category. Collection slugs are unique within the owner. Explicit slugs are preserved and must satisfy the same uniqueness rules.
