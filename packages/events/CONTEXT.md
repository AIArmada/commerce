---
title: Events Context
package: events
status: current
surface: domain
family: analytics-and-events
keywords:
  - event
  - venue
  - occurrence
  - registration
  - check-in
  - waitlist
---

# Events Context

## Snapshot
- Composer: `aiarmada/events`
- Role: Modular Dune events domain: 9 features (`Catalog`, `Venues`, `Taxonomy`, `Registrations`, `Attendance`, `Commerce`, `Changes`, `Governance`, `Search`), pure `Contracts`/`Data`, external `Drivers`, and shared `Platform` primitives.
- Triggers: event, venue, occurrence, registration, check-in, waitlist
- Search first: `src/Features, src/Contracts, src/Data, src/Drivers, src/Platform, config, docs`
- Related: `filament-events`, `ticketing`, `seating`, `products`, `customers`, `orders`
- Paired: `filament-events` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-events/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Modular Dune layout: every durable `table:*` resource has exactly one owning feature listed in `src/Features/<Feature>/feature.json`; only that feature's `Actions`/`Persistence` classes may write it.
- Events models and base migrations own fixed logical tables (61 names, e.g. `events`, `venues`, `event_series_items`); there is no `events.database.tables` remapping. Native connection prefixes determine physical names, including raw partial/GIN index names.
- Public surface is scalar-ID based: `Contracts` interfaces (`RegistrationServiceInterface`, `EventLifecycleWorkflow`, `EventCheckInService`, …), feature `Api` contracts (`CatalogApi`, `RegistrationsApi`, `AttendanceApi`, `ChangesApi`, `GovernanceApi`), and immutable `Data` DTOs/enums. Never return Eloquent models from `Api`/`Contracts`.
- `src/Platform` owns `ModelResolver` (fixed final-model registry for Event/Occurrence/Session/Registration/Question/Attendance/Submission/Update/Venue/VenueSpace; config-backed defaults for the remaining final models), `ExtensionRegistry` (slots `events.cascade-delete`, `events.clone-scope`), `EventWriteGuard`, `FeatureCatalog`, and the ownership scoping traits; `Platform` must never import concrete `Features` or `Drivers`.
- `EventOrganizer` is an event-scoped organizer role/profile, not a tenant organization or a replacement for shared `persons.Person`.
- All Events models are final, including `Event`, `EventOccurrence`, `EventSession`, `EventRegistration`, `EventRegistrationQuestion`, `EventAttendance`, `EventSubmission`, `EventUpdate`, `Venue`, and `VenueSpace`; their `events.models.*` config keys and subclass bindings are removed. Use metadata, form-extension `metadata.*` fields, `events.owner` config, or feature API seams instead of replacement subclasses. Feature modules register policies against the final classes.
- Form-extension fields persist through `ManageEventAction`/occurrence actions only when declared on the final model's `$fillable`; owner/system IDs and lifecycle states/timestamps stay protected. `EventTerm` extensions use dotted `metadata.*`, merged on edit.
- Keep root `vendor/bin/dune architecture` and root PHPStan green; do not suppress violations.
- If admin UI changes too, audit `filament-events`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Event lifecycle contracts
- Clone media only after the outer database transaction commits; storage is not transactional.
- Language and involvement synchronization replaces rows only in the persisted event/occurrence/session scope. Preserve organizers unless explicitly included in the role filter; reject roles outside it. Resolve scope from persisted identity, not dirty attributes.
- Primary occurrence schedule changes for published, postponed, delayed and rescheduled occurrences use the lifecycle workflow, including open-ended schedules. Live or terminal occurrences refuse schedule changes; identical schedules are no-ops while non-schedule attributes can change.
- EventSeriesItem is the aggregate model; EventSeriesItemPivot is the native BelongsToMany adapter. Non-unique event slugs resolve to the earliest created match. Default translations follow HasCommerceTranslations::translate().
- Provider webhook confirmation completes asynchronous registration refunds. Orders remain the financial source of truth; restore only ticket inventory represented by the refunded registration, not all admissions on the order. Genuinely free tickets are determined from catalog price, not discounted order totals; they always enforce capacity even in a mixed scope, whereas paid tickets discounted to zero retain paid semantics.
- Ticketing owns component discovery; Events owns the registration projection. Acquire capacity locks parent-first (event, occurrence, session). Waitlist promotion preserves request order and stops at the first reservation that cannot fit.
- Interested registrations do not reserve seats; confirmation does. Initial imports may choose a registered state, but subsequent transitions record lifecycle time. Temporary-state restoration can preserve the original lifecycle timestamp; same-state transitions prepare timestamps for explicit persistence. Cache Spatie state configuration to avoid repeated directory scans on every attribute read.
- Question ordering is independent for each event/occurrence/session. Only null is a valid empty facility place ID; malformed values must not bypass existence checks. A space with attached facilities cannot be moved to another venue until those facilities are removed.

## Decide fast
- Use when: Event scheduling, venues, registrations, attendance, governance, search indexing.
- Skip when: Ticket inventory/pricing — see ticketing; seat maps — see seating; shared human identity — see persons.
- Owner/security: event roots use `commerce-support` `HasOwner`; event children inherit the event boundary through `Platform\ScopesByEventOwner` (`event_owner` scope); venue/taxonomy catalogs are intentional global vocabularies.

## Key surfaces
- Features: `Catalog` (events/occurrences/sessions/involvements/series/templates), `Venues`, `Taxonomy`, `Registrations`, `Attendance`, `Commerce` (checkout/orders/ticketing bridge), `Changes`, `Governance` (submissions/moderation/escalations), `Search`.
- Api contracts: `Features\Catalog\Api\CatalogApi` (read) / `CatalogWriteApi` (write), `Features\Registrations\Api\RegistrationsApi` (read) / `RegistrationsWriteApi` (write) (+ `RegistrationSummary`, `EventRegistrationParticipantData`, `EventRegistrationOrderItemRef`), `Features\Attendance\Api\AttendanceApi`, `Features\Changes\Api\ChangesApi` (read) / `ChangesWriteApi` (write), `Features\Governance\Api\GovernanceApi` (read) / `GovernanceWriteApi` (write).
- Contracts: `RegistrationServiceInterface`, `EventLifecycleWorkflow`, `EventCheckInService`, `EventCloneService`, `EventTemplateService`, `EventModerationWorkflow`, `EventSubmissionConverter`, `EventTaxonomyHierarchy`, `EventPassIssuanceService`, plus resolver/driver seams.
- Drivers: `TicketingDriver`, `SeatingDriver`, `OrdersDriver`, `CartCheckoutDriver`, `AuthzDriver`, `EventChangeNoticeNotificationDriver`, `DefaultEventDisplayTimezoneDriver`, `DefaultEventSearchPayloadDriver`, and null-object fallbacks.
- Config `events.php`: `models` (remaining 13 keys, all `null`, per-app defaults via `events.models.*`; the ten final-model keys are removed), `features` (`owner`, `free_only`, `auto_allocate_seats`, …), `defaults`, `media`, `lifecycle`, `sync`, `attribute_sync`, `search`, `change_notices`, `integrations`, `notifications`.

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-taxonomy-hierarchy.md`, `06-venue-facilities.md`
