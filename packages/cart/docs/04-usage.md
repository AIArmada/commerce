---
title: Basic Usage
---

# Basic Usage

This guide covers the fundamental operations for working with the Cart package.

## Working with Items

### Adding Items

```php
use AIArmada\Cart\Facades\Cart;

// Simple add - price in cents
$item = Cart::add(
    id: 'SKU-001',
    name: 'Product Name',
    price: 2999, // $29.99
    quantity: 1
);

// With attributes
$item = Cart::add(
    id: 'SKU-002',
    name: 'T-Shirt',
    price: 1999,
    quantity: 2,
    attributes: [
        'size' => 'L',
        'color' => 'blue',
    ]
);

// From array
$item = Cart::add([
    'id' => 'SKU-003',
    'name' => 'Another Product',
    'price' => 4999,
    'quantity' => 1,
    'attributes' => ['variant' => 'premium'],
]);

// Multiple items at once
$items = Cart::add([
    ['id' => 'SKU-004', 'name' => 'Item 1', 'price' => 999, 'quantity' => 1],
    ['id' => 'SKU-005', 'name' => 'Item 2', 'price' => 1499, 'quantity' => 2],
]);
```

Use [`addBuyable()`](#adding-catalog-buyables) to add a composite package and
`updateBuyable()` to change its quantity. The catalog supplies the composition.
Raw and bulk adds discard caller-supplied composition attributes.

### Adding Catalog Buyables

For catalog models, implement `AIArmada\CommerceSupport\Contracts\Buyable` and use
the canonical buyable API. Cart validates accumulated quantity, owner, currency,
quantity rules, and stock before writing, and optionally quotes through the
Pricing calculator when `aiarmada/pricing` is installed.

With cart ownership enabled, select both owner columns when loading a `HasOwner` buyable. Cart uses the model’s configured columns to validate writes and reload associated models. A partial selection that omits either column now throws `InvalidCartItemException`.

```php
use AIArmada\Cart\Facades\Cart;

$item = Cart::addBuyable($product, quantity: 2, extraAttributes: [
    'gift_wrap' => true,
]);

// Distinct line identity for merchandise attached to another purchase line.
$bundleItem = Cart::addBuyable(
    $variant,
    quantity: 2,
    extraAttributes: ['bundle_source' => 'ticket_type:'.$ticketType->getKey()],
    lineIdentifier: 'ticket-bundle:'.$ticketType->getKey().':'.$variant->getKey(),
);

Cart::updateBuyable($variant, 3, 'ticket-bundle:'.$ticketType->getKey().':'.$variant->getKey());
Cart::removeBuyable($variant, 'ticket-bundle:'.$ticketType->getKey().':'.$variant->getKey());
```

`getBuyableAttributes()` should expose canonical `weight` (grams),
`dimensions` (centimetres), `requires_shipping`, `is_taxable`, and `tax_class`
values so shipping and tax integrations consume the same line data.

### Contextual buyables

When a sellable's selection affects availability or pricing (a window,
location, configuration, or another application-defined resource), pass an
immutable `PurchaseContext` to the canonical cart API. Do not supply the
canonical `purchase_context` or `purchase_context_fingerprint` keys in extra
attributes: the cart owns them.

```php
use AIArmada\CommerceSupport\Support\PurchaseContext;

$morning = new PurchaseContext(['window' => 'morning', 'location' => 'north']);
$evening = new PurchaseContext(['window' => 'evening', 'location' => 'north']);

$cart->addBuyable($buyable, 2, purchaseContext: $morning);
$cart->addBuyable($buyable, 1, purchaseContext: $evening);
$cart->updateBuyable($buyable, 3, purchaseContext: $morning);
$morningLine = $cart->getBuyable($buyable, purchaseContext: $morning);
```

Associative keys are sorted recursively, so equivalent selections have the
same fingerprint regardless of key order; array list ordering remains
significant. Selections with different fingerprints remain separate lines.
Without an explicit line identifier, a contextual buyable gets a stable
derived ID. An explicit line ID cannot be reused with a different selection.

The context and fingerprint are persisted with the cart line and carried
into order-item metadata. Checkout's content fingerprint also includes them.
Ordinary shared stock availability still applies across all contextual lines.

Applications can supply a contextual policy with the existing
`CartValidationResult` type:

```php
use AIArmada\Cart\Contracts\CartValidationResult;
use AIArmada\Cart\Contracts\ContextualBuyableValidatorInterface;
use AIArmada\CommerceSupport\Contracts\Buyable;
use AIArmada\CommerceSupport\Support\PurchaseContext;

final class ApplicationSelectionValidator implements ContextualBuyableValidatorInterface
{
    public function validate(Buyable $buyable, int $quantity, PurchaseContext $context): CartValidationResult
    {
        // Resolve capacity from your application's resource store.
        return $this->availableUnits($buyable, $context->values) >= $quantity
            ? CartValidationResult::valid()
            : CartValidationResult::invalid('The selected capacity is unavailable.');
    }
}

// In your service provider:
$this->app->bind(ContextualBuyableValidatorInterface::class, ApplicationSelectionValidator::class);
```

The optional validator runs on add/update and during checkout's cart
validation step. It sees the aggregate quantity for matching buyable and
context. `$cart->validateContextualBuyables()` returns per-line validation
errors for quote/review screens. The optional cart price resolver receives
`purchase_context` and `purchase_context_fingerprint` in its pricing context.

**Context validation is read-only, not a hold.** Applications must reserve
scarce resources with their own concurrency-safe checkout allocation flow.

### Updating Items

```php
// Update quantity (relative)
Cart::update('SKU-001', ['quantity' => 2]); // Adds 2 to current

// Update quantity (absolute)
Cart::update('SKU-001', ['quantity' => ['value' => 5]]); // Sets to 5

// Update price
Cart::update('SKU-001', ['price' => 3499]); // $34.99

// Update attributes
Cart::update('SKU-001', ['attributes' => ['size' => 'XL']]);

// Multiple updates
Cart::update('SKU-001', [
    'quantity' => 3,
    'price' => 2499,
    'attributes' => ['size' => 'M'],
]);
```

### Removing Items

```php
// Remove specific item
Cart::remove('SKU-001');

// Clear all items (keeps conditions)
Cart::clear();

// Destroy cart completely
Cart::destroy();
```

### Retrieving Items

```php
// Get single item
$item = Cart::get('SKU-001');

// Check if item exists
if (Cart::has('SKU-001')) {
    // ...
}

// Get all items
$items = Cart::getItems();

// Search items
$blueItems = Cart::search(function ($item) {
    return $item->attributes->get('color') === 'blue';
});

// Check if empty
if (Cart::isEmpty()) {
    // ...
}
```

## Working with Totals

### Getting Totals

```php
use AIArmada\Cart\Support\CartMoney;

// Get subtotal (with item conditions applied)
$subtotal = Cart::subtotal(); // Returns Money object
echo CartMoney::formatMinor($subtotal->getAmount()); // "$99.99"

// Get total (all conditions applied)
$total = Cart::total();
echo CartMoney::formatMinor($total->getAmount()); // "$89.99"

// Get raw values in cents
$subtotalCents = Cart::getRawSubtotal(); // 9999
$totalCents = Cart::getRawTotal(); // 8999

// Get subtotal without ANY conditions
$rawSubtotal = Cart::subtotalWithoutConditions();

// Get savings (discount amount)
$savings = Cart::savings();
echo CartMoney::formatMinor($savings->getAmount()); // "$10.00"
```

### Quantities

```php
// Total quantity of all items
$totalQuantity = Cart::getTotalQuantity(); // e.g., 15

// Count unique items
$itemCount = Cart::countItems(); // e.g., 5

// Shorthand count (total quantity)
$count = Cart::count();
```

`CartMoney` reads the configured currency and delegates formatting to the
shared money primitive. Money objects remain useful for arithmetic and return
minor-unit amounts.

### Checkout integration

`Cart` implements `CheckoutableInterface`, so gateways such as CHIP accept it
directly:

```php
use AIArmada\Chip\Gateways\ChipGateway;

$gateway = app(ChipGateway::class);

$payment = $gateway->createPayment($cart, $customer, [
    'success_url' => route('checkout.success'),
    'failure_url' => route('checkout.failed'),
]);
```

The mapping always reconciles (`total = subtotal - discount + tax`):

- Line items report condition-adjusted unit prices with zero line discounts.
  A line with a tax condition reports a zero tax percent (its tax is already
  baked into the price); an attribute-declared `tax_percent` with no tax
  condition passes through for the gateway to apply.
- The discount term holds net cart-level price reductions; net surcharges
  surface on the tax term instead, so gateways never receive negative money.
- The tax and total terms include attribute-declared line taxes, computed
  per line from the gateway-facing rate and the line subtotal, so the
  overrides match what the gateway charges for the yielded lines.
  `getCheckoutAttributeTax()` exposes that attribute-declared portion
  separately from net surcharges in `getCheckoutTax()`.
- The reference is the stored cart id, falling back to `identifier:instance`.
- The cart must contain at least one item; gateways reject empty checkouts.

## Working with Conditions

### Simple Conditions

```php
// Add a discount
Cart::addDiscount('10OFF', '-10%');
Cart::addDiscount('Summer Sale', '-500'); // $5.00 off

// Add a fee
Cart::addFee('Service Fee', '+250'); // $2.50

// Add tax
Cart::addTax('VAT', '+7%');

// Add shipping
Cart::addShipping(
    name: 'Standard Shipping',
    value: 599, // $5.99
    method: 'standard'
);
```

### Managing Conditions

Changes to metadata and conditions invalidate cached totals. On the next calculation, provider conditions sync before dynamic rules run. When registering factory rules, pass the rule parameters directly as metadata or under `context`. Restored rules receive those parameters under a single `context` key. Calling `clearDynamicConditions()` removes matching applied cart and item conditions as well as their definitions.

```php
// Get all conditions
$conditions = Cart::getConditions();

// Get specific condition
$discount = Cart::getCondition('10OFF');

// Get conditions by type
$taxes = Cart::getConditionsByType('tax');

// Remove condition
Cart::removeCondition('10OFF');

// Remove by type
Cart::removeConditionsByType('discount');

// Clear all conditions
Cart::clearConditions();
```

> Provider-managed conditions (from vouchers, affiliates, shipping, etc.) are synced automatically
> when conditions are read. Avoid manually mutating those conditions; use the provider APIs instead.

## Cart Snapshot Contract

Use `Cart::content()` (or `Cart::getContent()`) to capture the base normalized snapshot of the cart state. Checkout sessions augment it with `item_count`, `totals`, and `captured_at`, then store it as `cart_snapshot`.

```json
{
    "id": "uuid",
    "identifier": "guest-session-id-or-user-id",
    "instance": "default",
    "version": 1,
    "metadata": {},
    "items": [
        {
            "id": "SKU-001",
            "name": "Product Name",
            "price": 4999,
            "quantity": 2,
            "attributes": {
                "weight": 250,
                "dimensions": {"length": 20, "width": 10, "height": 5}
            },
            "conditions": [],
            "associated_model": {
                "class": "App\\Models\\Product",
                "id": "uuid"
            }
        }
    ],
    "conditions": [],
    "subtotal": 9998,
    "total": 9998,
    "quantity": 2,
    "count": 1,
    "item_count": 1,
    "totals": {
        "subtotal": 9998,
        "total": 9998,
        "subtotal_without_conditions": 9998
    },
    "is_empty": false,
    "captured_at": "2026-01-28T10:00:00+00:00",
    "created_at": "2026-01-28T10:00:00+00:00",
    "updated_at": "2026-01-28T10:00:00+00:00"
}
```

Notes:
- `price` and totals are stored in the smallest currency unit (cents).
- String prices: integers are minor units (`'999'` is 999 minor); decimals are major units (`'9.99'` is 999 minor). Thousand separators always imply major units (`'1,000'` is 100000 minor, same as `'1,000.00'`).
- `attributes.weight` is in grams when provided.
- `item_count` mirrors `count` (unique line items); `quantity` reflects total quantity.
- `associated_model` is populated when cart items are linked to Eloquent models.

## Working with Metadata

```php
// Set metadata
Cart::setMetadata('customer_id', 12345);
Cart::setMetadata('coupon_code', 'SAVE10');

// Set multiple at once
Cart::setMetadataBatch([
    'shipping_address_id' => 789,
    'billing_address_id' => 789,
]);

// Get metadata
$customerId = Cart::getMetadata('customer_id');
$coupon = Cart::getMetadata('coupon_code', 'default');

// Get all metadata
$allMeta = Cart::getAllMetadata();

// Check existence
if (Cart::hasMetadata('customer_id')) {
    // ...
}

// Remove metadata
Cart::removeMetadata('coupon_code');

// Clear all metadata
Cart::clearMetadata();
```

## Cart Instances

Use multiple carts for different purposes:

```php
use AIArmada\Cart\Facades\Cart;

// Default cart
Cart::add('SKU-001', 'Product', 999, 1);

// Wishlist
Cart::getCartInstance('wishlist')->add('SKU-002', 'Wishlist Item', 1999, 1);

// Compare list
Cart::getCartInstance('compare')->add('SKU-003', 'Compare Item', 2999, 1);

// Get current instance name
$name = Cart::instance(); // 'default'

// Switch back to default
Cart::setInstance('default');
```

## Cart Content

### Get Full Cart Content

```php
$content = Cart::content();

// Returns:
[
    'id' => 'uuid-here',
    'identifier' => '12345',
    'instance' => 'default',
    'version' => 3,
    'metadata' => [...],
    'items' => [...],
    'conditions' => [...],
    'subtotal' => 9999,
    'total' => 8999,
    'quantity' => 5,
    'count' => 3,
    'is_empty' => false,
    'created_at' => '2024-01-15T10:30:00+00:00',
    'updated_at' => '2024-01-15T10:35:00+00:00',
]
```

### Convert to Array

```php
$array = Cart::toArray(); // Same as content()
```

## Cart Item Properties

```php
$item = Cart::get('SKU-001');

// Basic properties
$item->id;       // 'SKU-001'
$item->name;     // 'Product Name'
$item->price;    // 2999 (cents)
$item->quantity; // 1

// Attributes
$item->attributes->get('size'); // 'L'
$item->attributes->has('color'); // true
$item->attributes->all(); // ['size' => 'L', 'color' => 'blue']

// Calculated values
$item->getRawSubtotal(); // price * quantity in cents
$item->getSubtotal(); // Money object

// Associated model (if set)
$item->getAssociatedModel(); // Eloquent model or null
```

## Cart Migration

The package provides Actions for guest-to-user cart migration with configurable
merge strategies.

Migration result itemsMerged is the sum of guest item quantities, not the number
of distinct line items. Login handling discovers every guest cart instance and
aggregates that quantity across instances. A login with no discoverable
instances still attempts the default instance.

User IDs use the repository's scalar key contract: integers and UUID strings
are both accepted and preserved byte-for-byte, so a UUID user key migrates to
its exact cart identifier. A user without a usable ID fails clearly — it never
inherits the guest session or a truncated numeric identity.

### Direct Migration

```php
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateGuestCartToUserAction;

$action = app(MigrateGuestCartToUserAction::class);

$action->execute(
    userId: 123,
    instance: 'default',
    sessionId: 'session-abc'
);
```

### Login-Bound Migration

`MigrateCartOnLoginAction::execute()` requires the guest session ID. When
`$sessionId` is `null` or an empty string it returns early with
`['success' => false, 'itemsMerged' => 0, 'message' => 'No guest session to migrate']`.

The session ID must be captured **before** auth regenerates the session —
`CartServiceProvider` does that on the `Attempting` event and hands the captured
ID to the `Login` listener.

```php
use AIArmada\Cart\Features\GuestMigration\Actions\MigrateCartOnLoginAction;

$action = app(MigrateCartOnLoginAction::class);

// The session ID is required.
$result = $action->execute(user: $user, instance: 'default', sessionId: 'session-abc');

$result['success'];      // bool
$result['itemsMerged'];  // int — sum of guest quantities migrated
$result['message'];      // string
```

### Merge Strategy

Cart migration uses `CartMergeStrategyInterface` to resolve quantity conflicts when the guest and user carts share items.

Configure the default strategy in `config/cart.php`:

```php
'migration' => [
    'merge_strategy' => 'add_quantities',
],
```

Available strategies:

| Name | Behavior |
|------|----------|
| `add_quantities` | Sums guest and user quantities (default) |
| `keep_highest_quantity` | Keeps the higher of the two |
| `keep_user_cart` | Preserves the user's existing quantity |
| `replace_with_guest` | Overwrites with the guest quantity |

Apply a custom strategy at runtime:

```php
$action = app(MigrateGuestCartToUserAction::class);
$action = $action->withMergeStrategy(
    new class implements \AIArmada\Cart\Contracts\CartMergeStrategyInterface {
        public function resolveConflict(int $userQuantity, int $guestQuantity): int
        {
            return $userQuantity + $guestQuantity;
        }
    }
);
$action->execute(userId: 123, instance: 'default', sessionId: 'session-abc');
```

Or register globally via the registry:

```php
use AIArmada\Cart\Features\GuestMigration\Services\CartMergeStrategyRegistry;

$registry = app(CartMergeStrategyRegistry::class);
$registry->register($yourHandler, 'my-strategy');

// Then reference in config:
// 'migration' => ['merge_strategy' => 'my-strategy'],
```

## Console commands

| Command | Purpose |
|---------|---------|
| `cart:clear-abandoned` | Clear or mark abandoned carts and cart snapshots |

Key options for `cart:clear-abandoned`:

| Option | Default | Purpose |
|--------|---------|---------|
| `--days=` | `7` | Age in days before a cart is considered abandoned |
| `--expired` | off | Only clear carts past their `expires_at` timestamp |
| `--mark-only` | off | Mark abandoned snapshots without clearing live carts |
| `--minutes=` | `cart.snapshots.abandonment_detection_minutes` (30) | Inactivity window used by `--mark-only` |
| `--delete` | off | Physically delete carts that already have `abandoned_at` set |
| `--dry-run` | off | Report what would change without writing |
| `--all-owners` | off | Process every owner when no owner context is resolved |
| `--confirm-all-owners` | off | Required with `--all-owners --mark-only` to mutate snapshots |
| `--max-affected=` | `1000` | Refuse to mark more snapshots than this in one run |
| `--force-threshold` | off | Allow marking above `--max-affected` |
| `--strict-owner-tuples` | off | Abort on malformed owner tuples instead of skipping |
| `--batch-size=` | `1000` | Records processed per batch |

> **warning**
> When `cart.owner.enabled` is `true` and no owner context is resolved, the
> command fails unless `--all-owners` is passed. `--mark-only` additionally
> requires `--confirm-all-owners`, so run `--dry-run` first.
>
> Multi-owner runs take one cutoff for the whole run. Live-cart cleanup uses
> keyset batches: rows that no longer match the delete predicate are kept while
> later batches continue. With `cart.owner.enabled` disabled, cleanup applies
> no owner predicate.

