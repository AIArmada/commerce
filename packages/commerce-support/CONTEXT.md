---
title: Commerce Support Context
package: commerce-support
status: current
surface: foundation
family: foundation
keywords:
  - owner-scope
  - contracts
  - targeting
  - webhooks
  - health
  - money
  - primitives
---

# Commerce Support Context

## Snapshot
- Composer: `aiarmada/commerce-support`
- Role: Shared foundation: owner scoping, contracts, targeting engine, webhooks, health, money, reference data.
- Triggers: owner-scope, contracts, targeting, webhooks, health, money, primitives
- Search first: `src/Features, src/Models, src/Actions, src/Support, src/Contracts, src/Targeting, config, docs`
- Related: `authz`, `filament-authz`, `filament-commerce-support`
- Paired: `filament-commerce-support` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-commerce-support/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-commerce-support`.
- Update `docs/*.md` in the same pass when public behavior or config changes.
- Pinned HTTP transport refuses custom Guzzle handler/stream options and non-default clients: they silently drop `CURLOPT_RESOLVE`, which would unenforce the DNS pin (`Drivers/Http/PinnedHttpClient`).
- Currency conversion is reporting-only: converted totals are integer-minor-unit approximations and must never drive balances or payouts; totals return null when any leg lacks a rate. Rates are units per one base unit; unknown, zero, and negative rates resolve to null.
- `file-upload-tabs.js` works around Filament 5 FilePond initializing only when its root is visible inside Schema Tabs; keep the shared hook at the Filament seam and re-test it on Filament upgrades.
- Dependency migrations register without consulting live tables: providers boot before migrate:fresh/refresh/reset drop anything, so idempotent `up()` methods carry runtime safety.

## Decide fast
- Use when: Cross-package primitives or owner-boundary questions — read first.
- Skip when: Domain logic — go to the owning package.
- Owner/security: Defines the owner boundary (HasOwner, OwnerScope, OwnerContext).

## Key surfaces
- Models: `Features/ReferenceData/Models/{Currency,Language,Timezone}`, `Features/UserPreferences/Models/{NotificationPreference,SavedSearch}`, `Features/Reporting/Models/Report`, `Tag`
- Actions/Services: `Actions/DiscoverCommerceMigrationPublishTagsAction`, `Actions/DiscoverCommercePublishTagsAction`, `Actions/EnsureCustomGuidelinesSymlinkAction`, `Features/Webhooks/Actions/ProcessWebhookCallAction`, `Actions/ResolveOwnedModelOrFailAction`, `Actions/ResolveProjectRootAction`, `Features/ReferenceData/Actions/{SeedCurrenciesAction,EloquentReferenceDataWriteApi}`, `Features/ReferenceData/Api/{ReferenceDataApi,ReferenceDataWriteApi}`
- Config `commerce-support.php`: `database`, `morph_key_type`, `tables`, `saved_searches`, `reports`, `notification_preferences`, `languages`, `currencies`, `timezones`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-payment-contracts.md`, `06-targeting-engine.md`, `07-auditing-logging.md`, `08-webhooks.md`, `09-health-checks.md`, `10-traits-utilities.md`, `11-isolation-primitives.md`, `12-actions.md`, `13-reference-data.md`, `14-multi-tenancy.md`
