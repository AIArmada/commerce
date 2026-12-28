---
title: Condition System
---

# Condition System

The Cart package features a sophisticated condition system for discounts, fees, taxes, and shipping with precise control over when and how they apply.

## Core Concepts

### Condition Target

Every condition has a **target** that defines:
- **Scope**: Where it applies (cart-level or item-level)
- **Phase**: When it applies in the calculation pipeline
- **Application**: How it applies to amounts

### Target DSL

Targets can be expressed as a DSL string:

```
scope@phase/application
```

Examples:
- `cart@CART_SUBTOTAL/aggregate` - Apply once to subtotal
- `cart@SHIPPING/free-shipping` - Waive the current shipping charge
- `items@ITEM_DISCOUNT/per_item` - Apply once per matching line item
- `cart@TAX/aggregate` - Apply to taxable amount

## Creating Conditions

### Using CartCondition Directly

```php
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Target;

$condition = new CartCondition(
    name: '10% Off',
    type: 'discount',
    target: Target::cart()->phase(ConditionPhase::CART_SUBTOTAL)->build(),
    value: '-10%',
    attributes: ['description' => 'Summer sale discount'],
    order: 1
);

Cart::addCondition($condition);
```

### Using Presets

Every preset takes its value first and the condition name last, so named
arguments are the safest way to call them.

```php
use AIArmada\Cart\Conditions\ConditionPresets;

// Percentage discount
$discount = ConditionPresets::percentageDiscount(
    percentage: 15,
    name: 'Member Discount'
);

// Fixed discount
$fixed = ConditionPresets::fixedDiscount(
    amountCents: 500,
    name: '$5 Off'
);

// Tax
$tax = ConditionPresets::taxRate(
    percentage: 7,
    name: 'Sales Tax'
);

// Shipping
$shipping = ConditionPresets::flatRateShipping(
    amountCents: 599,
    name: 'Standard'
);

Cart::addCondition($discount);
Cart::addCondition($tax);
```

## Pipeline Phases

Conditions execute in strict order:

```php
use AIArmada\Cart\Conditions\Enums\ConditionPhase;

ConditionPhase::PRE_ITEM       // Order 10 - Before items
ConditionPhase::ITEM_DISCOUNT  // Order 20 - Item discounts
ConditionPhase::ITEM_POST      // Order 30 - After item discounts
ConditionPhase::CART_SUBTOTAL  // Order 40 - Subtotal adjustments
ConditionPhase::SHIPPING       // Order 50 - Shipping fees
ConditionPhase::TAXABLE        // Order 60 - Pre-tax adjustments
ConditionPhase::TAX            // Order 70 - Tax calculations
ConditionPhase::PAYMENT        // Order 80 - Payment fees
ConditionPhase::GRAND_TOTAL    // Order 90 - Final adjustments
ConditionPhase::CUSTOM         // Order 100 - Custom phase
```

### Phase Selection

```php
// Discount before tax
$discount = new CartCondition(
    name: 'Pre-tax Discount',
    type: 'discount',
    target: Target::cart()->phase(ConditionPhase::CART_SUBTOTAL)->build(),
    value: '-10%'
);

// Fee after tax
$fee = new CartCondition(
    name: 'Processing Fee',
    type: 'fee',
    target: Target::cart()->phase(ConditionPhase::GRAND_TOTAL)->build(),
    value: '+199'
);
```

## Application Strategies

```php
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;

// AGGREGATE: Apply once to the running cart amount
Target::cart()->applyAggregate()->build();

// FREE_SHIPPING: Waive the current shipping charge at the shipping phase
Target::cart()->phase(ConditionPhase::SHIPPING)->applyFreeShipping()->build();

// PER_ITEM: Record per-item targeting metadata
Target::items()->applyPerItem()->build();

// PER_UNIT: Apply once per unit of each matching line
Target::items()->applyPerUnit()->build();

// PER_GROUP: Apply once per matching group
// applyPerGroup() takes no arguments; pick the grouping field with groupBy().
Target::items()->applyPerGroup()->groupBy('category')->build();
```

With `ITEMS` scope, filters are combined using AND. `PER_ITEM` applies once to each matching line, `PER_UNIT` applies once to each unit, `PER_GROUP` applies once to each matching group, and `AGGREGATE` applies once to the combined matching subtotal. Conditions run in order within each phase. Use `where()` or `whereAttribute()` to select lines and `groupBy()` to group them. Without a grouping field, all matching lines form one group.

Per-unit calculations split the current line subtotal into integer units: any remainder is assigned one minor unit at a time to the first units. Group results are allocated proportionally using largest remainders. Group limits select by descending summed weight when specified, otherwise by a deterministic group key. Discount caps apply independently to each application.

### Application Examples

```php
use AIArmada\Cart\Conditions\CartCondition;
use AIArmada\Cart\Conditions\Target;
use AIArmada\Cart\Facades\Cart;

// $5 off total
$condition = new CartCondition(
    name: 'Cart Discount',
    type: 'discount',
    target: Target::cart()->applyAggregate()->build(),
    value: '-500'
);

// $1 off a specific item
Cart::addItemCondition('SKU-001', new CartCondition(
    name: 'Item Discount',
    type: 'discount',
    target: Target::items()->applyPerItem()->build(),
    value: '-100'
));
```

### Free Shipping

A free shipping condition carries the `free-shipping` application. The cart
waives the shipping charge produced by the same calculation, so the result
follows shipping added, changed, or removed after the condition is registered.
Shipping-phase cart charges are calculated against the merchandise amount and added to the shipping bucket first. Shipping-phase discounts then apply only to that bucket, in order, and cannot reduce it below zero. All positive charges explicitly targeted to the shipping phase (including handling surcharges) count as shipping. Free shipping waives the entire bucket regardless of registration order, and stacked waivers cannot discount merchandise. Use `Cart::getRawShippingTotal()` to read the net charge.

```php
use AIArmada\Cart\Conditions\ConditionPresets;
use AIArmada\Cart\Facades\Cart;

Cart::addCondition(ConditionPresets::freeShipping());
```

## Fixed-Value Syntax

Fixed (non-percentage) values follow one contract with no exceptions:

- Integer strings are already minor units: `'+5'` is 5 minor, `'-500'` is 500 minor.
- Decimal strings are major units with half-up rounding: `'+5.00'` is 500 minor.
- Percentage strings (`'-10%'`, `'+8%'`) are rates, not money.

> **warning**
> Whole numbers are exact minor units, so `'+5'` (5 minor) and `'+5.00'`
> (500 minor) differ by 100x. This cliff is intentional: it keeps whole-number
> money exact instead of routing it through float parsing. Always write the
> decimal form when you mean major units.

## Discount Caps

Pass `maxDiscount` in integer minor units to cap how much a condition may
reduce the amount at each application. The value stays truthful, so percentage
discounts recalculate when the cart changes.

```php
use AIArmada\Cart\Conditions\CartCondition;

$condition = new CartCondition(
    name: 'Capped 50% Off',
    type: 'discount',
    target: 'cart@cart_subtotal/aggregate',
    value: '-50%',
    maxDiscount: 1500,
);
```

A 2000 minor base applies 1000, a 3000 base applies the 1500 cap, and a 10000
base applies the 1500 cap. The cap is serialized as `max_discount` and survives
array normalization, cart storage, dynamic-condition metadata, and JSON.

## Condition Scopes

### Cart Scope

Applies to the entire cart:

```php
$condition = new CartCondition(
    name: 'Cart Discount',
    type: 'discount',
    target: Target::cart()->build(),
    value: '-10%'
);
```

### Items Scope

Applies to items:

```php
$condition = new CartCondition(
    name: 'Item Discount',
    type: 'discount',
    target: Target::items()->build(),
    value: '-5%'
);
```

### Filtered Items

Apply to specific items:

```php
use AIArmada\Cart\Conditions\Enums\ConditionFilterOperator;

// Filter by an item attribute
$condition = new CartCondition(
    name: 'Category Discount',
    type: 'discount',
    target: Target::items()
        ->whereAttribute('category', ConditionFilterOperator::EQ, 'electronics')
        ->build(),
    value: '-15%'
);

// Multiple filters
$condition = new CartCondition(
    name: 'Premium Discount',
    type: 'discount',
    target: Target::items()
        ->whereAttribute('category', ConditionFilterOperator::IN, ['premium', 'gold'])
        ->whereAttribute('price', ConditionFilterOperator::GT, 5000)
        ->build(),
    value: '-20%'
);
```

## Condition Values

### Percentage Values

```php
'-10%'   // 10% discount
'+7%'    // 7% surcharge
'-15.5%' // 15.5% discount
```

### Fixed Values (in cents)

```php
'-500'   // $5.00 discount
'+299'   // $2.99 fee
'1500'   // $15.00 (implicit +)
```

### Multipliers

```php
'*0.9'   // Multiply by 0.9 (10% off)
'*1.15'  // Multiply by 1.15 (15% markup)
'/2'     // Divide by 2 (50% off)
```

## Condition Presets

The `ConditionPresets` class provides 24 ready-made condition factories. Every one
takes the value first and the name last, so use named arguments.

### Discounts

```php
ConditionPresets::percentageDiscount(percentage: 10, name: 'Sale');
ConditionPresets::fixedDiscount(amountCents: 500, name: '$5 Off');
ConditionPresets::percentageDiscountWithMinimum(percentage: 10, minimumCents: 5000);
ConditionPresets::fixedDiscountWithMinimum(amountCents: 500, minimumCents: 5000);
ConditionPresets::tieredDiscount(tiers: [100 => 5, 500 => 10, 1000 => 15]);
ConditionPresets::bulkQuantityDiscount(minimumQuantity: 3, percentage: 10);
ConditionPresets::discountWithProduct(productId: 'SKU-001', percentage: 10);
ConditionPresets::discountWithAnyProduct(productIds: ['SKU-001', 'SKU-002'], percentage: 10);
```

`tieredDiscount()` returns a list of mutually exclusive conditions, one per tier.

### Fees & Charges

```php
ConditionPresets::serviceFee(amountCents: 199, name: 'Handling');
ConditionPresets::surcharge(percentage: 2.5, name: 'Commission');
ConditionPresets::smallOrderFee(feeCents: 199, minimumCents: 2000);
```

### Shipping

```php
ConditionPresets::freeShipping();
ConditionPresets::freeShippingOver(minimumCents: 5000, name: 'Free Ship');
ConditionPresets::flatRateShipping(amountCents: 599, name: 'Standard');
ConditionPresets::shippingDiscount(percentage: 5, name: 'Rate');
```

### Tax

```php
ConditionPresets::taxRate(percentage: 7, name: 'Sales Tax');
ConditionPresets::taxExempt();
```

The tax exemption preset skips cart-level `tax` conditions during the tax phase. Merchandise, shipping and fees retain their value. Remove the exemption to apply the configured tax rates again.

### Item-Level

```php
ConditionPresets::itemPercentageDiscount(percentage: 10);
ConditionPresets::itemFixedDiscount(amountCents: 100);
```

### Time & Customer Based

```php
ConditionPresets::flashSaleDiscount(percentage: 25, startDate: '2024-01-15', endDate: '2024-01-16');
ConditionPresets::happyHourDiscount(percentage: 20, startTime: '15:00', endTime: '17:00');
ConditionPresets::weekendDiscount(percentage: 15);
ConditionPresets::customerTagDiscount(tag: 'vip', percentage: 20);
ConditionPresets::vipDiscount(percentage: 20);
```

## Condition Providers (Integrations)

The Cart package can auto-attach conditions from other packages via the `ConditionProviderRegistry`.
These providers are registered by integrations (e.g., Vouchers, Affiliates, Shipping, JNT) and
are synced when you read conditions or totals.

### Registering a Provider

```php
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Runtime\ConditionProviderInterface;

app(ConditionProviderRegistry::class)->register(MyConditionProvider::class);
```

### Provider Lifecycle

- Conditions are added on-demand during `Cart::getConditions()` and totals.
- Providers can invalidate their conditions via `validate()`.
- Provider-managed conditions are tagged with a `__provider` attribute so stale
    conditions can be removed when a provider is no longer available.

## Item-Level Conditions

Add conditions to specific items:

```php
// Add to item
Cart::addItemCondition('SKU-001', new CartCondition(
    name: 'Item Discount',
    type: 'discount',
    target: Target::items()->build(),
    value: '-10%'
));

// Remove from item
Cart::removeItemCondition('SKU-001', 'Item Discount');

// Clear all item conditions
Cart::clearItemConditions('SKU-001');
```

## Percentage Rate Arithmetic

Percentages use **basis points** (1/100th of a percent) internally for integer arithmetic:

```php
use AIArmada\Cart\Conditions\PercentageRate;

$rate = PercentageRate::fromPercentString('-10%');
// Internally: -1000 basis points

$result = $rate->apply(10000); // $100.00 in cents
// Returns: 9000 (10% off = $90.00)

// Scale is 10000 (100% = 10000 bp)
$rate->basisPoints; // -1000
$rate->isDiscount(); // true
$rate->isCharge(); // false
```

## Pipeline Results

Get detailed breakdown of condition calculations:

```php
$result = Cart::evaluateConditionPipeline();

$result->initialAmount; // Starting amount (minor units)
$result->finalAmount;   // After all conditions
$result->subtotal();    // After subtotal phase
$result->total();       // Grand total

// Per-phase breakdown
foreach ($result->phases() as $phase => $phaseResult) {
    echo "{$phase}: {$phaseResult->baseAmount} → {$phaseResult->finalAmount}";
}

// Single phase lookup
$result->getPhaseResult(ConditionPhase::GRAND_TOTAL)?->adjustment;
```
