---
title: Configuration
---

# Configuration

The package is configured via `config/affiliates.php`. This document reflects the current defaults and the package sections that are actively used by the runtime and companion Filament packages.

## Database

```php
'database' => [
    'table_prefix' => env('AFFILIATES_TABLE_PREFIX', 'affiliate_'),
    'tables' => [
        'affiliates' => 'affiliate_affiliates',
        'attributions' => 'affiliate_attributions',
        'conversions' => 'affiliate_conversions',
        // ... 28 entries
    ],
],
```

| Key | Description |
|-----|-------------|
| `table_prefix` | Prefix for all affiliate tables |
| `tables` | Override individual table names |

> **warning**: `tables.payout_operations` and `tables.webhook_deliveries` are read by their models
> and migrations but are missing from the shipped `tables` map, and they ignore `table_prefix`.
> Setting `AFFILIATES_TABLE_PREFIX` alone will not rename those two tables.

## Defaults

```php
'currency' => [
    'default' => env('AFFILIATES_DEFAULT_CURRENCY', 'MYR'),
    'percentage_scale' => env('AFFILIATES_PERCENTAGE_SCALE', 100),
],
```

| Key | Description |
|-----|-------------|
| `default` | Default ISO 4217 currency code used by affiliate records, widgets, and portal formatting fallbacks |
| `percentage_scale` | Basis points per 1% (100 = 1%) |

## Features / Behavior

```php
'features' => [
    'cart_integration' => [
        'enabled' => env('AFFILIATES_FEATURE_CART_INTEGRATION', true),
    ],
    'voucher_integration' => [
        'enabled' => env('AFFILIATES_FEATURE_VOUCHER_INTEGRATION', true),
    ],
    'commission_tracking' => [
        'enabled' => env('AFFILIATES_FEATURE_COMMISSION_TRACKING', true),
    ],
],
```

`commission_tracking.enabled` is also used by the Filament plugin to hide payout and program surfaces when commission tracking is disabled.

## Notifications

```php
'notifications' => [
    'enabled' => env('AFFILIATES_NOTIFICATIONS_ENABLED', true),
],
```

Managed notifications are dispatched through `aiarmada/communications` when that package is
installed (program joins, conversions). The package is silent when it is absent, regardless of
this flag.

## Multi-Tenancy (Owner Scoping)

```php
'owner' => [
    'enabled' => env('AFFILIATES_OWNER_ENABLED', false),
    'include_global' => env('AFFILIATES_OWNER_INCLUDE_GLOBAL', false),
    'auto_assign_on_create' => env('AFFILIATES_OWNER_AUTO_ASSIGN', true),
],
```

| Key | Description |
|-----|-------------|
| `enabled` | Enable owner-based query scoping |
| `include_global` | Include records with `owner_id = null` in queries |
| `auto_assign_on_create` | Automatically set owner from context on new records |

## Cart Integration

```php
'cart' => [
    'customer_discounts_enabled' => env('AFFILIATES_CUSTOMER_DISCOUNTS_ENABLED', false),
],
```

| Key | Description |
|-----|-------------|
| `customer_discounts_enabled` | Enable affiliate-based customer discounts |

## Cookie Tracking

```php
'cookies' => [
    'enabled' => env('AFFILIATES_COOKIES_ENABLED', true),
    'name' => env('AFFILIATES_COOKIE_NAME', 'affiliate_session'),
    'ttl_minutes' => env('AFFILIATES_COOKIE_TTL_MINUTES', 43200), // 30 days
    'path' => env('AFFILIATES_COOKIE_PATH', '/'),
    'domain' => env('AFFILIATES_COOKIE_DOMAIN'),
    'secure' => env('AFFILIATES_COOKIE_SECURE', true),
    'http_only' => env('AFFILIATES_COOKIE_HTTP_ONLY', true),
    'same_site' => env('AFFILIATES_COOKIE_SAME_SITE', 'lax'),
    'query_parameters' => ['aff', 'affiliate', 'ref', 'referral'],
    'auto_register_middleware' => env('AFFILIATES_COOKIES_AUTO_MIDDLEWARE', true),
    'respect_dnt' => env('AFFILIATES_COOKIES_RESPECT_DNT', false),
    'require_consent' => env('AFFILIATES_COOKIES_REQUIRE_CONSENT', false),
    'consent_cookie' => env('AFFILIATES_COOKIES_CONSENT_COOKIE', 'affiliate_consent'),
],
```

| Key | Description |
|-----|-------------|
| `enabled` | Enable cookie-based tracking |
| `name` | Cookie name for affiliate session |
| `ttl_minutes` | Cookie lifetime in minutes |
| `query_parameters` | URL parameters to check for affiliate codes |
| `auto_register_middleware` | Auto-add middleware to `web` group |
| `respect_dnt` | Honor Do Not Track browser headers |
| `require_consent` | Require the configured consent cookie before tracking. Query and body parameters cannot grant consent. |
| `consent_cookie` | Client-readable consent cookie; its value must explicitly be true (`1`, `true`, `on`, or `yes`) |

## Public Pages

```php
'public_pages' => [
    'enabled' => env('AFFILIATES_PUBLIC_PAGES_ENABLED', true),
    'view_data_key' => env('AFFILIATES_PUBLIC_PAGES_VIEW_DATA_KEY', 'affiliateReferral'),
    'auto_register_middleware' => env('AFFILIATES_PUBLIC_PAGES_AUTO_MIDDLEWARE', true),
    'route' => [
        'enabled' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_ENABLED', true),
        'path' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_PATH', 'r/{affiliateCode}'),
        'name' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_NAME', 'affiliate.referral.entry'),
        'middleware' => ['web'],
        'destination_parameter' => env('AFFILIATES_PUBLIC_REFERRAL_DESTINATION_PARAMETER', 'to'),
        'destinations' => [
            'home' => env('AFFILIATES_PUBLIC_REFERRAL_HOME_PATH', '/'),
            'checkout' => env('AFFILIATES_PUBLIC_REFERRAL_CHECKOUT_PATH', '/checkout'),
        ],
    ],
],
```

| Key | Description |
|-----|-------------|
| `enabled` | Enable package-owned public referral helpers and shared view data |
| `view_data_key` | View variable populated by the public referral middleware / view composer |
| `auto_register_middleware` | Push `HydratePublicAffiliateReferralContext` into the `web` middleware group |
| `route.enabled` | Enable referral suffix capture; no separate route is registered |
| `route.path` | Referral suffix pattern captured by the middleware, default `r/{affiliateCode}` |
| `route.name` | Reserved entry-route name (no route is registered) |
| `route.middleware` | Reserved entry-route middleware stack (no route is registered) |
| `route.destination_parameter` | Query-string key used to choose a configured destination |
| `route.destinations` | Allowed destinations, keyed by public destination name; feeds the referral payload links |

Entry capture is handled by the `CaptureAffiliateReferralFromPath` middleware (alias `affiliates.referral_path`), which is appended to the global middleware stack when `enabled` and `auto_register_middleware` are both true. It runs after the framework's global prerequisites (trusted proxies, maintenance, owner context) but still before routing, so it captures any URL ending in the referral suffix and redirects back to the prefix path. The global `TrackAffiliateCookie` tracker is appended after it, so a successful path redirect short-circuits the tracker instead of overwriting the cookie capture just issued.

## Voucher Integration

```php
'integrations' => [
    'vouchers' => [
        'attach_on_apply' => env('AFFILIATES_ATTACH_ON_VOUCHER', true),
        'match_default_voucher_code' => env('AFFILIATES_MATCH_DEFAULT_VOUCHER', true),
    ],
],
```

| Key | Description |
|-----|-------------|
| `attach_on_apply` | Auto-attach affiliate when voucher applied |
| `match_default_voucher_code` | Match voucher code to affiliate's default voucher |

## Commission Settings

```php
'commissions' => [
    'auto_approve' => env('AFFILIATES_AUTO_APPROVE', false),
    'default_status' => 'pending',
    'default_rate' => env('AFFILIATES_DEFAULT_COMMISSION_RATE', 1000), // 10%
    'minimum_minor' => env('AFFILIATES_MINIMUM_COMMISSION_MINOR', 0),
    'maximum_minor' => env('AFFILIATES_MAXIMUM_COMMISSION_MINOR'),
    'line_pricing' => [
        'enabled' => env('AFFILIATES_LINE_PRICING_ENABLED', true),
        'include_discount' => true,
        'include_tax' => false,
        'include_shipping' => false,
    ],
],
```

| Key | Description |
|-----|-------------|
| `auto_approve` | Automatically approve new conversions |
| `default_status` | Default status for new conversions |
| `default_rate` | Default commission rate in basis points |
| `minimum_minor` | Minimum commission amount (minor units) |
| `maximum_minor` | Maximum commission amount (minor units) |
| `line_pricing.enabled` | Price order commissions from eligible order lines |
| `line_pricing.include_discount` | Subtract line and apportioned order discounts from the basis |
| `line_pricing.include_tax` | Add line tax to the basis |
| `line_pricing.include_shipping` | Add apportioned shipping to the basis |

Program policy versions may override line pricing, maturity, qualification events, and
budget ceilings per program; see the usage guide. Customer attribution consent can be
required or relaxed:

```php
'customer_attribution' => [
    'require_consent' => env('AFFILIATES_CUSTOMER_ATTRIBUTION_REQUIRE_CONSENT', true),
],

Every commission path funnels through `CommissionPricing::clamp()`, so these bounds cannot be bypassed. Zero stays zero: an unearned commission (unmatched rule, zero rate, zero portion) is never lifted to the minimum — the minimum floors earned commissions only.

## Payout Settings

```php
'payouts' => [
    'currency' => env('AFFILIATES_PAYOUT_CURRENCY', env('AFFILIATES_DEFAULT_CURRENCY', 'MYR')),
    'reference_prefix' => env('AFFILIATES_PAYOUT_REF_PREFIX', 'PO-'),
    'minimum_amount' => env('AFFILIATES_PAYOUT_MINIMUM_AMOUNT', 5000),
    'minimum_amounts_by_currency' => [], // per-currency minor-unit floors, e.g. ['USD' => 1000]; falls back to minimum_amount
    'maturity_days' => env('AFFILIATES_PAYOUT_MATURITY_DAYS', 30),
    'reward_award_settlement' => [
        'enabled' => env('AFFILIATES_REWARD_AWARD_SETTLEMENT_ENABLED', true),
    ],
    'multi_level' => [
        'enabled' => env('AFFILIATES_MULTI_LEVEL_ENABLED', true),
        'levels' => [0.1, 0.05], // 10%, 5% of commission to uplines
    ],
    'paypal' => [
        'client_id' => env('AFFILIATES_PAYPAL_CLIENT_ID'),
        'client_secret' => env('AFFILIATES_PAYPAL_CLIENT_SECRET'),
        'sandbox' => env('AFFILIATES_PAYPAL_SANDBOX', true),
    ],
    'stripe' => [
        'secret_key' => env('AFFILIATES_STRIPE_SECRET_KEY'),
    ],
],
```

`payouts.currency` falls back to `AFFILIATES_DEFAULT_CURRENCY`, so the default runtime currency is `MYR` unless you override it.

`minimum_amount` and `minimum_amounts_by_currency` resolve from the `affiliate-payouts` settings group first and fall back to this config when settings are unmigrated. Manage them at runtime through the filament-affiliates Payout Settings page instead of editing config.

Payout creation locks the selected affiliate and refuses every conversion if its purpose is neither unset nor `general`. This purpose check is independent of the payout currency and status, so host-defined non-commercial affiliate profiles cannot receive commercial payouts.

The `reward_award_settlement.enabled` switch is the sole exception for a payout
containing only `reward_award` backing conversions. It defaults to `true` for
consumers that deliberately settle approved rewards. When false, purpose-tagged
affiliates cannot create or complete those payouts. A mixed payout containing
any commercial conversion remains subject to the commercial-purpose gate.

## Security

```php
'security' => [
    'ip_hash_key' => env('AFFILIATES_IP_HASH_KEY'),
],
```

| Key | Description |
|-----|-------------|
| `ip_hash_key` | Secret used for keyed HMAC hashing of stored IP addresses and fraud fingerprints; falls back to `app.key` when unset |

## Tracking Settings

```php
'tracking' => [
    'attribution_ttl_days' => env('AFFILIATES_ATTRIBUTION_TTL_DAYS', 30),
    'max_attributions_per_identifier' => env('AFFILIATES_ATTRIBUTION_MAX', 5),
    'block_self_referral' => env('AFFILIATES_BLOCK_SELF_REFERRAL', true),
    'ip_rate_limit' => [
        'enabled' => env('AFFILIATES_IP_RATE_LIMIT_ENABLED', false),
        'max' => env('AFFILIATES_IP_RATE_LIMIT_MAX', 20),
        'decay_minutes' => env('AFFILIATES_IP_RATE_LIMIT_DECAY', 30),
    ],
    'attribution_model' => env('AFFILIATES_ATTRIBUTION_MODEL', 'last_touch'),
    'fingerprint' => [
        'enabled' => env('AFFILIATES_FINGERPRINT_ENABLED', true),
        'block_duplicates' => env('AFFILIATES_FINGERPRINT_BLOCK_DUPLICATES', false),
        'threshold' => env('AFFILIATES_FINGERPRINT_THRESHOLD', 5),
    ],
],
```

| Key | Description |
|-----|-------------|
| `attribution_ttl_days` | How long programless attributions remain valid; program-bound attributions use the program/policy `cookie_lifetime_days` |
| `attribution_model` | `last_touch`, `first_touch`, or `linear` |
| `block_self_referral` | Prevent affiliates from crediting themselves (default `true`) |

## Fraud Detection

```php
'fraud' => [
    'enabled' => env('AFFILIATES_FRAUD_ENABLED', true),
    'blocking_threshold' => env('AFFILIATES_FRAUD_BLOCK_THRESHOLD', 100),
    'velocity' => [
        'enabled' => env('AFFILIATES_FRAUD_VELOCITY_ENABLED', true),
        'max_clicks_per_hour' => env('AFFILIATES_FRAUD_MAX_CLICKS_HOUR', 100),
        'max_conversions_per_day' => env('AFFILIATES_FRAUD_MAX_CONVERSIONS_DAY', 50),
    ],
    'anomaly' => [
        'geo' => ['enabled' => env('AFFILIATES_FRAUD_GEO_ENABLED', false)],
        'conversion_time' => ['min_seconds' => env('AFFILIATES_FRAUD_MIN_CONVERSION_SECONDS', 5)],
    ],
],
```

## Upline/MLM

```php
'upline' => [
    'enabled' => env('AFFILIATES_UPLINE_ENABLED', true),
    'max_depth' => env('AFFILIATES_UPLINE_MAX_DEPTH', 10),
],
```

> **warning**: `upline.enabled` ships as `true`, so upline commissions are allocated by default.
> Set `AFFILIATES_UPLINE_ENABLED=false` unless you want multi-level payouts.

## Registration & Approval

```php
'registration' => [
    'enabled' => env('AFFILIATES_REGISTRATION_ENABLED', true),
    'approval_mode' => env('AFFILIATES_REGISTRATION_APPROVAL_MODE', 'admin'),
    'default_commission_type' => env('AFFILIATES_REGISTRATION_COMMISSION_TYPE', 'percentage'),
    'default_commission_rate' => env('AFFILIATES_REGISTRATION_COMMISSION_RATE', 1000),
    'open_approval_min_commission_minor' => env('AFFILIATES_OPEN_APPROVAL_MIN_COMMISSION', 0),
],
```

| Approval Mode | Behavior |
|---------------|----------|
| `auto` | Immediately activate new affiliates |
| `open` | Create as pending, auto-activate on the first qualifying conversion (real attribution, above the minimum commission, no unresolved fraud) |
| `admin` | Require manual admin approval |

The mode is read at signup and snapshotted onto each affiliate
(`registration_approval_mode`); changing the setting later only affects
future registrations. The stored mode is immutable. Open-pending affiliates
can be attributed and earn held commission but cannot grant customer
discounts until activated. Affiliate status is checked at payout completion;
disabled affiliates require the creation-time audited override described in
[Payouts](08-payouts.md).

## Events & Webhooks

```php
'events' => [
    'dispatch_attributed' => env('AFFILIATES_EVENT_ATTRIBUTED', true),
    'dispatch_conversion' => env('AFFILIATES_EVENT_CONVERSION', true),
    'dispatch_webhooks' => env('AFFILIATES_EVENT_WEBHOOKS', false),
],

'webhooks' => [
    'signature_secret' => env('AFFILIATES_WEBHOOK_SIGNATURE_SECRET'),
    'endpoints' => [
        'attribution' => explode(',', (string) env('AFFILIATES_WEBHOOKS_ATTRIBUTION', '')),
        'conversion' => explode(',', (string) env('AFFILIATES_WEBHOOKS_CONVERSION', '')),
        'payout' => explode(',', (string) env('AFFILIATES_WEBHOOKS_PAYOUT', '')),
    ],
    'headers' => [
        'X-Affiliates-Signature' => env('AFFILIATES_WEBHOOKS_SIGNATURE'),
    ],
],
```

`signature_secret` signs the outgoing `X-Affiliates-Signature` header; it is separate from the
`headers` value, which carries the literal header value to send.

## Merchant Network SDK

```php
'merchant' => [
    'network_url' => env('AFFILIATE_NETWORK_URL'),
    'prefix' => env('AFFILIATE_NETWORK_PREFIX', 'api/affiliate-network'),
    'site' => env('AFFILIATE_NETWORK_SITE'),
    'token' => env('AFFILIATE_NETWORK_TOKEN'),
    'referral_param' => env('AFFILIATE_NETWORK_REFERRAL_PARAM', 'anl'),
    'session_key' => env('AFFILIATE_NETWORK_SESSION_KEY', 'affiliate_network.link_code'),
    'connect_timeout_seconds' => env('AFFILIATE_NETWORK_CONNECT_TIMEOUT', 3),
    'timeout_seconds' => env('AFFILIATE_NETWORK_TIMEOUT', 8),
],
```

Only needed on merchant stores that sell through an `aiarmada/affiliate-network` marketplace.
`network_url` + `site` + `token` let `NetworkPostbackGateway` report paid orders; `referral_param`
and `session_key` drive `CaptureNetworkReferral` middleware. The client uses
separate connect and total request timeouts.

## Program Catalog

```php
'catalog' => [
    'enabled' => env('AFFILIATES_CATALOG_ENABLED', true),
    'max_subjects' => env('AFFILIATES_CATALOG_MAX_SUBJECTS', 500),
],
```

Read-only snapshot that `aiarmada/affiliate-network` pulls (shared DB) or fetches over HTTP.
`max_subjects` caps subjects returned per program.

## Links

```php
'handles' => ['allow_custom' => true],
'links' => [
    'default_style' => 'short',
    'parameter' => env('AFFILIATES_LINK_PARAM', 'aff'),
    'allowed_hosts' => array_filter(explode(',', (string) env('AFFILIATES_LINK_ALLOWED_HOSTS', ''))),
],
```

| Key | Description |
|-----|-------------|
| `parameter` | Query parameter for direct affiliate referral entry |
| `allowed_hosts` | Hostname allowlist for saved campaign links; empty allows the `app.url` host and its subdomains |

`handles.allow_custom` enables chosen handles at registration and profile update.
When false, the domain rejects custom handle writes and assigns a handle on creation.
`links.default_style` is `short` or `branded`, and each link can override it using
`link_style`. Saved tracking links require the optional `aiarmada/links` package.

## API

```php
'api' => [
    'enabled' => env('AFFILIATES_API_ENABLED', false),
    'prefix' => env('AFFILIATES_API_PREFIX', 'api/affiliates'),
    'middleware' => ['api', 'throttle:60,1'],
    'token' => env('AFFILIATES_API_TOKEN'), // static bearer token, required
],
```

### Link Payload Notes

`POST /api/affiliates/{code}/links` supports subject-aware link metadata:

```json
{
    "url": "https://example.com/products/sku-1001",
    "ttl": 3600,
    "params": {"utm_campaign": "spring-launch"},
    "subject_type": "product",
    "subject_key": "SKU-1001",
    "subject_instance": "web",
    "subject_title_snapshot": "Pro Plan",
    "subject_metadata": {"category": "subscriptions"}
}
```

## Tax

```php
'tax' => [
    'storage_disk' => env('AFFILIATES_TAX_STORAGE_DISK', 'local'),
    '1099_threshold' => env('AFFILIATES_TAX_1099_THRESHOLD', 60000),
    '1099_threshold_currency' => env('AFFILIATES_TAX_1099_THRESHOLD_CURRENCY', 'USD'),
    'payer_info' => [
        'name' => env('AFFILIATES_TAX_PAYER_NAME', env('APP_NAME', 'Laravel')),
        'address' => env('AFFILIATES_TAX_PAYER_ADDRESS', ''),
        'tin' => env('AFFILIATES_TAX_PAYER_TIN', ''),
    ],
],
```

`1099_threshold` is stored in minor units of `1099_threshold_currency` (default `USD`). For example, `60000` represents `$600.00`. Only completed payouts in the threshold currency count toward the threshold and the reported total — converted totals are never blended into a worksheet. Payouts in other currencies are disclosed on the document notes and listed by `TaxDocumentApi::excludedPayoutsForYear()` for manual tax-team review. Bind `AIArmada\Affiliates\Contracts\TaxRecipientProvider` to a trusted host implementation that returns an immutable `TaxRecipientDetails` for the affiliate. Without a recipient the document remains `pending_info`. The default writer renders a genuine private PDF preparation worksheet using Spatie Laravel PDF v2. It is not an official tax form or filing. The default local Browsershot renderer requires Node.js, Puppeteer, and Chromium. Configure `AFFILIATES_TAX_PDF_DRIVER=dompdf` after installing `dompdf/dompdf` if a PHP-only renderer is preferred. Remote PDF drivers are rejected for tax worksheets, and PDF caching is disabled.

## Bonuses

```php
'bonuses' => [
    'top_performer' => [
        'enabled' => env('AFFILIATES_BONUS_TOP_PERFORMER_ENABLED', true),
        'positions' => [1 => 50000, 2 => 25000, 3 => 10000], // minor units
        'min_revenue' => env('AFFILIATES_BONUS_TOP_PERFORMER_MIN_REVENUE_MINOR', 100000),
        'min_revenue_currency' => env('AFFILIATES_BONUS_TOP_PERFORMER_MIN_REVENUE_CURRENCY', 'MYR'),
    ],
    'recruitment' => [
        'enabled' => env('AFFILIATES_BONUS_RECRUITMENT_ENABLED', true),
        'bonus_per_recruit' => env('AFFILIATES_BONUS_RECRUITMENT_PER_RECRUIT_MINOR', 2500),
        'min_recruits' => env('AFFILIATES_BONUS_RECRUITMENT_MIN_RECRUITS', 3),
        'max_bonus' => env('AFFILIATES_BONUS_RECRUITMENT_MAX_MINOR', 25000),
    ],
    'consistency' => [
        'enabled' => env('AFFILIATES_BONUS_CONSISTENCY_ENABLED', true),
        'bonus_amount' => env('AFFILIATES_BONUS_CONSISTENCY_AMOUNT_MINOR', 5000),
        'min_weeks' => env('AFFILIATES_BONUS_CONSISTENCY_MIN_WEEKS', 4),
        'min_conversions_per_week' => env('AFFILIATES_BONUS_CONSISTENCY_MIN_CONVERSIONS_PER_WEEK', 1),
    ],
    'growth' => [
        'enabled' => env('AFFILIATES_BONUS_GROWTH_ENABLED', true),
        'bonus_amount' => env('AFFILIATES_BONUS_GROWTH_AMOUNT_MINOR', 10000),
        'min_growth_percent' => env('AFFILIATES_BONUS_GROWTH_MIN_PERCENT', 25),
        'min_previous_revenue' => env('AFFILIATES_BONUS_GROWTH_MIN_PREVIOUS_REVENUE_MINOR', 50000),
        'min_previous_revenue_currency' => env('AFFILIATES_BONUS_GROWTH_MIN_PREVIOUS_REVENUE_CURRENCY', 'MYR'),
    ],
],
```

The bonus section controls built-in reward programs for top performers, recruiter bonuses, consistency streaks, and growth incentives. Each subsection stores thresholds and payout amounts in minor units.

Bonus values resolve from the `affiliate-bonuses` settings group first and fall back to this config when settings are unmigrated. Manage them at runtime through the filament-affiliates Bonus Settings page instead of editing config. Bonuses calculate and award via `affiliates:award-bonuses` (or the Performance Bonuses page); performance-bonus rule types are intentionally excluded from per-program commission rules because they run globally.

Bonus *payout* amounts (`positions`, `bonus_per_recruit`, `max_bonus`, `bonus_amount`) are credited in each affiliate's own balance currency and are never converted. Bonus *thresholds* carry an explicit currency instead: `top_performer.min_revenue_currency` and `growth.min_previous_revenue_currency` (both default to the package default currency), and revenue is measured in that currency before comparing. The same rule holds everywhere else: volume tiers, program tiers, and ranks store their own `currency`, program eligibility rules accept `min_revenue_currency`, and payout minimums resolve per currency via `minimum_amounts_by_currency`.

### Approved financial revenue valuation

The reporting-only Commerce Support rate table is never financial authority. Same-currency qualification needs no rate. To enable cross-currency volume tiers, eligibility, rank metrics and bonuses, the host must bind `AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider`. Its `rate(string $from, string $to, DateTimeInterface $asOf, ?RecordReference $owner): ?string` returns an approved, positive decimal major-unit rate (not a float) or null. It must resolve immutable evidence effective at the supplied instant under the supplied exact owner reference (null only for global or unscoped operation), with no live network I/O, mutable current-rate fallback or implicit cross-owner fallback. Accepted commission schedules remain immutable. A provider is not registered by default. Without complete evidence, eligibility denies the affected decision and financial pricing, rank changes and bonus calculations defer via `FinancialValuationUnavailable`; no partial revenue, zero fallback or replacement award is permitted. Round each currency leg half away from zero in target minor units, then checked-sum. Existing host installations must explicitly supply approved rate evidence before enabling cross-currency financial decisions; reporting rates remain available for display only.
