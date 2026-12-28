---
title: Configuration
---

# Configuration

The ticketing package configuration is located in `config/ticketing.php`.

## Database Configuration

### Tables

```php
'database' => [
    'table_prefix' => 'ticket_',
    'tables' => [
        'ticket_types' => 'ticket_types',
        'ticket_type_components' => 'ticket_type_components',
        'ticket_type_products' => 'ticket_type_products',
        'ticket_type_seating_options' => 'ticket_type_seating_options',
        'passes' => 'ticket_passes',
        'pass_holders' => 'ticket_pass_holders',
        'pass_transfers' => 'ticket_pass_transfers',
    ],
],
```

> [!warning]
> `TICKETING_TABLE_PREFIX` now applies to all seven tables. Installs that
> customized the prefix while relying on the four type-table defaults must
> rename those tables — or pin the previous names via
> `TICKETING_TICKET_TYPES_TABLE`,
> `TICKETING_TICKET_TYPE_COMPONENTS_TABLE`,
> `TICKETING_TICKET_TYPE_PRODUCTS_TABLE`, and
> `TICKETING_TICKET_TYPE_SEATING_OPTIONS_TABLE`. Per-table overrides keep
> working unchanged and take precedence.

Override any table name via environment variables:

```
TICKETING_TABLE_PREFIX=festival_
TICKETING_TICKET_TYPES_TABLE=my_ticket_types
TICKETING_TICKET_TYPE_COMPONENTS_TABLE=my_ticket_type_components
TICKETING_TICKET_TYPE_PRODUCTS_TABLE=my_ticket_type_products
TICKETING_TICKET_TYPE_SEATING_OPTIONS_TABLE=my_ticket_type_seating_options
TICKETING_PASSES_TABLE=my_passes
TICKETING_PASS_HOLDERS_TABLE=my_pass_holders
TICKETING_PASS_TRANSFERS_TABLE=my_pass_transfers
```

### JSON Column Type

All database JSON columns use PostgreSQL JSONB.


## Defaults

```php
'defaults' => [
    'currency' => env('TICKETING_CURRENCY', env('COMMERCE_CURRENCY', 'MYR')),
    'pass_no_prefix' => env('TICKETING_PASS_NO_PREFIX', 'PASS-'),
],
```

| Key | Description |
|-----|-------------|
| `currency` | Default currency code for pricing (ISO 4217) |
| `pass_no_prefix` | Prefix for auto-generated pass numbers |

## Ticketable Types

The polymorphic ticketable registry is owned by the core package so it is
available to API, console, queue, and Filament consumers alike:

```php
'ticketable_types' => [
    App\\Models\\Workshop::class,
],
'allowed_ticketable_types' => [],
```

Register only classes implementing `TicketableInterface`. The optional
`allowed_ticketable_types` list narrows the configured and programmatic
registrations.

## Transfer Settings

```php
'transfers' => [
    'bulk_max_size' => env('TICKETING_BULK_TRANSFER_MAX', 100),
],
```

| Key | Description |
|-----|-------------|
| `bulk_max_size` | Maximum passes per bulk transfer operation (numeric environment values are coerced to integers) |

## Issuance Settings

```php
'issuance' => [
    'max_quantity' => env('TICKETING_MAX_ISSUE_QUANTITY', 500),
],
```

| Key | Description |
|-----|-------------|
| `max_quantity` | Maximum passes per issuance call; larger requests throw `IssuanceQuantityExceededException`. Cart additions reject quantities above this limit, and order fulfillment issues larger orders in chunks |

## Holder Settings

```php
'holders' => [
    'allowed_types' => [],
],
```

| Key | Description |
|-----|-------------|
| `allowed_types` | Optional allow-list of holder morph types. Empty allows any resolvable model; holder rows must still exist within the current owner scope |

## Cart Settings

```php
'cart' => [
    'max_participants' => env('TICKETING_MAX_PARTICIPANTS', 100),
],
```

| Key | Description |
|-----|-------------|
| `max_participants` | Maximum participants stored on one cart line; larger sets throw `InvalidArgumentException` |

## Model mappings

`ticketing.models.ticket_type` selects the model class used by cross-feature ticket-type relations. The service provider binds the package default; override it only when replacing that model with a compatible subclass.

## Notifications

```php
'notifications' => [
    'ticket' => [
        'enabled' => true,
    ],
    'transfer' => [
        'enabled' => true,
    ],
],
```

| Key | Description |
|-----|-------------|
| `ticket.enabled` | Enable or disable ticket delivery notifications |
| `transfer.enabled` | Register the single-transfer notification listener |

## Features

```php
'features' => [
    'auto_issue_passes' => env('TICKETING_AUTO_ISSUE_PASSES', true),
    'auto_revoke_passes_on_order_terminal' => env('TICKETING_AUTO_REVOKE_PASSES_ON_ORDER_TERMINAL', true),
],
'owner' => [
    'enabled' => env('TICKETING_OWNER_ENABLED', true),
    'include_global' => false,
    'auto_assign_on_create' => env('TICKETING_OWNER_AUTO_ASSIGN', true),
],
```

| Key | Description |
|-----|-------------|
| `auto_issue_passes` | Automatically issue passes when an order is paid (requires `aiarmada/orders`) |
| `auto_revoke_passes_on_order_terminal` | Revoke order-linked passes after cancel, fraud, or full refund (requires `aiarmada/orders`) |
| `owner.enabled` | Enforce the current `commerce-support` owner context on ticketing models |
| `owner.include_global` | Whether owner-scoped reads include global rows; ticketing keeps this disabled |
| `owner.auto_assign_on_create` | Assign the current owner to newly-created ticketing rows |

Ticket types, components, product and seating options, passes, pass holders, and
pass transfers are owner-scoped. All seven models (`TicketType`, `TicketTypeComponent`,
`TicketTypeProduct`, `TicketTypeSeatingOption`, `Pass`, `PassHolder`, `PassTransfer`)
read the same scope config key, `ticketing.owner`. Owner context is required for owner-enabled
reads and writes; global operations must be wrapped in an explicit
`OwnerContext::withOwner(null, ...)` scope. Existing rows with no owner are not
implicitly visible to tenants. Issuance, transfer, and deletion paths honor custom
`owner_type_column` / `owner_id_column` settings from the shared owner-scope configuration.

## Environment Variables

```bash
# .env
TICKETING_TABLE_PREFIX=ticket_
TICKETING_CURRENCY=MYR
TICKETING_PASS_NO_PREFIX=PASS-
TICKETING_BULK_TRANSFER_MAX=100
TICKETING_AUTO_ISSUE_PASSES=true
TICKETING_AUTO_REVOKE_PASSES_ON_ORDER_TERMINAL=true
TICKETING_OWNER_ENABLED=true
TICKETING_OWNER_AUTO_ASSIGN=true
```

`TICKETING_PRICING_CONSISTENCY_CHECK` was removed; the package no longer reads
it. Delete it from deployed `.env` files.

## Accessing Configuration

```php
// Check if auto-issue is enabled
$autoIssue = config('ticketing.features.auto_issue_passes'); // true

// Get table name
$tableName = config('ticketing.database.tables.passes'); // 'ticket_passes'

// Get transfer max size
$maxSize = config('ticketing.transfers.bulk_max_size'); // 100
```

Models automatically resolve table names from config:

```php
use AIArmada\Ticketing\Features\Passes\Models\Pass;

$table = (new Pass)->getTable(); // Uses config value
```

## Performance Optimization

### Database Indexes

The migrations include optimized indexes for common queries:

- `ticket_types`: `ticketable_type + ticketable_id`, `code`, sales window columns
- `passes`: `pass_no` (unique), `transfer_expires_at`, state columns, `ticket_type_id`
- `pass_transfers`: `pass_id`, `created_at`

### JSON Column Optimization

For frequently queried metadata, define appropriate GIN indexes in the owning migration:

```php
Schema::table('ticket_passes', function (Blueprint $table) {
    $table->index('metadata')->algorithm('gin');
});
```

## Security Considerations

### Owner Scoping

Owner context is provided by `commerce-support`. All ticketing models store the
owner tuple directly and enforce it through the shared owner scope. Related
ticketable, product, variant, section, holder, and registration models are
validated when they are owner-aware.

Cross-tenant access is not available through ordinary package queries. A system
operation must explicitly select the required owner context or use the shared
owner-scope opt-out in code that is intentionally cross-tenant.

## Read next

- [Usage](04-usage.md) — Learn how to use the package
- [Troubleshooting](99-troubleshooting.md) — Debug common issues
