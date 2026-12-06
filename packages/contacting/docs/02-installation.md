---
title: Contacting Installation
---

# Installation

## Requirements

- PHP 8.5+
- Laravel 13+
- `aiarmada/commerce-support`
- PostgreSQL (partial unique indexes enforce primary contact identity)

## Install via Composer

```bash
composer require aiarmada/contacting
```

If you are developing in a monorepo with path repository, ensure the package is autoloaded:

```json
{
    "autoload": {
        "psr-4": {
            "AIArmada\\Contacting\\": "packages/contacting/src",
            "AIArmada\\Contacting\\Database\\Factories\\": "packages/contacting/database/factories"
        }
    }
}
```

## Publish Config

```bash
php artisan vendor:publish --tag=contacting-config
```

## Publish and Run Migrations

```bash
php artisan vendor:publish --tag=contacting-migrations
php artisan migrate
```

Migrations are auto-discovered; publishing is optional when customization is needed.

## Owner Scoping (Optional)

If you use `aiarmada/commerce-support` with owner scoping, enable it in your `.env`:

```env
CONTACTING_OWNER_ENABLED=true
CONTACTING_OWNER_AUTO_ASSIGN=true
```

See [Configuration](03-configuration.md) for details.
