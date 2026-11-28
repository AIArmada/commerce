---
title: Installation
---

# Installation

## Requirements

- PHP 8.5+
- Laravel 13+
- `aiarmada/commerce-support`
- `spatie/laravel-data`
- `spatie/laravel-model-states`
- `spatie/laravel-package-tools`

## Composer Installation

```bash
composer require aiarmada/ticketing
```

The package auto-discovers via Laravel's package discovery. If you disable discovery, register it manually:

```php
// config/app.php
'providers' => [
    AIArmada\Ticketing\TicketingServiceProvider::class,
],
```

## Run Migrations

```bash
php artisan migrate
```

This creates the following tables:

| Table | Description |
|-------|-------------|
| `ticket_types` | Ticket type configurations |
| `ticket_type_components` | Ticket pricing components |
| `ticket_type_products` | Bundle products linked to ticket types |
| `ticket_type_seating_options` | Per-ticket-type seating preferences |
| `ticket_passes` | Issued passes with state and holder info |
| `ticket_pass_holders` | Pass holder records |
| `ticket_pass_transfers` | Pass transfer audit log |

All seven tables use `ticketing.database.table_prefix` (`ticket_` by default),
so the default type tables are `ticket_types`, `ticket_type_components`,
`ticket_type_products`, and `ticket_type_seating_options`. Override any
individual table with the matching `ticketing.database.tables.*` config key or
its environment variable.

> [!warning]
> This release is a breaking Modular Dune reorganization. Legacy namespaces
> directly under `AIArmada\Ticketing` (the old `Actions`, `Console`, `Enums`,
> `Jobs`, `Listeners`, `Models`, `Policies`, `Services`, and `Support`
> directories) no longer exist, and `Support\PassIssuanceContext` moved to
> `Data\PassIssuanceContext`. Update imports before upgrading. See
> [Troubleshooting](99-troubleshooting.md#legacy-namespaces-and-persisted-polymorphic-types)
> for the full mapping and the required queue and stored-morph cutover.

## Publish Config

```bash
php artisan vendor:publish --provider="AIArmada\Ticketing\TicketingServiceProvider" --tag="ticketing-config"
```

This creates `config/ticketing.php` with all available options.

## Transfer Expiry

Transfer deadlines are enforced during every transfer. No scheduled cleanup is required.

## Optional Dependencies

These packages are detected at runtime — no hard coupling required:

| Package | Purpose |
|---------|---------|
| `aiarmada/inventory` | Stock tracking and allocation for quotas |
| `aiarmada/cart` | Add ticket types to shopping cart |
| `aiarmada/products` | Ticket-bundled products/variants |
| `aiarmada/orders` | Automatic pass issuance on order paid |
| `aiarmada/checkout` | Checkout step registration |
| `aiarmada/customers` | Pass holder resolution to Customer |

## Verification

Verify the package is working:

```bash
php artisan tinker --execute 'app(\AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction::class)::class;'
```

Or check that migrations ran:

```bash
php artisan migrate:status | grep ticket_
```

## Configuration Recommendations

### Production

```php
// config/ticketing.php
'features' => [
    'auto_issue_passes' => true, // Auto-issue on order paid
],
'transfers' => [
    'bulk_max_size' => 100,
],
```

### Development & Testing

```php
// config/ticketing.php
'features' => [
    'auto_issue_passes' => false, // Manually issue during testing
],
```

## Read next

- [Configuration](03-configuration.md) — Configure the package
- [Usage](04-usage.md) — Start using the package
