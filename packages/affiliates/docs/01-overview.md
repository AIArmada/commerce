---
title: Overview
---

# Affiliates Package

## Purpose

The `aiarmada/affiliates` package owns affiliate attribution, referral programs, commission calculation, payout workflows, fraud signals, and affiliate analytics for the Commerce ecosystem.

## What this package owns

- Affiliate programs, memberships, conversions, commissions, payout records, and fraud signals
- Attribution capture, tracking cookies, UTM and fingerprint data, and conversion recording flows
- Commission tiers, maturity periods, payout batching, and fraud-detection rules
- Affiliate-facing events, services, commands, and optional API surfaces

## What this package does not own

- Multi-merchant marketplace offers and site publishing; those belong to `aiarmada/affiliate-network`
- Filament admin or affiliate portal surfaces; those belong to `aiarmada/filament-affiliates`
- Cart, voucher, or checkout persistence; integrations enrich those packages rather than owning them

## Related packages

- [`aiarmada/filament-affiliates`](../../filament-affiliates/docs/01-overview.md) — Filament admin UI and affiliate portal surfaces
- [`aiarmada/affiliate-network`](../../affiliate-network/docs/01-overview.md) — standalone marketplace with an explicitly enabled optional engine integration
- [`aiarmada/cart`](../../cart/docs/01-overview.md) — automatic attribution metadata and cart helpers
- [`aiarmada/vouchers`](../../vouchers/docs/01-overview.md) — native voucher-to-affiliate linking and default-code attribution
- [`aiarmada/commerce-support`](../../commerce-support/docs/01-overview.md) — owner scoping and shared infrastructure

## Main models services or surfaces

- **Models** — affiliates, programs, tiers, conversions, payouts, fraud signals, creatives, and related tracking records
- **Services and actions** — attribution, commission calculation, payout processing, fraud scoring, reporting, and program workflows
- **Interfaces** — optional API, commands, and event surfaces documented in the deeper package pages

## Owner scoping and security notes

- Owner enforcement follows `affiliates.owner.enabled` and the broader `commerce-support` owner contract
- Child or derived models use relationship-based scoping; non-request surfaces still need explicit owner context
- Consuming applications should validate affiliate, program, payout, and conversion identifiers server-side rather than trusting filtered UI options

The `aiarmada/affiliates` package provides a complete affiliate marketing and referral tracking system for Laravel applications. Built for commerce platforms, it handles attribution, commission calculations, payouts, fraud detection, and multi-level network management.

## Key Features

### Attribution & Tracking
- **Cookie-based tracking** with configurable TTL and consent management
- **Multi-touch attribution models** (first-touch, last-touch, linear)
- **UTM parameter capture** for campaign analytics
- **Fingerprint detection** to prevent duplicate attributions
- **IP rate limiting** to block spam/bots

### Commission Management
- **Flexible commission types** - percentage (basis points) or fixed amounts
- **Zero-commission boundary** - opaque (non-commercial) purposes mint no commission on any recording path; fixed `reward_award` settlement is unaffected
- **Volume-based tiers** for progressive commission rates
- **Program-specific rules** with custom conditions
- **Commission templates** for quick affiliate setup
- **Maturity periods** before commissions become payable

### Payout System
- **Batch payout processing** with reconciliation
- **Multiple payout methods** (PayPal, Stripe, bank transfer)
- **Payout holds** for fraud review or policy compliance
- **Multi-level commissions** for MLM/network structures
- **Tax document management** (W-9, 1099 thresholds)

### Programs & Tiers
- **Affiliate programs** with approval workflows
- **Program tiers** for commission escalation
- **Creative assets** (banners, links) per program
- **Membership management** with status tracking

### Fraud Prevention
- **Real-time fraud signals** with severity scoring
- **Velocity checks** (clicks/hour, conversions/day)
- **Geo-anomaly detection**
- **Conversion time analysis**
- **Blocking thresholds** with auto-suspension

### Upline/MLM Support
- **Hierarchical affiliate uplines** with parent-child relationships
- **Multi-level override commissions**
- **Rank qualification system**
- **Upline visualization** via Filament plugin

### Reporting & Analytics
- **Daily stats aggregation**
- **Cohort analysis**
- **Performance bonus calculations**
- **Leaderboards** for gamification

## Architecture

The package follows a service-oriented architecture with clear separation of concerns:

```
src/
├── Actions/           # Single-purpose action classes
├── Cart/              # Cart integration (discount conditions)
├── Console/           # Artisan commands
├── Contracts/         # Interfaces for extensibility
├── Data/              # Spatie Laravel Data DTOs
├── Enums/             # Status and type enumerations
├── Events/            # Domain events
├── Exceptions/        # Custom exceptions
├── Facades/           # Laravel facades
├── Http/              # Controllers for API routes
├── Jobs/              # Queued webhook dispatch
├── Listeners/         # Event listeners
├── Merchants/         # Network postback client and referral capture
├── Models/            # Eloquent models (with reusable owner-scoping concerns)
├── Resolvers/         # Affiliate lookup resolvers
├── Rules/             # Fraud rules
├── Services/          # Business logic services (including Commissions/, Payouts/, Tax/)
├── Settings/          # Spatie settings groups
├── States/            # Spatie model states
├── Strategies/        # Attribution strategies
└── Support/           # Helpers, middleware (Support/Middleware/), webhooks
```

## Multi-Tenancy

The package fully supports multi-tenant architectures using the `commerce-support` owner scoping system:

- **Models**: All tenant-owned models use `HasOwner` and `HasOwnerScopeConfig` traits
- **Derived data**: Child models use `ScopesByAffiliateOwner` for affiliate-relative scoping
- **Global scope**: Default-on enforcement when `affiliates.owner.enabled` is true
- **Global records**: Optional include-global behavior for shared affiliate programs

## Integrations

| Package | Integration |
|---------|-------------|
| `aiarmada/cart` | Attribution from cart identity, discount conditions, conversion recording |
| `aiarmada/vouchers` | Auto-attach affiliates from voucher metadata |
| `aiarmada/filament-affiliates` | Full admin UI with resources, widgets, portal |
| `aiarmada/affiliate-network` | Network seam adapters: identity resolution, ledger posting, program bridge, local catalog reader |

Affiliates runs independently of Network. Optional Cart and Voucher integrations are detected by the engine where the corresponding package is available. Network does not activate merely because its package is installed: the host must explicitly enable `affiliate-network.integrations.affiliates.enabled`. In that mode Network binds its engine-backed identity, ledger, managed program, promotion and catalog adapters and decorates the engine-owned order commission pipeline. Integrated identity requires an actual merchant affiliate profile; it does not fall back to a host user. Without explicit integration, Network uses its independently configured external/manual mode, and its local checkout integration is unavailable. The engine remains the canonical authority for managed program commission, eligibility and payout obligations; Network owns merchant marketplace, commercial agreements, fees, funding and reconciliation.

## Requirements

- PHP 8.6+
- Laravel 13+
- `aiarmada/commerce-support` (for multi-tenancy primitives)

## Read next

- [Installation](02-installation.md)
- [Configuration](03-configuration.md)
- [Usage](04-usage.md)
- [Models](05-models.md)
- [Services](06-services.md)
- [Programs](07-programs.md)
- [Payouts](08-payouts.md)
- [Fraud detection](09-fraud-detection.md)
- [Multitenancy](10-multi-tenancy.md)
- [Commands](11-commands.md)
- [Events](12-events.md)
- [API](13-api.md)
- [Catalog](14-catalog.md)
- [Network merchant SDK](15-network-merchant.md)
- [Filament Affiliates overview](../../filament-affiliates/docs/01-overview.md)
