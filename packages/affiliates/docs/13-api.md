---
title: Public API
---

# Public API

## Enable API

```php
'api' => [
    'enabled' => env('AFFILIATES_API_ENABLED', false),
    'prefix' => env('AFFILIATES_API_PREFIX', 'api/affiliates'),
    'middleware' => ['api', 'throttle:60,1'],
    'token' => env('AFFILIATES_API_TOKEN'), // required Bearer [REDACTED]
],
```

## Endpoints

- `GET /api/affiliates/{code}/summary`
- `POST /api/affiliates/{code}/links`
- `GET /api/affiliates/{code}/creatives`
- `POST /api/affiliates/{code}/programs/{id}/join`
- `GET /api/affiliates/{code}/programs/{id}/membership`
- `GET /api/affiliates/programs`
- `GET /api/affiliates/programs/{id}/catalog`

## Summary Endpoint

`GET /api/affiliates/{code}/summary` returns the affiliate profile, funnel, UTM split, and totals. Totals convert to `affiliates.currency.default` when conversions span currencies, and null when an exchange rate is missing — `by_currency` always holds the exact legs:

```json
{
  "totals": {
    "commission_minor": 20000,
    "revenue_minor": 200000,
    "conversions": 2,
    "ltv_minor": 100000,
    "currency": "USD",
    "converted": true,
    "by_currency": {
      "USD": {"conversions": 1, "revenue_minor": 100000, "commission_minor": 10000}
    }
  }
}
```

## Link Endpoint

`POST /api/affiliates/{code}/links` accepts subject-aware metadata:

```json
{
  "url": "https://example.com/products/sku-1001",
  "link_style": "branded",
  "link_label": "summer",
  "params": {"utm_campaign": "spring-launch"},
  "subject_type": "product",
  "subject_key": "SKU-1001",
  "subject_instance": "web",
  "subject_title_snapshot": "Pro Plan",
  "subject_metadata": {"category": "subscriptions"}
}
```

Success response:

```json
{
  "id": "uuid",
  "link": "https://example.com/go/saifreviews/summer-k7m4",
  "subject_type": "product",
  "subject_key": "SKU-1001"
}
```

## Owner Context

If owner scoping is enabled and global rows are disabled, API requests require resolved owner context; otherwise, endpoints return `400` with `Owner context required`.

## Program Catalog Endpoint

`GET /api/affiliates/programs/{id}/catalog` returns version `v2`, including
raw program creatives alongside subjects and commission rules. Each creative
contains its merchant ID, type, name, description, nullable absolute
`asset_url`, nullable `destination_url`, dimensions, tracking code, and
metadata. No affiliate-specific HTML is exported. Only active public programs
are readable. See [Program catalog](14-catalog.md) for the required contract.

## Scoped one-time promotion passes

`PromotionCodeAdministration::issuePass($affiliateId, $programId, $scopeReference, $expiresAt)` issues a random opaque token with an explicit future expiry and the same native program and membership checks as ordinary promotion codes. The returned `PromotionPass` is safe to encode as a QR token without embedding affiliate or customer data. Within an authorized owner context, `resolvePass($programId, $scopeReference, $token, $at)` verifies scope, eligibility, expiration and revocation; resolving a token does not record a conversion or consume the pass. The host obtains a `VerifiedPromotionRedemption` from its independent verifier and calls `claimVerifiedRedemption($evidence, $connectionIdentity)` within the commercial transaction. Exactly one event and redemption identity can claim the pass. Canonical external ledger posting must match that claim and reserves the pass to one posting idempotency key. Revocation never clears historical claims. Real merchant/payment verification must still be implemented by the host; a scan alone is not proof of sale.


## Host-registered conversion evidence claims

The Attribution feature provides ConversionEvidenceClaimController for hosts
that need customer, merchant and independent-review HTTP workflows. No claim
routes are automatically exposed. Register its submit, own, scope, show,
history and transition actions inside the host's authenticated, rate-limited
and owner-resolving route group. Use the scope route parameter for the
authorized merchant reference and constrain the claim parameter to UUIDs;
register collection routes before individual claim routes.

Bind ConversionEvidenceClaimAccess to enforce operation-specific access and
separation of claimant, merchant and independent reviewer. Bind
ConversionEvidenceClaimDeadlines to a host policy that authorizes the scope
and returns stable, server-controlled deadlines for each actor and idempotency
reference, including retries after expiry. There is no default deadline policy
and the controller rejects client-supplied response and appeal deadlines.
Claims use opaque evidence references, not receipt uploads. Host-specific
evidence storage, retention, authentication, route registration and notification
delivery remain host responsibilities. Use the after-commit
ConversionEvidenceClaimChanged event for delivery; consumers should deduplicate
by claim ID and version. Corroboration still requires an independently configured
MerchantEventEvidenceVerifier; it never creates a financial obligation.

## Durable claim notification handoff

The claim transaction writes one notification per immutable history event. Hosts
can bind operation-specific ConversionEvidenceClaimAccess permissions for
list_notifications and acknowledge_notification and poll
ConversionEvidenceClaimNotifications::pending($scope, $limit) in an explicitly
resolved owner context. Deliver each record using its stable eventId as the
idempotency key, then acknowledge it with acknowledge($scope, $eventId) only
after the host transport accepts it. An unacknowledged record remains available
for retry, including after process failure. Multiple pollers may receive the
same record; delivery must be idempotent and version-aware. Acknowledgment is
idempotent and never changes claim history or financial state. Notification
records contain no receipt references, amounts or actor identities. The host
owns recipient selection, channel consent, delivery and scheduling; no
notification routes, recipient defaults or real provider are auto-enabled.

For a scheduled or queued worker, bind ConversionEvidenceClaimNotificationTransport
and call ConversionEvidenceClaimNotifications::deliverPending($scope, $limit)
outside the originating claim transaction in an authorized owner/scope context.
The transport must resolve recipients and consent from trusted host records,
use eventId as its durable idempotency key, and return true only when delivery
has been durably accepted (or explicitly suppressed under host policy). False
leaves the record pending and skips subsequent records for that claim in the
current batch; an exception propagates for host retry. The operation requires
both listing and acknowledgment authorization and never acknowledges a failed
transport call. The worker is explicitly scheduled by the host; no provider,
recipient or paid notification is automatically activated.
