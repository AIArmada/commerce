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
- Table names are canonical literals: models declare `protected $table`, migrations create the same names, and there is no `addressing.database.tables` configuration in `config/addressing.php`. Exception: the two Pivot models (`Addressable`, `AddressAreaPostalCode`) resolve their table through a fail-closed `match (config('addressing.database.tables.<table>', '<table>'))` in `getTable()` (fallback is the canonical literal; any other configured value throws) so ownership tooling can prove their writes — Eloquent model events on those pivots are pinned behavior and must not be bypassed. Per-instance names such as self-join aliases still take precedence through Eloquent's native `$table` handling on non-Pivot models.
- If admin UI changes too, audit `filament-addressing`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Area search reports unfiltered misses as corpus telemetry; filter-scoped misses express narrowing intent and are not corpus gaps. The per-search-instance postal-code provider cache invalidates when the configured provider list changes; it does not cache resolved provider instances.
- Spatial features are opt-in (`features.spatial.postgis|geohash|h3`, default false): gated migrations require the PostgreSQL extension, add generated stored point/geohash/h3 columns on `addresses` and `address_areas` (plus a MultiPolygon-4326 boundary on areas), and coordinate writes validate lat/lng ranges through `SpatialLocation`. Without PostGIS, lat/lng proximity uses `GeoDistance` bounding-box prefilter plus spherical Haversine SQL in km (`acos` clamped to [-1, 1]).
- Seeding tolerates upstream drift and is idempotent: seed actions upsert by stable identity keys and skip unchanged rows (jsonb translations are compared key-sorted, so key-order-only diffs are not updates); city rows whose `state_code` is absent from the states dataset keep the code string with `state_id = null` instead of failing. Reference-integrity diffs (Unicode CLDR subdivisions, Google address oracle) are report-only — a human adjudicates drift, and a configured `addressing.reference.cldr_version` refuses checkouts at any other version.
- Area assignments carry no owner tuple of their own: `AddressAreaAssignmentOwnerScope` follows the parent `Address` owner (resolved owner or explicit global context, with live `enabled`/`include_global` config flips effective). Resolution-gap curation and export run in the caller's owner scope; cross-owner consolidation (`$allOwners`) is privileged CLI work only.
- Postal validation is format-only: `ValidPostalCode` lets blank strings pass (presence is the `required` rule's job), leaves countries without a profile unconstrained, and rejects non-string scalars other than int/float. Providers normalize bundled prefixed codes by gaining the prefix/separator from bare input, and strip full codes to the bundled base level where one is defined (e.g. CA FSA, AR CPA base, IE routing key); suffixes without L2 signal do not create locality levels.
- Letter formatting is data-driven: `AddressFormatRenderer` line specs (`each`/`join`/`country`, gated by `if`/`unless`/`unlessAll`) and the field grammar (`base[:op[:arg]]` with `abbr`, `upper`, `components:KEY`, `!literal`, `!dup:FIELD`, `in:`) encode the UPU/USPS layouts from `address-formats.json`; unknown fields, ops, or malformed lines throw instead of silently dropping output. `summaryParts()` drops street lines, postcode, and country (an explicit `summary` spec must not reintroduce those leaves), and adjacent case-insensitive duplicates collapse in both paths.
- Malaysia writer-side components follow the 2026-10-08 ruling: a town-like subdivision partners with its daerah, otherwise the daerah name leads, and entered city text never feeds the locality slot (the postal-town leak); the SQL bulk loader mirrors the same branches strictly (NULL, no city fallback) instead of degrading like display does.
- Request-scoped caches (`RequestCache` buckets, hierarchy-bridge memo) live on request attributes, never on container singletons, so long-lived workers cannot leak lookup results across requests; forward and reverse hierarchy lookups share one bucket so invalidation covers both directions.

## Decide fast
- Use when: Storing, validating, formatting, attaching, or importing addresses / geographic areas.
- Skip when: Tenant/org identity — see organizations; contact points — see contacting.
- Owner/security: `Address`, `Addressable`, `AddressSnapshot`, and `ResolutionGap` are owner-scoped (gaps fall back to global rows for unauthenticated producers); geography reference data remains global. The attaching model and address must be resolved in the same owner context.

## Key surfaces
- Models: `Features/AddressLifecycle/Models/{Address,Addressable,AddressAreaAssignment,AddressSnapshot}`, `Features/Geography/Models/{AddressCountry,AddressArea,AddressAreaName,AddressAreaRelationship,AddressAreaRole,AddressAreaStateLink,City,State}`, `Features/PostalCodes/Models/{AddressAreaPostalCode,PostalCode}`, and `Features/ResolutionGaps/Models/ResolutionGap`.
- Actions/Services: `Contracts/AddressNavigationLinks`, `Contracts/AddressSnapshotWriter`, `Contracts/AddressAreaAliasDeleter`, `Features/ResolutionGaps/Actions/ExportResolutionGapAliasesAction`, `Contracts/AddressFormatter`, `Contracts/ResolutionGapCuration`, `Contracts/AddressAreaImporter`, `Contracts/PostalCodeAdminImporter`, `Contracts/PostalCodeImporter`, `Contracts/ResolutionGapReporter`, `Contracts/AddressNormalizer`, `Contracts/SingaporePostalCodeResolver`, `Contracts/AddressAreaWriter`, `Contracts/AddressAreaAliasWriter`, `Contracts/PostalCodeWriter`, `Contracts/AddressAreaSearch`, `Contracts/CityDatasetSeeder`, `Contracts/CountryDatasetSeeder`, `Contracts/CountryLinkSeeder`, `Contracts/AddressingDatasetSeeder`, `Contracts/StateDatasetSeeder`, `Contracts/CountryGeographySeeder`, `Contracts/AddressAssignmentWriter`, `Contracts/AddressAttachmentWriter`
- Config `addressing.php`: `owner`, `features.spatial`, `fields`, `geography.providers`, `geography.indonesia.villages`, `formatters`, `defaults`, `seed`, `area_sources`, `onemap`, `reference`, `google_places` (no `database.tables` or `models` sections; table and model configurability was removed in the canonical-table cutover)

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-country-data.md`, `06-consuming-packages.md`, `07-adoption-levels.md`, `08-package-playbooks.md`, `09-migration-recipes.md`, `10-contracts-and-examples.md`, `12-navigation-links.md`
