---
title: Usage
---

# Usage

`filament-signals` is the admin UI for Signals analytics and alert management.

## Dashboard

`SignalsDashboard` is the landing page for the package.

Depending on feature flags, it mounts:

- `SignalsStatsWidget` — tracked properties, observed identities, unique visitors, page views, screen views, sessions, bounced sessions, events, outcomes, alerts, and monetary totals
- `EventTrendWidget` — event and outcome trend lines with an equal-length previous-period comparison when enabled. Missing projected daily rows remain gaps in the comparison chart.

The dashboard filters select an accessible property, a date preset (`Today`, `Yesterday`, `Last 7 days`, `This week`, `Last week`, `Last 30 days`, `This month`, `Last month`, `Last 90 days`, `This quarter`, `Last quarter`, `This year`, `Last year`), or a custom bounded property-local calendar period. Comparison descriptions distinguish percentage-point changes in rates from relative changes in counts, and avoid computing relative change without a prior baseline. The pending-alert table is an owner-wide current queue, not a historical date-range report.
- `PendingSignalAlertsWidget` — unread alerts table with quick mark-read actions

## Reports

Use the report pages for:

- page views
- conversion funnels
- acquisition
- journeys
- retention
- content performance
- live activity
- goals
- devices and technology
- Event Explorer (generic event aggregates, comparisons and exports)
- Visual Heatmaps (click, rage, dead, scroll reach and approved-element overlays on approved static page snapshots)
- Visitor and Session Explorers (separate subject-view authorization)
- custom dashboards

The acquisition, conversion-funnel, content-performance, journey, retention, and Event Explorer pages can preload a compatible `SavedSignalReport`. Event Explorer settings also drive custom dashboard widgets. The Heatmaps page is intentionally a standalone screen rather than a saved `ReportPage`.

## Visual Heatmaps page

The Heatmaps page provides property, exact approved path, layout version, viewport bucket, date range (max 90 days), compatible cohort segment, map type (Clicks, Rage, Dead, Scroll reach, Elements), opacity and effective bin-resolution controls. A ready snapshot is rendered as an approved static background with a transparent Canvas 2D overlay served by an asset-registered script; there are no inline scripts, iframes, CDNs or session-replay surfaces. Accessible tables list bins and approved elements (paginated 25 default, max 100) and scroll-reach bands as percentages of observed views.

Every submitted property, path, version, viewport, segment, snapshot and element page id is revalidated server-side. Capture/refresh controls require `signal-report.heatmap.capture`; capture statuses distinguish pending, missing, failed (with authorized retry), version mismatch, outside retention, unsupported segment, no data and cohort suppression. The background image route is registered inside the authenticated Filament panel and tenant middleware boundary with short-lived signed URLs, exact owner/property checks, live property and current page-policy revalidation, and private no-store headers. Generic Event Explorer, exports/dashboards and alerts exclude experience-recording heatmap events; use this page or `HeatmapRead`.

Saved-report ids, tracked-property ids, and segment ids are sanitized against the current owner scope before the page applies them. Page views are bounded to the page's sanitized date range, and acquisition campaign search uses the attributed campaign for the active attribution model.

Monetary summaries, funnel stages, and goal rows render multi-currency totals as a joined string such as `MYR 10.00 + USD 20.00`, while single-property totals use the property's currency. Report tables format aggregate revenue with the row property's currency, and live-activity rows use the event's own currency.

## Resources

- `TrackedPropertyResource`
- `SignalGoalResource`
- `SignalSegmentResource`
- `SavedSignalReportResource`
- `SignalAlertRuleResource`
- `SignalAlertLogResource`
- `SignalInteractionRuleResource`

## Interaction rules

`SignalInteractionRuleResource` manages browser-side interaction tracking rules that map UI events to Signals events.

Each rule can target:

- an optional tracked property,
- a trigger type (`click`, `accordion`, `media`, or `youtube`),
- a CSS selector,
- an optional page-path wildcard,
- an event name and category,
- optional advanced settings,
- active state and sort order.

The list page also includes scan-assisted workflows:

- **Scan page** scans a live URL or local Blade / Livewire source files and stores a preview of candidate rules.
- **Create from preview** turns selected preview candidates into disabled or active rules.
- **Rescan route** refreshes preview candidates from a local route pattern.
- **Clear preview** removes the cached scan preview for the current operator.

Preview candidates expose selector, path pattern, and scanner-confidence metadata so operators can review the guess before promoting it to a real rule.

## Generic alert rules

Alert rules can be configured with:

- metric key,
- threshold/operator,
- timeframe and cooldown,
- event-name filters,
- event-category filters,
- event property conditions,
- database/email/webhook/Slack channels,
- named destination keys,
- inline destinations when `allow_inline_destinations` is enabled.

Named destination keys are platform-wide and are available to global alert rules. When Signals owner scoping is enabled, tenant alert rules use inline destinations instead. Inline destination entries pair a channel with its destination fields, for example a webhook URL or email recipient.

Revenue rules scoped to a tracked property inherit that property's currency. Global revenue rules show a required `Revenue currency` selector backed by `event_filters.currency`, matching the Signals model contract.

Use cart event names such as `cart.abandoned` or `cart.high_value.detected` when Signals cart integrations are enabled.

## Alert logs

Alert logs show matched metric values, threshold values, event/filter context, delivery results, channels notified, read state, owner-safe tracked property context, and linked rule context.

`PendingSignalAlertsWidget` links operators back to `SignalAlertLogResource` for the full history.

## Monetary mode

When `signals.features.monetary.enabled` is false, monetary fields and metrics are hidden where applicable.

## Report access

Report pages and the Signals dashboard require the `signal-report.view` ability on top of their feature flags. Without it the pages return 403 and stay out of navigation. Navigation stays in the configured panel group, with reports and resources grouped under parent items; the Goal performance page exposes a permission-aware `New goal` header action and the Conversion Funnel page exposes `New funnel`, both carrying the current tracked property scope. The canonical ability keys are the `AIArmada\Signals\Authorization\SignalPermission` enum cases registered under the `Signals` group in `PermissionCatalog`; model resources additionally check the canonical model permissions derived from their policy models.

## Date filter validation

The `dateFrom`/`dateTo` URL state accepts strict `Y-m-d` values only, is ordered automatically, and is clamped to a one-year span so forged values cannot 500 the page or trigger unbounded reports. Shared date presets (`Today`, `Yesterday`, `Last 7 days`, `This week`, `Last week`, `Last 30 days`, `This month`, `Last month`, `Last 90 days`, `This quarter`, `Last quarter`, `This year`, and `Last year`) are available across report pages, custom dashboards, subject explorers, and the Signals dashboard; week presets use ISO Monday–Sunday boundaries, and period-to-date presets end on today. Heatmaps exposes only the presets that fit its 90-day limit.

## Scanner bounds

Local source scans stop after 500 files, skip views larger than 256 KiB, and exclude back-office route prefixes (`admin`, `filament`, `livewire`, `horizon`, `telescope`, `pulse`, `_debugbar`, `_ignition`, `sanctum`, `api`, `up`) from the route datalist. Bulk scan actions require the interaction-rule create permission and create rules transactionally.

### Subject-level explorers

Visitor and Session Explorers are opt-in (`filament-signals.features.visitor_explorer` and `session_explorer`). Both require the `signal-report.view` and `signal-subject.view` abilities and an owner-resolved context. Select a property and calendar range, optionally a behavioural segment. Open a pseudonymous record's keyset-paginated timeline or navigate from a visitor to its sessions. No raw identity aliases, account IDs, contact details, traits, IP addresses, precise coordinates or raw property payloads are shown. This is a restricted subject-level reporting surface, not a customer profile or data export permission.

General Live Activity adds a live visitors panel backed by `LiveActivityReportRead::liveVisitors()` with selectable 1m, 5m, 15m, or 30m windows and toggleable 15-second polling. It shows distinct active visitors, active sessions, active pages, events/page views in the window, average elapsed and active session durations, visitors grouped by their current page, and aggregate `entry → current` movement flows without account/session identifiers, IP addresses, or raw properties. When the operator also has Session Explorer access, a shortcut opens it scoped to the current property and today. Use the separately authorized subject explorers for linked histories.

### Custom dashboards

Use Custom Dashboards to arrange active saved reports of any type, choose widget widths and comparisons, and apply a shared date/property/segment filter. The dashboard management actions require `signal-dashboard.manage` as well as `signal-report.view`; viewing uses `signal-report.view`. Each widget opens its source report for deeper analysis. All persisted layouts are owner-scoped; source reports remain authoritative.

### Guided analytics and visual reports

Choose a guided report in Event Explorer for acquisition, content, commerce, mobile, performance, engagement, search or geography. Presets are validated AnalyticsQuery specifications, not additional calculators. The technical editor suggests declared event names from the catalog, and the existing saved-report editor remains available for reusable definitions. Descriptions identify observation counts, distinct-group caveats and metric units. The executive dashboard links to scoped reports with the active date/property selection. Funnel bars and the cohort matrix use the exact report values; unobservable retention remains unavailable. Custom dashboards render scalar KPIs, chronological daily trends or breakdown charts alongside exact values and supported additive comparisons. Visual heatmaps are not a dashboard widget; they are reported only through the dedicated Heatmaps page and `HeatmapRead`. Missing daily observations are gaps rather than zero. Monetary numeric queries report minor units and retain currency boundaries.

### Data health and report delivery

Analytics Data Health shows the current retained receipt counts, queue age, projection backlog, and recent processing/refresh timestamps for the selected property or all accessible properties. It is a manually refreshed operational snapshot rather than a date-range report. Pending work may make recent dashboard totals incomplete; no refresh is shown as no observation. It uses the same scoped ingestion health query as the CLI.

Enable `filament-signals.features.report_operations` to use **Delivery** on a saved report or open **Report Exports and Schedules** directly. Report viewers with export permission can queue CSV or JSON for any active report saved for one property. Choose the dates for a one-time export. The report uses saved settings and filters. Event Explorer also supports ad hoc queries. Your inbox shows each report name, period, status and expiry. Only the requester can download the file.

Users with schedule permission can choose daily or weekly delivery, remove their schedules and select authorized notification destinations. Signals checks permissions again at generation and download. The HTTP API has its own `signals.http.exports_enabled` switch. Filament actions use the Signals export service for calculated metrics and privacy-filtered aggregates.
