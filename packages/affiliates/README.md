# AIArmada Affiliates

Affiliate attribution, referral tracking, and commission workflows for Laravel commerce teams. The package ships with first-class hooks for **aiarmada/cart** and **aiarmada/vouchers**, but remains completely independent – you can store affiliate programs, manage payouts, and expose APIs without installing other commerce packages.

## Highlights

- 🧾 **Programs & Partners** – Model affiliate partners with commission policies, voucher links, metadata, and optional owner scoping for multi-tenant platforms.
- 🎯 **Attribution Graph** – Persist cart-level attribution records (cart identifier + instance) with UTM context, device data, and voucher links.
- 💰 **Commission Engine** – Basis-point and fixed-fee calculations powered by configurable defaults and overridable services.
- 🧩 **Composable Integrations** – Drop-in Cart + Voucher bridges automatically attach affiliates the moment a code or voucher is applied.
- 🍪 **Visit Cookies** – Optional middleware captures affiliate clicks before a cart exists, keeping referrals alive across sessions.
- 📡 **Events Everywhere** – `AffiliateAttributed` and `AffiliateConversionRecorded` events make automation straightforward.
- ↩️ **Reversals** – Refunds and chargebacks mark the conversion reversed and post a negated companion, keeping sum-based readers correct.
- 🔌 **Merchant Seams** – `MerchantLedger`, `MerchantIdentity`, and `MerchantCatalog` contracts let marketplaces post, recognize, and mirror without the engine naming them.

## Installation

```bash
composer require aiarmada/affiliates
php artisan vendor:publish --tag=affiliates-config
php artisan vendor:publish --tag=affiliates-migrations
php artisan migrate
```

### Optional integrations

| Package | Outcome |
| --- | --- |
| `aiarmada/cart` | Attaches affiliates from cart identity, persists discount conditions, and records conversions through cart-aware actions. |
| `aiarmada/vouchers` | Reads voucher metadata to auto-attach affiliates, enabling voucher-driven referral programs. |
| `aiarmada/filament-affiliates` | Filament plugin for operating affiliate programs, approvals, and analytics. |

Both integrations are lazy – the service provider detects presence via `class_exists` ensuring you can run affiliates inside bespoke apps or headless APIs.

## Core Concepts

| Model | Purpose |
| --- | --- |
| `Affiliate` | Canonical partner/program definition with status, commission policy, voucher hints, and optional owner scoping. |
| `AffiliateAttribution` | Represents a cart-level session that originated from an affiliate. Stores cart identifier, instance, UTM context, voucher code, agent data, and timestamps. |
| `AffiliateConversion` | A recorded commercial event linked to an affiliate (order, subscription, invoice, etc.) complete with commission totals and payout status. |

### Cart helpers

When `aiarmada/cart` is present, attach affiliates and record conversions through the cart-aware actions:

```php
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;

app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, [
    'utm_source' => 'newsletter',
    'landing_url' => url()->current(),
]);

app(CartConversionRecording::class)->record($cart, [
    'external_reference' => 'SO-100234',
    'subtotal' => $order->subtotal_minor, // optional
    'total' => $order->total_minor,
]);
```

Attribution is stored in normalized affiliate tables keyed by the cart identifier and
instance; cart metadata is not used as an attribution store.

### Voucher bridge

Attach metadata to vouchers and the package will automatically hydrate the cart the moment a voucher is applied:

```php
$voucher->metadata = [
    'affiliate_code' => 'AIARMADA42',
];
```

The `AttachAffiliateFromVoucher` listener handles validation, owner scoping, and persistence so staff can run co-branded campaigns without touching application code.

Set `default_voucher_code` on an affiliate and the listener will fall back to it when no explicit metadata is present (configurable via `affiliates.integrations.vouchers.match_default_voucher_code`).

### Cookie tracking middleware

Activate the `TrackAffiliateCookie` middleware (auto-registered in the `web` group by default) to capture affiliate visits before a cart exists. The middleware:

1. Looks for query parameters such as `aff`, `affiliate`, `ref`, or `referral`.
2. Drops a configurable cookie (defaults to `affiliate_session`).
3. Persists an `AffiliateAttribution` row with UTM metadata, referrer, and device data.
4. Automatically hydrates the cart once the customer starts shopping, ensuring conversions are linked even if the voucher field was never touched.

Tweak behaviour via `config/affiliates.php`:

```php
'cookies' => [
    'enabled' => true,
    'name' => 'affiliate_session',
    'ttl_minutes' => 60 * 24 * 30,
    'query_parameters' => ['aff', 'affiliate', 'ref', 'referral'],
    'require_consent' => false,
    'consent_cookie' => 'affiliate_consent',
    'auto_register_middleware' => true,
    'respect_dnt' => false,
],
```

Disable auto-registration or alias the middleware manually using the `affiliates.cookie` key if you need to scope tracking to custom route groups or consent flows.

Rate limiting and consent

- IP rate limits for attribution capture (`tracking.ip_rate_limit.*`).
- Self-referral blocking when the current owner matches the affiliate owner.
- Consent gate via `cookies.require_consent` with a configurable consent cookie name.

Payout batches

Use `Features/Payouts/Api/PayoutAdministration` to manage payout batches for exports or provider handoff. Conversions are linked via `affiliate_payout_id`, and payout records store aggregate totals and schedule/paid timestamps.
Multi-level uplines are supported via `parent_affiliate_id` on affiliates and `payouts.multi_level.*` config to define commission shares per level.

Webhook + link utilities

- Optional webhooks for attribution/conversion payloads (`events.dispatch_webhooks` + `webhooks.*` endpoints/headers).
- Permanent short and branded campaign links through `aiarmada/links`, with public affiliate handles and optional row-level expiry.

## Configuration

Key options exposed via `config/affiliates.php`:

- Table names are canonical logical names declared by each model (`affiliates`, `affiliate_conversions`, …); physical prefixes come from the database connection, not package config.
- `owner` – plug in a resolver to scope queries per marketplace merchant.
- `integrations.vouchers` – attach affiliates from the voucher's native `affiliate_id` or its configured default voucher code.
- `tracking.block_self_referral` – prevent owners/tenants from crediting their own affiliate code when they are the active owner.
- `cookies.require_consent` / `cookies.consent_cookie` – gate tracking behind explicit consent.
- `commissions` – default currency, rounding, and approval behaviour.

## Events

- `AffiliateAttributed` – fired after a cart is successfully attributed. Includes affiliate + attribution DTOs.
- `AffiliateConversionRecorded` – emitted whenever a conversion row is created. Perfect for payouts or Slack alerts.

Both events are broadcast through Laravel’s dispatcher and can be toggled via config.

## Testing

```bash
composer test -- --group=affiliates
```

> The package ships with unit coverage for the commission calculator and attribution manager. Extend the Pest suite inside `packages/affiliates/tests` for your application specifics.

## License

Released under the [MIT license](../../LICENSE).


### Creative media cleanup

Creative replacements and deletions persist detached-file cleanup records in the same database transaction. A post-commit attempt removes the files; failed attempts remain available for retry. Register the command in the application's scheduler for recovery after storage or worker failures:

```php
Schedule::command('affiliates:retry-creative-cleanup --limit=100')->everyFiveMinutes()->withoutOverlapping();
```

The command also runs manually and exits unsuccessfully if any attempted cleanup fails. Keep the media model, disk and path-generator configuration stable while cleanup records are outstanding.
