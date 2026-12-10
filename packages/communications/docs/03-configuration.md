---
title: Configuration
---

# Configuration

## Database

The package owns fixed logical tables: `communication_batches`, `communication_threads`, `communications`, `communication_recipients`, `communication_contents`, `communication_deliveries`, `communication_attempts`, `communication_events`, `communication_templates`, `communication_template_versions`, `communication_preferences`, `communication_suppressions`, `communication_attachments`, `communication_references`, `communication_tracking_tokens`, `communication_destinations`, and `notification_inboxes`. Configure physical prefixes on the Laravel database connection.

- `communication_destinations` - stores per-recipient channel addresses used by `CommunicationDestinationResolver`
- `notification_inboxes` - stores the inbox rows used by `HasInbox`, `DispatchInboxNotificationAction`, and the inbox Livewire screen

## Defaults

```php
'defaults' => [
    'priority' => 'normal',
    'max_attempts' => 3,
],
```

- `defaults.max_attempts` - delivery attempt budget used when a plan or notification does not specify one

## Planning

```php
'planning' => [
    'max_deliveries' => 500,
],
```

- `planning.max_deliveries` - maximum deliveries accepted by one `PlanCommunicationDeliveriesAction` call

## Tracking

```php
'tracking' => [
    'allowed_hosts' => [],
],
```

- `tracking.allowed_hosts` - when non-empty, tracking token target URLs must use one of these hosts; empty allows any `http(s)` host

## Attachments

```php
'attachments' => [
    'allowed_disks' => null,
    'allowed_mimes' => null,
    'max_size_bytes' => 10485760,
],
```

- `attachments.allowed_disks` - when set, `storage_disk` must be one of these disks
- `attachments.allowed_mimes` - when set, `mime_type` must be one of these values (case-insensitive)
- `attachments.max_size_bytes` - `size_bytes` above this limit is rejected on save

Attachment storage fields are validated server-side on every save:
relative `storage_path` values without traversal, well-formed `type/subtype`
mime values, and non-negative sizes within the configured maximum.

## Features

```php
'features' => [
    'owner' => [
        'enabled' => true,
        'include_global' => false,
        'auto_assign_on_create' => true,
    ],
    'native_capture' => true,
    'auto_capture' => false,
    'auto_capture_allowlist' => [],
    'auto_capture_denylist' => [],
    'auto_capture_families' => [],
    'auto_capture_triggers' => [],
    'auto_capture_ignored_channels' => [],
],
```

- `owner.enabled` - enable owner scoping for tenant-owned records
- `owner.include_global` - include global rows when scoping queries
- `owner.auto_assign_on_create` - auto-fill the current owner on create
- `native_capture` - observe Laravel Notification events
- `auto_capture` - infer communications from native notifications
- `auto_capture_allowlist` - explicitly allow matching notification classes
- `auto_capture_denylist` - exclude matching classes from auto capture
- `auto_capture_families` - optionally restrict opted-in notifications to `NotificationFamily` values
- `auto_capture_triggers` - optionally restrict opted-in notifications to `NotificationTrigger` values
- `auto_capture_ignored_channels` - skip selected notification channels

Consent, preferences, quiet hours and rate limits default to `Drivers\Eligibility\PermissiveEligibilityResolver`. `SuppressionResolver` defaults to `ActiveSuppressionResolver`, which honors active, unexpired, unlifted records for the current owner, destination, channel and applicable category/recipient. Custom bindings implement `resolveConsent()` and `resolveSuppression()`.

## Destinations

Stored in the `communication_destinations` table — see the Database section for the full table map.

- `CommunicationDestination` rows are owner-scoped polymorphic records (`recipient_type` / `recipient_id`) with `channel`, optional `address` / `external_id`, `status`, `is_primary`, and `verified_at`
- The default `DestinationResolver` binding is `CommunicationDestinationResolver`: it prefers an active primary destination for the channel, then falls back to Laravel notifiable routing (`routeNotificationFor` / `routeNotificationFor{Driver}`)
- Bind `AIArmada\Communications\Contracts\DestinationResolver` to `Drivers\Notifications\NotifiableDestinationResolver` (or a custom implementation) if you want notifiable-only resolution without the destinations table

## Preferences

Preference rows support optional scoping beyond channel and category:

| Column | Purpose |
| --- | --- |
| `scope_type` | Logical scope kind (for example event, product, or campaign) |
| `scope_key` | Scope identifier within that kind |

Use these columns when a recipient should opt in or out for a narrower surface than the whole category.

## Inbox

Stored in the `notification_inboxes` table — see the Database section for the full table map. Inbox rows are created by `HasInbox`, `DispatchInboxNotificationAction`, and the inbox Livewire screen.

## Integrations

Optional integrations can be enabled explicitly when the package is installed:

```php
'integrations' => [
    'activitylog' => [
        'enabled' => false,
    ],
    'laravel_auditing' => [
        'enabled' => false,
    ],
],
```

- `activitylog.enabled` - bind the activitylog audit recorder
- `laravel_auditing.enabled` - enable the `AuditableCommunication` trait checks

## HTTP

```php
'http' => [
    'route_prefix' => 'communications',
],
```

## Webhooks

```php
use AIArmada\Communications\EntryPoints\Http\Middleware\VerifyWebhookSignature;

'webhooks' => [
    'middleware' => ['api', 'throttle:communications-webhooks', VerifyWebhookSignature::class],
    'providers' => [
        'provider-name' => [
            'enabled' => true,
            'secret' => env('PROVIDER_WEBHOOK_SECRET'),
            'algorithm' => 'sha256',
            'signature_header' => 'X-Webhook-Signature',
        ],
    ],
    'max_payload_bytes' => 262144,
    'max_payload_depth' => 32,
    'timestamp_header' => 'X-Webhook-Timestamp',
    'timestamp_tolerance_seconds' => 300,
    'rate_limit' => [
        'max_attempts' => 60,
    ],
    'route_name_prefix' => 'communications.webhooks.',
],

The webhook route is named `{route_name_prefix}handle`, so the default route
name is `communications.webhooks.handle` for `route()` URL generation.
```

The default middleware fails closed unless the provider is configured and sends
the configured signature header as the hexadecimal HMAC of the exact numeric
`X-Webhook-Timestamp`, followed by a literal `.` and the raw request body.
For example, `hash_hmac('sha256', $timestamp . '.' . $body, $secret)`.
Replayed timestamps outside the
configured tolerance are rejected before dispatch. Each provider entry accepts
an optional `algorithm` (any `hash_hmac_algos()` value, default `sha256`) and
an optional `signature_header` (default `X-Webhook-Signature`).

Payloads larger than `max_payload_bytes` or nested deeper than
`max_payload_depth` are rejected with `413` before a job is queued.

The default `WebhookOwnerResolver` binding returns `null`. Provider events
applied without a resolved owner derive the delivery's owner scope from the
delivery itself; bind a custom resolver when webhooks must resolve ownership
from provider-specific payload fields. Return a `RecordReference` containing the trusted owner type and ID; the worker rejects explicit references to deleted owners.

## Cache

```php
'cache' => [
    'idempotency_store' => 'array',
    'idempotency_ttl' => 3600,
],
```

- `cache.idempotency_store` - cache store configuration aliased to the literal `communications-idempotency` store used for idempotency locks; defaults to `env('CACHE_STORE', 'array')`

> **warning**
> `Features\Delivery\Actions\IdempotencyLockService` runs through `Cache::store('communications-idempotency')`, which the Delivery feature module aliases to the `cache.idempotency_store` configuration when undefined, so the `array` store only lives for the current process. With the default `array` store, idempotency keys do **not** dedupe across HTTP requests or queue workers. Set `COMMUNICATIONS_IDEMPOTENCY_STORE` to a shared store (`redis`, `database`, `memcached`) whenever idempotency matters.
>
> The lock is a fast-path guard only: `DispatchManagedNotificationAction` and `CommunicationManagerService::notify()` also enforce a durable, owner-scoped unique constraint on `communications.idempotency_key`. Duplicates are still rejected when the cache is flushed, expires, or uses a per-process store; a shared store simply fails faster. `DispatchManagedNotificationAction::handle()` returns the winning communication on a repeat, while `handleUnique()` additionally throws `RuntimeException`.

- `cache.idempotency_ttl` - lifetime of an acquired idempotency lock, in seconds

## Logging

```php
'logging' => [
    'payload_retention_days' => 90,
],
```

Managed notification idempotency locks are isolated by the communication's effective owner (or global scope) and hashed separately from webhook fingerprints. Reusing a key in another tenant does not block dispatch.
