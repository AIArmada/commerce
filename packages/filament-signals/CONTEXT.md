---
title: Filament Signals Context
package: filament-signals
status: current
surface: filament
family: analytics-and-events
keywords:
  - filament
  - analytics-ui
  - funnel
  - alerts
---

# Filament Signals Context

## Snapshot
- Composer: `aiarmada/filament-signals`
- Role: Filament analytics UI: dashboards, reports, goals/segments/alerts.
- Triggers: filament, analytics-ui, funnel, alerts
- Search first: `src/Features, src/Platform, src/Contracts, src/Drivers, config, docs`
- Related: `signals`, `growth`, `filament-growth`
- Paired: `signals` (core domain owner)

## Read next
1. `docs/01-overview.md`
2. `docs/03-configuration.md`
3. `docs/04-usage.md`
4. `docs/99-troubleshooting.md`
5. `../signals/CONTEXT.md` when the change crosses UI/domain
6. `docs/02-installation.md` when setup or publishing changes are involved

## Guardrails
- Adapter only: no domain models/actions/calculations. Keep all business rules in `signals`.
- Filament tenancy is not a security boundary; revalidate every submitted ID server-side (owner scope).
- If behavior or calculations change, move them to `signals` and keep this package UI-only.
- Update `docs/*.md` in the same pass when public behavior or config changes.

## Decide fast
- Use when: Analytics dashboards UI.
- Skip when: Ingestion/rollups — see signals.
- Owner/security: Filament adapter.

## Key surfaces
- Resources: `SavedSignalReportResource`, `SignalAlertLogResource`, `SignalAlertRuleResource`, `SignalGoalResource`, `SignalInteractionRuleResource`, `SignalSegmentResource`, `TrackedPropertyResource`
- Reporting pages: `EventExplorer`, `VisitorExplorer`, `SessionExplorer`, `SubjectExplorerPage`, `CustomDashboards`, `DataHealth` (includes Privacy posture panel backed by `IngestionHealthRead::snapshot()['privacy']`), `ReportOperations`, `PageViewsReport`, `ConversionFunnelReport`, `AcquisitionReport`, `JourneyReport`, `RetentionReport`, `ContentPerformanceReport`, `LiveActivityReport`, `GoalsReport`, `DevicesReport`, `Heatmaps`. All authorization and calculations delegate to Signals; pages enforce access independently. `SignalsStatsWidget` consumes `PrivacyPostureRead` for dynamic activity copy.
- Heatmaps adapter: `Features/Reporting/EntryPoints/Filament/Pages/Heatmaps` plus `EntryPoints/Http/HeatmapSnapshotController` and Blade/JS partials. It delegates to Signals `HeatmapRead`, `PageSnapshotRead`, `PageSnapshotAdministration`; it never runs Chromium or reads private storage paths directly. Signed image URLs require `signal-report.view`; capture/retry requires `signal-report.heatmap.capture`.
- Feature boundaries: `Features/Configuration`, `Features/Reporting`, `Features/Alerts`. Filament entry points use Signals administration APIs for mutations; scanning and preview state belong to Configuration.
- Config `filament-signals.php`: `navigation.group`, `features` (`dashboard`, `page_views`, `conversion_funnel`, `acquisition`, `journeys`, `retention`, `content_performance`, `live_activity`, `goals_report`, `devices_report`, `event_explorer`, `visitor_explorer`, `session_explorer`, `custom_dashboards`, `data_health`, `report_operations`, `heatmaps`, `properties`, `goals`, `segments`, `saved_reports`, `alert_rules`, `alert_logs`, `interaction_rules`, `widgets`, `trend_chart`, `pending_alerts_widget`, `exclude_panel_from_browser_tracking`), `resources.labels` (`outcomes`, `monetary_value`), `resources.navigation_sort`

## Docs map
- Start: `01-overview` → `03-configuration` → `04-usage` → `99-troubleshooting`
- Deep dives: `05-customization.md`
