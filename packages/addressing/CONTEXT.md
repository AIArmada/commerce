---
title: Addressing Context
package: addressing
status: current
surface: domain
family: foundation
keywords:
  - address
  - addresses
  - country
  - state
  - city
  - postcode
  - area-import
  - snapshot
  - formatting
---

# Addressing Context

## Snapshot
- Composer: `aiarmada/addressing`
- Role: Canonical reusable-address domain: owner-scoped polymorphic addresses, global geography reference data, snapshots, formatting, and import pipeline.
- Triggers: address, addresses, country, state, city, postcode, area-import, snapshot
- Search first: `src/Features/*/{Models,Actions}, src/Support, config, database/migrations, docs`
- Related: `commerce-support`, `filament-addressing`, `customers`, `orders`, `events`
- Paired: `filament-addressing` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-addressing/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- Canonical-addressing doctrine: addressing is required infrastructure for identity/addressing consumers — downstream `require` (not `suggest`) is the policy, starting with `customers`. Consumers inherit its migrations; dataset seeding stays opt-in.
- Direction guard (mechanical, see `tests/src/CommerceSupport/Architecture/CommerceSupportArchitectureTest.php`): addressing `require` stays at support + package-tools, and `src/` never imports consumer namespaces (`Customers`, `Persons`, `Orders`, `Events`). Never depend back.
- `Address` + `HasAddresses` is the canonical path for owner-scoped reusable attachments. Customers attach typed billing/shipping pivots and resolve defaults through `primaryAddress()`; the customer package no longer maintains a parallel address model or table.
- Reference geography (`countries`, `states`, `cities`, areas, postcodes, and links) is global; instance addresses, pivots, and snapshots remain owner-scoped. Use `OwnerQuery` for raw queries against the instance tier.
- `AddressingTableResolver` is the sole table-name resolver for runtime readers and migrations; it reads `addressing.database.tables.*`. It resolves the configured default — per-instance names such as self-join aliases take precedence in `getTable()`.
- If admin UI changes too, audit `filament-addressing`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Area search reports unfiltered misses as corpus telemetry; filter-scoped misses express narrowing intent and are not corpus gaps. The per-search-instance postal-code provider cache invalidates when the configured provider list changes; it does not cache resolved provider instances.

## Decide fast
- Use when: Storing, validating, formatting, attaching, or importing addresses / geographic areas.
- Skip when: Tenant/org identity — see organizations; contact points — see contacting.
- Owner/security: `Address`, `Addressable`, `AddressSnapshot`, and `ResolutionGap` are owner-scoped (gaps fall back to global rows for unauthenticated producers); geography reference data remains global. The attaching model and address must be resolved in the same owner context.

## Key surfaces
- Models: `Features/AddressLifecycle/Models/{Address,Addressable,AddressAreaAssignment,AddressSnapshot}`, `Features/Geography/Models/{AddressCountry,AddressArea,AddressAreaName,AddressAreaRelationship,AddressAreaRole,AddressAreaStateLink,City,State}`, `Features/PostalCodes/Models/{AddressAreaPostalCode,PostalCode}`, and `Features/ResolutionGaps/Models/ResolutionGap`.
- Actions/Services: `Contracts/AddressNavigationLinks`, `Contracts/AddressSnapshotWriter`, `Contracts/AddressAreaAliasDeleter`, `Features/ResolutionGaps/Actions/ExportResolutionGapAliasesAction`, `Contracts/AddressFormatter`, `Contracts/ResolutionGapCuration`, `Contracts/AddressAreaImporter`, `Contracts/PostalCodeAdminImporter`, `Contracts/PostalCodeImporter`, `Contracts/ResolutionGapReporter`, `Contracts/AddressNormalizer`, `Contracts/SingaporePostalCodeResolver`, `Contracts/AddressAreaWriter`, `Contracts/AddressAreaAliasWriter`, `Contracts/PostalCodeWriter`, `Contracts/AddressAreaSearch`, `Contracts/CityDatasetSeeder`, `Contracts/CountryDatasetSeeder`, `Contracts/CountryLinkSeeder`, `Contracts/AddressingDatasetSeeder`, `Contracts/StateDatasetSeeder`, `Contracts/CountryGeographySeeder`, `Contracts/AddressAssignmentWriter`, `Contracts/AddressAttachmentWriter`
- Config `addressing.php`: `database.tables` (17 keys: `countries`, `areas`, `addresses`, `addressables`, `snapshots`, `states`, `cities`, `country_currency_links`, `country_timezone_links`, `area_state_links`, `area_names`, `area_roles`, `area_relationships`, `postal_codes`, `area_postal_codes`, `address_area_assignments`, `resolution_gaps`), `models` (15 keys covering every package model), `owner`, `fields`, `geography.providers`, `geography.indonesia.villages`, `formatters`, `defaults`, `seed`, `area_sources`, `onemap`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-country-data.md`, `06-consuming-packages.md`, `07-adoption-levels.md`, `08-package-playbooks.md`, `09-migration-recipes.md`, `10-contracts-and-examples.md`, `12-navigation-links.md`
