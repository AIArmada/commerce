---
title: Signals Context
package: signals
status: current
surface: analytics
family: analytics-and-events
keywords:
  - analytics
  - event-tracking
  - funnel
  - session
  - alert
---

# Signals Context

## Snapshot
- Composer: `aiarmada/signals`
- Role: Privacy-first behavioural analytics: ingestion, sessions, rollups, goals, alerts, reports.
- Triggers: analytics, event-tracking, funnel, session, alert
- Search first: `src/Features, src/Support, src/Platform, config, docs`
- Related: `filament-signals`, `growth`, `cart`, `checkout`, `orders`, `affiliates`, `links`
- Paired: `filament-signals` (Filament admin adapter)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../filament-signals/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Owns models, actions, services, events, calculations, and persistence rules.
- If admin UI changes too, audit `filament-signals`.
- Update `docs/*.md` in the same pass when public behavior or config changes.

- Reverse geocoding tries injected geocoders in order and stops at the first success. Standard location data and application enrichment commit together; an enrichment failure rolls back the location write and permits retry. A previously enriched session does not execute the pipeline again. Bind custom enrichment through `SignalLocationResolverContract` and the geocoder through `ReverseGeocoderContract`; the internal Action receives its ordered dependencies at construction.

## Decide fast
- Use when: Tracking or reporting behaviour.
- Skip when: Experiments — see growth; admin UI — see filament-signals.
- Owner/security: Owner-scoped + CrossTenantQuery.

## Key surfaces
- Models: `SavedSignalReport`, `SignalAlertDelivery`, `SignalAlertLog`, `SignalAlertRule`, `SignalDailyMetric`, `SignalEvent`, `SignalGoal`, `SignalIdentity`, `SignalInteractionRule`, `SignalSegment`, `SignalSession`, `TrackedProperty`
- Feature boundaries: `Features/Ingestion`, `Features/Reporting`, `Features/Alerts`, `Features/Browser`. Use each feature's `Api` for cross-feature calls; mutations belong in `Actions`.
- Config `signals.php`: `database`, `table_prefix`, `tables`, `tracked_properties`, `identities`, `sessions`, `events`, `interaction_rules`, `daily_metrics`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-reporting-and-alerts.md`
