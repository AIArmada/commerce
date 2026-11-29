---
title: Troubleshooting
---

# Troubleshooting

## Common Issues

### Legacy namespaces and persisted polymorphic types

This release is a breaking Modular Dune reorganization. Update imports before
deploying:

| What you used | Use now |
|---|---|
| `AIArmada\Ticketing\Models\TicketType*` | `AIArmada\Ticketing\Features\TicketTypes\Models\*` |
| `AIArmada\Ticketing\Models\Pass*` | `AIArmada\Ticketing\Features\Passes\Models\*` |
| `AIArmada\Ticketing\Actions\EnsureTicketTypeAction`, `AddTicketTypeToCartAction`, `AutoAddRequiredTicketBundlesAction`, `ExpandTicketTypeComponentsAction` | `AIArmada\Ticketing\Features\TicketTypes\Actions\*` |
| `AIArmada\Ticketing\Actions\IssuePassesAction`, `BulkTransferPassesAction`, `TransferPassToHolderAction`, `RevokePassAction` | `AIArmada\Ticketing\Features\Passes\Actions\*` |
| `AIArmada\Ticketing\Jobs\BulkSendTransferNotificationsJob` | `AIArmada\Ticketing\Features\Passes\EntryPoints\Jobs\BulkSendTransferNotificationsJob` |
| `AIArmada\Ticketing\Listeners\IssuePassesOnFulfillment`, `SendTransferNotifications` | `AIArmada\Ticketing\Features\Passes\EntryPoints\Listeners\*` |
| `AIArmada\Ticketing\Listeners\ReleaseSeatsOnPass*` | Removed; seat release is driven by the Events commerce listeners and `ReleaseAllocationsAction` |
| `AIArmada\Ticketing\Services\DefaultPassIssuer` | `AIArmada\Ticketing\Features\Passes\Persistence\PassIssuer` |
| `AIArmada\Ticketing\Services\DefaultPassTransferService` | `AIArmada\Ticketing\Features\Passes\Persistence\PassTransferWriter` |
| `AIArmada\Ticketing\Services\DefaultPassDeliveryService` | `AIArmada\Ticketing\Features\Passes\Services\DefaultPassDeliveryService` |
| `AIArmada\Ticketing\Enums\PricingMode` | `AIArmada\Ticketing\Data\PricingMode` |
| `AIArmada\Ticketing\Support\PassIssuanceContext` | `AIArmada\Ticketing\Data\PassIssuanceContext` |
| `AIArmada\Seating\Models\*` | `AIArmada\Seating\Features\Maps\Models\*` or `AIArmada\Seating\Features\Reservations\Models\*` |
| `AIArmada\Seating\Actions\*` | `AIArmada\Seating\Features\Maps\Actions\*` or `AIArmada\Seating\Features\Reservations\Actions\*` |
| `AIArmada\Seating\Enums\SeatingMode` | `AIArmada\Seating\Contracts\SeatingMode` |
| `AIArmada\Seating\Livewire\SeatMap` | `AIArmada\Seating\EntryPoints\Livewire\SeatMap` |
| `AIArmada\Seating\Console\Commands\ReleaseExpiredHoldsCommand` | `AIArmada\Seating\Features\Reservations\EntryPoints\Console\ReleaseExpiredHoldsCommand` |
| Old `AIArmada\Events\Models\*` and other legacy Events namespaces | See the Events package migration table in `events/docs/99-troubleshooting.md` |

Persisted polymorphic type strings are not rewritten automatically. Inventory
every affected column before deploying:

```sql
SELECT DISTINCT ticketable_type FROM ticket_types;
SELECT DISTINCT ticketable_type, registration_type, owner_type FROM ticket_passes;
SELECT DISTINCT holder_type, owner_type FROM ticket_pass_holders;
SELECT DISTINCT transferred_by_type, owner_type FROM ticket_pass_transfers;
SELECT DISTINCT owner_type FROM ticket_types;
SELECT DISTINCT seatable_type, owner_type FROM seat_maps;
SELECT DISTINCT held_by_type, owner_type FROM seat_holds;
SELECT DISTINCT allocated_to_type, owner_type FROM seat_allocations;
```

For every legacy class string that still resolves to an old namespace, choose
one explicit operator path before deploy:

1. Register a morph map entry whose key is the stored legacy string and whose
   value is the new class, for example
   `Relation::morphMap(['AIArmada\Ticketing\Models\Pass' => Pass::class])`.
   Keep the mapping for as long as the stored rows exist.
2. Or run an explicit, reviewed SQL update per table and column that replaces
   the old class string with the new `getMorphClass()` value.

No rewrite migration, compatibility alias, or fallback resolver ships with the
package. Host applications own the choice and the rollback plan.

Queue cutover is a deploy gate:

1. Stop workers and drain every queue connection that may hold Ticketing jobs.
2. Complete or discard those jobs under the old code. Old serialized job class
   names cannot be unserialized after the namespace move.
3. Deploy the new code.
4. Requeue only source data that can be rebuilt from current rows; do not replay
   stale notification payloads.
5. Resume workers after the drain and reconciliation complete.

PostgreSQL-specific concurrency remains limited by the database engine. The
package locks rows in a deterministic section → seat → hold → allocation order,
but SQLite cannot exercise those row locks in tests. Run PostgreSQL concurrency
verification against a real PostgreSQL instance before treating lock behavior as
proven.

### Passes remain valid after an order is canceled or refunded

**Cause**: Ticketing was not listening to order terminal events, or the terminal
event was lost before the listener ran.

**Solution**: Keep
`ticketing.features.auto_revoke_passes_on_order_terminal` enabled, confirm the
`aiarmada/orders` package is installed, and replay the terminal transition.
Revocation matches passes by `metadata.order_id`, is owner-scoped, and is
idempotent. Terminal order events are after-commit notifications, so a crash
between the order commit and the listener leaves passes active until the
transition is replayed.

### Split fulfillment fails closed inside an outer transaction

**Cause**: Orders and passes use different connections, and the fulfillment or
revocation listener was called while either connection already had an open
transaction.

**Solution**: Call the listener outside application transactions. The supported
split deployment keeps Orders on `ORDERS_DB_CONNECTION` and passes on the
default or their configured connection. Passes and pass holders must share one
connection.

### Table Name Collisions

**Problem**: Existing `ticket_types` or `ticket_passes` tables conflict with the package.

**Solution**: Override table names via environment variables:

```bash
# .env
TICKETING_TICKET_TYPES_TABLE=my_ticket_types
TICKETING_PASSES_TABLE=my_passes
```

Or set the table prefix:

```bash
TICKETING_TABLE_PREFIX=festival_
```

### Missing Holder Email on New Passes

**Problem**: Pass notifications are not sent.

**Solution**: Holder contact data is written to the pass's current `PassHolder` row, never
to the pass itself. `IssuePassesAction` creates those rows from
`PassIssuanceContext->holderAttributes`. If the holder has no email, the delivery service
skips sending. Always populate `name` and `email` per holder. When issuing multiple passes,
pass one holder array per pass in order:

```php
$context = new PassIssuanceContext(
    ticketTypeId: (string) $ticketType->getKey(),
    quantity: 1,
    holderAttributes: [
        ['name' => 'Alice', 'email' => 'alice@example.com'],
    ],
);
```

### Pass Won't Transfer

**Problem**: `PassTransferServiceInterface::canTransfer($pass->getKey())` returns false.

**Solution**: Check the pass is valid and within its transfer window:

```php
// Must be valid (not Used, Cancelled, Revoked, Voided, or Expired)
if (! $pass->isValid()) {
    // Cannot transfer invalid passes
}

// Must not be past transfer deadline
if ($pass->transfer_expires_at !== null && now()->isAfter($pass->transfer_expires_at)) {
    // Transfer window has closed
}
```

Check `transfer_expires_at` on the pass:

```php
// The ticketable model's transferWindowEndsAt() is the source of truth at issuance
$deadline = $workshop->transferWindowEndsAt();
```

### JSON Column Errors on PostgreSQL

**Problem**: Migration errors with JSON columns on PostgreSQL.

**Solution**: Set the correct column type:

```php
// Use the commerce_json_column_type() helper in migrations
// commerce_json_column_type('ticketing', 'json') // Override for PostgreSQL jsonb
```
- Set `TICKETING_JSON_COLUMN_TYPE=json` to use SQLite-compatible JSON columns

Then refresh:

```bash
php artisan migrate:refresh
```

### Owner Scoping Issues

**Problem**: Passes not showing in queries.

**Solution**: Ensure owner context is set:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

OwnerContext::withOwner($tenant, function () {
    $passes = Pass::all(); // Scoped to tenant
});
```

**Problem**: Cross-tenant access blocked.

**Solution**: Verify the pass owner matches the related owner-aware model:

```php
if ($pass->belongsToOwner($order->owner)) {
    // Safe to proceed
}
```

### Bulk Transfer Fails

**Problem**: Bulk transfer exceeds limit.

**Solution**: The default max is 100. Increase it:

```bash
TICKETING_BULK_TRANSFER_MAX=500
```

Or split into smaller batches:

```php
foreach (array_chunk($passIds, 100) as $batch) {
    app(BulkTransferPassesAction::class)->handle(
        passIds: $batch,
        newHolder: $newHolder,
        reason: 'Batch transfer',
    );
}
```

### Auto-Issue Not Firing

**Problem**: Passes not auto-issuing on order paid.

**Solution**: Verify `aiarmada/orders` is installed and auto-issue is enabled:

```bash
composer show aiarmada/orders
```

Check config:

```php
// Must be true
$enabled = config('ticketing.features.auto_issue_passes');
```

Check the listener is registered:

```bash
php artisan event:list | grep IssuePassesOnFulfillment
```

### Migration Issues

**Problem**: `php artisan migrate` fails with "table already exists".

**Solution**: If you have existing tables from a previous install, publish the config first and set custom table names before running migrations:

```bash
php artisan vendor:publish --tag="ticketing-config"
# Edit config/ticketing.php to set custom table names
php artisan migrate
```

## Debug Mode

Enable detailed logging:

```php
// config/logging.php
'channels' => [
    'ticketing' => [
        'driver' => 'daily',
        'path' => storage_path('logs/ticketing.log'),
        'level' => 'debug',
    ],
],
```

Log ticketing operations:

```php
use Illuminate\Support\Facades\Log;

Log::channel('ticketing')->debug('Issuing pass', [
    'ticket_type_id' => $ticketType->getKey(),
    'quantity' => $context->quantity,
    'owner' => OwnerContext::resolve()?->getKey(),
]);
```

## Getting Help

1. **Check Configuration**: Review `config/ticketing.php`
2. **Enable Debug Mode**: Set `APP_DEBUG=true` in `.env`
3. **Check Logs**: Review `storage/logs/laravel.log`
4. **Test in Isolation**: Create minimal reproduction case
5. **Check Package Version**: `composer show aiarmada/ticketing`

## Reporting Issues

When reporting issues, include:

- Laravel version
- PHP version
- Package version
- Configuration (sanitized)
- Error message with stack trace
- Steps to reproduce
- Expected vs actual behavior

## Common Gotchas

### Owner Scoping
- **Always** validate owner context in multi-tenant mode
- **Never** trust UI-provided IDs without server-side validation
- **Use** `forOwner()` explicitly when owner context is ambiguous

### State Machine
- Only `Voided` and `Expired` are truly terminal
- `Used` and `Cancelled` can still move to `Revoked`; `Revoked` can still move to `Voided`
- `Pending` passes must be issued before they can be activated or used

### Transfers
- **Bulk** transfers respect `bulk_max_size` — batch larger operations
- **Grace** period extends the transfer window in minutes
- **Notifications** require holder email to be set

### Pricing
- **All** prices are in minor units (e.g., cents/sen)
- **Components** link child ticket types with a quantity multiplier (expanded via `ExpandTicketTypeComponentsAction`)
- **Currency** is per-ticket-type, not inherited

## Read next

- [Configuration](03-configuration.md) — Review configuration options
- [Usage](04-usage.md) — Review usage patterns

## Order-item issuance deduplication

`IssuePassesForOrderAction` counts previously issued passes through the JSON path `metadata->order_item_id`. That lookup is not indexed on every database driver.

A dedicated indexed column is intentionally not added: the repository forbids data backfills, and existing completed passes would become invisible to the counter, allowing a retry to reissue passes that already exist. Keep the JSON lookup until a safe backfill can populate a dedicated column for historical rows.

## Related docs

- [Configuration](03-configuration.md)
- [Usage](04-usage.md)
