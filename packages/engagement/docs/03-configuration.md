---
title: Configuration
---

## Configuration file

The `config/engagement.php` file controls all Engagement package behavior.

### Database

The package owns ten canonical logical tables: `engagement_follows`, `engagement_bookmarks`, `engagement_bookmark_collections`, `engagement_bookmark_collection_items`, `engagement_responses`, `engagement_reactions`, `engagement_subscriptions`, `engagement_reminders`, `engagement_shares`, `engagement_counters`. Configure physical prefixes on the Laravel database connection. All database JSON columns use PostgreSQL JSONB.

### Defaults

```php
'defaults' => [
    'follow_notification_level' => env('ENGAGEMENT_DEFAULT_FOLLOW_NOTIFICATION_LEVEL', 'all'),
    'response_visibility' => env('ENGAGEMENT_DEFAULT_RESPONSE_VISIBILITY', 'public'),
]
```

- `follow_notification_level`: Controls default notification behavior for new follows (`all`, `highlights`, `none`).
- `response_visibility`: Controls default visibility of responses (`public`, `private`, `connections_only`).

### Owner scoping

```php
'owner' => [
    'enabled' => env('ENGAGEMENT_OWNER_ENABLED', true),
    'include_global' => env('ENGAGEMENT_OWNER_INCLUDE_GLOBAL', false),
    'auto_assign_on_create' => env('ENGAGEMENT_OWNER_AUTO_ASSIGN', true),
]
```

All persisted engagement records use the `commerce-support` owner boundary. Create,
query, and mutate them inside an `OwnerContext`; cross-tenant reads and writes are
blocked by default.

### Reminder

```php
'reminder' => [
    'batch_size' => (int) env('ENGAGEMENT_REMINDER_BATCH_SIZE', 100),
    'claim_ttl' => (int) env('ENGAGEMENT_REMINDER_CLAIM_TTL', 300),
    'max_attempts' => (int) env('ENGAGEMENT_REMINDER_MAX_ATTEMPTS', 3),
    'default_channels' => ['mail', 'database'],
]
```

Controls how many reminders are processed per scheduled run, how long a delivery
claim is held before another worker may recover it, the maximum number of
delivery attempts, and which notification channels to use by default. Reminders
use Laravel Notifications for delivery.

### Notifications

```php
'notifications' => [
    'reminder' => env('ENGAGEMENT_NOTIFICATION_REMINDER_CLASS', EngagementReminderNotification::class),
    'allowed' => [
        EngagementReminderNotification::class,
    ],
]
```

Override the notification class used for reminder delivery. Your custom class must extend the base notification. Any per-reminder `notification_class` (and the configured default) must additionally be listed in `notifications.allowed`, otherwise `setReminder` and the due-reminder dispatch listener reject it with an `InvalidArgumentException`.

### State

```php
'state' => [
    'result_limit' => (int) env('ENGAGEMENT_STATE_RESULT_LIMIT', 100),
]
```

Bounds how many rows `subscriptionsFor()` and `remindersFor()` return. Both methods execute eagerly and return collections; raise the limit if a single actor legitimately holds more active subscriptions or pending reminders.
