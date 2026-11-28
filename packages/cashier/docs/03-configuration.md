---
title: Configuration
---

# Configuration

`aiarmada/cashier` publishes `config/cashier.php` as the unified billing layer for gateway selection,
currency defaults, and optional cart integration.

## Configuration file

Publish the config when you need to review or customize the defaults:

```bash
php artisan vendor:publish --tag=cashier-config
```

## Defaults

These keys control the package-wide billing defaults:

| Key | Purpose |
| --- | --- |
| `models.billable` | Billable model class used by the wrapper layer |
| `default` | Default gateway alias, usually `stripe` or `chip` |
| `currency` | Shared fallback currency |
| `locale` | Shared locale for presentation helpers |

When `models.billable` is empty, Cashier falls back to
`auth.providers.users.model` at runtime. The resolved class must be an Eloquent model; owner
scoping additionally requires that model to expose an owner tuple (see below).

## Owner scoping

Cashier resolves the effective owner mode from three sources:

1. `commerce-support.owner.enabled`, the application-wide owner switch.
2. The configured billable model's own `ownerScopeConfig()`, including the default tuple supplied
   by `HasOwner` when the model does not define a custom config.
3. A per-gateway `cashier.gateways.<gateway>.model` override and that model's own
   `ownerScopeConfig()`.

Owner mode is enabled when any source is enabled. A gateway model override can select a different
billable model, but it cannot disable an owner boundary enforced by the configured billable model.
Custom `ownerTypeColumn` and `ownerIdColumn` values from the model config are preserved, including
for overrides that inherit the configured tuple columns. When owner mode is enabled, Cashier
requires a resolved owner or an explicit global context. Missing context fails closed for reads
and throws for writes; `OwnerContext::withOwner(null, ...)` selects global-only records.

Ownership is proven from the persisted raw owner tuple, not from in-memory attributes or model key
equality. Unsaved models, empty identifiers, half tuples, and billables without a usable tuple are
rejected. The only owner-as-subject exception is a model that has no owner tuple at all and whose
persisted class and key exactly match the resolved owner. When both sources are disabled, Cashier
keeps single-tenant reads and writes functional without owner filtering.

Gateway lookups and refunds use the same per-gateway decision. In owner mode, a gateway customer
or linked CHIP billable must resolve to the configured owner (or to a global row in explicit global
context); provider mutations are rejected before they are sent.

## Subscription plans and pricing

The subscription creation form lists only explicitly configured plans from
`cashier.gateways.<gateway>.plans`. Plan labels are configuration, not a remote price catalog;
Cashier does not call Stripe or CHIP to discover prices for the form. Stripe's vendor schema
stores the bounded `stripe_price` identifier (and subscription item amounts on the vendor item
table), so a full price object is never stored locally. Eager-load subscription items when you
need amounts; a missing item relation is reported as zero rather than triggering a remote
lookup per subscription.

Currency codes are trimmed and uppercased for display and aggregation. When a subscription
has no usable provider currency, the gateway currency override is used first, then
`cashier.currency` (default `MYR`). An empty result never becomes an empty currency code.

## Billing limits

| Key | Purpose |
| --- | --- |
| `billing.max_amount_minor` | Upper bound for a single charge, refund, or capture in minor units (default 100,000,000) |

`RefundPayment`, CHIP capture callers, and the built-in gateways reject amounts above this
bound before calling the provider. CHIP captures also reject amounts above the authorized
purchase total.

## Credentials and gateways

The `gateways` section keeps the gateway aliases and the credentials the wrapper layer needs to
resolve them:

| Key | Purpose |
| --- | --- |
| `gateways.stripe.driver` | Gateway driver name for Stripe |
| `gateways.stripe.webhook_secret` | Stripe webhook signing secret |
| `gateways.stripe.currency` | Stripe-specific currency override |
| `gateways.stripe.currency_locale` | Stripe-specific locale override |
| `gateways.chip.driver` | Gateway driver name for CHIP |
| `gateways.chip.brand_id` | CHIP brand identifier |
| `gateways.chip.currency` | CHIP-specific currency override |
| `gateways.chip.currency_locale` | CHIP-specific locale override |

`aiarmada/cashier` does not replace the concrete gateway packages. Stripe still relies on
`laravel/cashier`, and CHIP still relies on `aiarmada/chip` or `aiarmada/cashier-chip` for the
rest of their gateway-specific configuration.

The Stripe client and the gateway health probe use Laravel Cashier’s `cashier.secret` setting,
which reads `STRIPE_SECRET` by default.

## Customer portal

The `portal` section guards the self-hosted billing portal fallback used by gateways without a
hosted portal (CHIP):

| Key | Purpose |
| --- | --- |
| `portal.allowed_panels` | Filament panel IDs that `customerPortalUrl()` may link to |

## Payment operations

The `payment_operations.rate_limiting` section protects mutable gateway calls such as charges,
refunds, and subscription creation on every gateway. Immediate `create()` and deferred `add()`
subscription paths share the same `create_subscription` bucket per gateway and billable; CHIP
subscription charges use their own `charge_subscription` bucket:

| Key | Purpose |
| --- | --- |
| `payment_operations.rate_limiting.enabled` | Enable rate limiting for mutable payment operations |
| `payment_operations.rate_limiting.max_attempts` | Maximum attempts per gateway, operation, and billable/payment subject |
| `payment_operations.rate_limiting.decay_seconds` | Window length in seconds before attempts are released |

## Integrations

The optional `cart` section controls the tight integration with `aiarmada/cart`:

| Key | Purpose |
| --- | --- |
| `cart.enabled` | Enable or disable the cart integration hooks |
| `cart.register_checkout_macro` | Register a checkout macro on the cart manager |
| `cart.metadata_key` | Metadata key used to persist the cart ID |
| `cart.order_id_key` | Metadata key used to persist the order ID |
| `cart.clear_on_success` | Clear the cart after a successful payment |
| `cart.handle_failure` | Run failure handling logic on payment failures |

Inventory reservation behavior is owned by `aiarmada/checkout` and is configured under
`checkout.integrations.inventory` (`enabled`, `reservation_ttl`, `validate_stock`, and
`release_on_failure`). Cashier reads those settings when building a cart checkout and when
releasing allocations after a failed payment.

When inventory allocation is enabled, the cart must have a persisted cart ID before checkout.
Cashier fails before allocating stock or creating the provider checkout when the cart is not
persisted. Non-allocating checkouts can still run without a persisted ID. Payment success then
resolves the persisted cart with `getById()` and commits inventory against that persisted ID,
never against an identifier/instance fallback. Blank `cart.metadata_key` or `cart.order_id_key`
values fall back to `cart_id` and `order_id`.

## Example environment values

```env
CASHIER_MODEL=App\Models\User
CASHIER_GATEWAY=stripe
CASHIER_CURRENCY=MYR
CASHIER_LOCALE=en

CASHIER_STRIPE_CURRENCY=USD
CASHIER_STRIPE_CURRENCY_LOCALE=en_US
STRIPE_SECRET=sk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...

CASHIER_CHIP_CURRENCY=MYR
CASHIER_CHIP_CURRENCY_LOCALE=ms_MY
CHIP_BRAND_ID=your-brand-id
CHIP_COLLECT_API_KEY=your-collect-api-key

CASHIER_CART_ENABLED=true
CASHIER_CART_CHECKOUT_MACRO=true
CASHIER_CART_CLEAR_ON_SUCCESS=true
```

## Related docs

- [Usage](04-usage.md)
- [Subscriptions](05-subscriptions.md)
- [Payments](06-payments.md)
- [Multi-gateway](07-multi-gateway.md)
- [Webhooks](08-webhooks.md)
