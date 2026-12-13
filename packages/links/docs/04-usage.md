---
title: Usage
---

# Usage

## Creating links

```php
use AIArmada\Links\Actions\CreateLink;

$link = CreateLink::run([
    'name' => 'Camera deal',
    'slug' => 'camera-deal', // optional: auto-generated when omitted
    'destination_url' => 'https://merchant.example/products/camera?aff_id=you',
    'utm_defaults' => [
        'utm_source' => 'newsletter',
        'utm_medium' => 'email',
    ],
    'max_clicks' => 1000, // optional
    'expires_at' => '2026-12-31 23:59:59', // optional
]);

$link->cloakedUrl(); // https://your-app.test/go/camera-deal
```

Slugs are globally unique, `alpha_dash`, at least 3 characters, and cannot use reserved words. The uniqueness check uses the resolved `Link` connection and table, so remapped tables and connections are honoured. Destinations must be valid URLs, `https` by default, without embedded credentials.

`DeleteLink` locks the link in the current owner scope and deletes it and its click rows in one transaction. For direct model deletion, call `$link->deleteOrFail()` to include click cleanup in the transaction. When owner scoping is enabled, `DeleteLinkForSubject` requires a current owner or explicit global context. It treats links outside that scope as absent and refuses a visible link whose subject does not match.

## Managing links

```php
use AIArmada\Links\Actions\DeactivateLink;
use AIArmada\Links\Actions\ReactivateLink;
use AIArmada\Links\Actions\UpdateLink;

UpdateLink::run($link, ['destination_url' => 'https://merchant.example/new-camera']);
DeactivateLink::run($link); // cloaked URL starts returning 410
ReactivateLink::run($link);
```

Deactivation uses a `deactivated_at` toggle timestamp; expiry uses `expires_at`; click limits use `max_clicks` against human clicks.

## The redirect

`GET /go/{slug}` resolves the link, records a click, merges parameters, and redirects:

- The link's `parameters` always win, so request query strings can never spoof them.
- Incoming `?utm_*` query parameters override the destination’s matching parameters and defaults. The `utm_` prefix is matched case-insensitively; the remaining key must contain only ASCII letters, digits, or underscores. Keys retain their spelling, are at most 100 characters long, and values must be non-empty strings of at most 500 characters. Arrays and malformed keys or values are ignored.
- Incoming ad click IDs (`gclid`, `fbclid`, `msclkid`, `ttclid`, and friends) pass through untouched.
- The destination's own query parameters are preserved byte-for-byte unless an incoming or baked parameter overrides that key. Repeated keys and encoded characters in untouched parameters remain intact.
- The link's `utm_defaults` fill any remaining gaps.

For example, `/go/camera-deal?utm_creative=hero-video&utm_audience=lookalike` forwards both custom UTMs to the merchant. Baked `parameters` still override incoming values for the same key. The `utm_defaults` field and click-record UTM columns continue to use the five standard UTMs.

Precedence is baked parameters, then incoming UTMs, then the destination’s existing parameters, then defaults that fill missing values.

Any other incoming query parameter is dropped: it is neither forwarded nor stored.

Unknown slugs return `404`. Deactivated, expired, limit-reached, or gate-blocked links return `410`. If click recording fails, the failure is reported and the link is reloaded before redirecting. A changed identity or signature requirement prevents redirecting; deactivated or expired links and consumer gates are rechecked. Links with click limits, or links whose availability cannot be checked, fail closed with `503`.

Add rate limiting through `routing.middleware` when the redirect route is public (for example `['web', 'throttle:120,1']`).

## Recording clicks manually

Useful for emails or pages that link directly at the destination but should still count:

```php
use AIArmada\Links\Actions\RecordLinkClick;

RecordLinkClick::run($link, [
    'ip_address' => '203.0.113.10',
    'user_agent' => '...',
    'referrer' => 'https://newsletter.example/may',
    'utm_source' => 'newsletter',
    'properties' => ['campaign_id' => 'may-launch'],
]);
```

Missing values fall back to the current HTTP request when available. Returns `null` for bot visits when bot recording is disabled.

## Listening from other packages

Every lifecycle transition fires a domain event. Third-party integrations should listen, never query across the boundary:

```php
use AIArmada\Links\Events\LinkClicked;
use Illuminate\Support\Facades\Event;

Event::listen(LinkClicked::class, SendClickToAnalytics::class);
```

| Event | Fired when |
|---|---|
| `LinkCreated` / `LinkUpdated` | Link saved via actions. |
| `LinkDeactivated` / `LinkReactivated` | Lifecycle toggled (idempotent, no duplicate events). |
| `LinkClickRecorded` | Click and counters persisted inside the source transaction (carries both `Link` and `LinkClick`). Signals optionally records a consented `link.clicked` observation on the shared database connection. |
| `LinkClicked` | Click persisted, emitted after the source action's inner transaction; existing business consumers receive both models. |
| `LinkExpired` | Redirect attempted on an expired link. May fire repeatedly; listeners should dedupe. |
| `LinkClickLimitReached` | Redirect attempted on a maxed-out link. May fire repeatedly; listeners should dedupe. |

## Swapping implementations

Slug generation, bot detection, user-agent parsing, and redirect policy sit behind contracts:

```php
use AIArmada\Links\Contracts\BotDetectorInterface;

app()->bind(BotDetectorInterface::class, MyBotDetector::class);
```

## Consumer seams

Packages with their own domain objects (offers, campaigns) attach them as the link `subject`; clicks inherit it, and `forSubject($model)` scopes query both tables. Subject identity is frozen at creation: `UpdateLink` refuses a payload that changes `subject_type` or `subject_id`.

```php
CreateLink::run([
    'name' => 'Spring offer / AFF-1',
    'destination_url' => 'https://merchant.example/spring',
    'subject_type' => $offerLink->getMorphClass(),
    'subject_id' => (string) $offerLink->getKey(),
    'parameters' => ['anl' => $slug],
    'require_signature' => true,
]);
```

Redirect policy plugs in through `LinkGateInterface`: return a machine-readable reason to block with `410` plus a `LinkBlocked` event, or `null` to allow:

```php
use AIArmada\Links\Contracts\LinkGateInterface;
use AIArmada\Links\Data\LinkGateContext;

final class OfferLinkGate implements LinkGateInterface
{
    public function blockedReason(LinkGateContext $link): ?string
    {
        // Load the subject, check offer/site/approval state...
        return $blocked ? 'offer_inactive' : null;
    }
}
```

Signed URLs come from `GenerateLinkUrl`, which returns a plain cloaked URL unless the link requires a signature (TTL from `routing.signature_ttl_minutes`). Unsigned, tampered, or expired hits on signed links return `403` and record nothing.

## Multi-tenancy

Wrap management calls in explicit owner context:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

OwnerContext::withOwner($team, fn () => CreateLink::run([...]));
```

The public redirect route resolves slugs without owner context (slugs are global), then records the click under the link's own owner. See the [owner rules](../../commerce-support/docs/01-overview.md) for details.

## Pruning old clicks

```bash
php artisan links:prune-clicks
php artisan links:prune-clicks --days=90
```

## Read next

- [Troubleshooting](99-troubleshooting.md)


## Public short and branded links

```php
use AIArmada\Links\Actions\CreatePublicLink;
use AIArmada\Links\Actions\GenerateLinkUrl;

$short = CreatePublicLink::run([
    'name' => 'Summer',
    'destination_url' => 'https://merchant.example/summer',
]);
$branded = CreatePublicLink::run([
    'name' => 'Summer',
    'destination_url' => 'https://merchant.example/summer',
], 'branded', 'saifreviews', 'summer');

GenerateLinkUrl::run($short);   // /go/{token}
GenerateLinkUrl::run($branded); // /go/saifreviews/summer-{token}
```

The slug remains globally unique. `slug_prefix` stores the normalized public
handle at issuance; it never reads a profile during URL generation or redirect.
Both path segments must match the saved row. A branded link does not also resolve
through the short route, and an arbitrary prefix cannot be added to a short link.
Public links have no signature or automatic expiry; explicit `expires_at`,
`max_clicks`, and deactivation still apply.

Consumer gates register implementations of `LinkGateInterface` with the container
tag `LinkGateInterface::class`. The default gate evaluates every registered gate,
so multiple installed integrations retain their own deactivation checks. A host
that overrides the gate binding owns the complete gate policy.
