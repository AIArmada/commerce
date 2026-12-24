---
title: Configuration
---

# Configuration

Configuration is defined in `config/filament-signals.php`.

## Navigation

```php
'navigation' => [
    'group' => 'Insights',
],
```

## Features

Each feature flag controls whether corresponding pages/resources/widgets are registered.

```php
'features' => [
    'dashboard' => true,
    'page_views' => true,
    'conversion_funnel' => true,
    'acquisition' => true,
    'journeys' => true,
    'retention' => true,
    'content_performance' => true,
    'live_activity' => true,
    'goals_report' => true,
    'devices_report' => true,
    'event_explorer' => true,
    'visitor_explorer' => false,
    'session_explorer' => false,
    'custom_dashboards' => true,
    'data_health' => true,
    'report_operations' => true,
    'properties' => true,
    'goals' => true,
    'segments' => true,
    'saved_reports' => true,
    'alert_rules' => true,
    'alert_logs' => true,
    'interaction_rules' => true,
    'widgets' => true,
    'trend_chart' => true,
    'pending_alerts_widget' => true,
    'exclude_panel_from_browser_tracking' => true,
],
```

`devices_report` controls registration of the Devices & Technology page.

Dashboard widget flags are split out so you can roll them out independently:

- `widgets` — summary stats cards
- `trend_chart` — event/outcome line chart widget
- `pending_alerts_widget` — unread alerts table widget

`saved_reports` controls registration of the `SavedSignalReportResource`, which supported report pages can reuse to preload filter state.

`exclude_panel_from_browser_tracking` (default `true`) suppresses Signals browser tracker injection on Filament panel routes via persistent panel middleware (`ConfigureFilamentSignalsRequest`), which also replays on Livewire update requests. In single-tenant setups (`commerce-support.owner.enabled = false` and `signals.owner.enabled = false`) with no resolved owner, that middleware establishes explicit global request context (`OwnerContext::setForRequest(null)`), while multi-tenant and hybrid panels continue to fail closed.

`report_operations` controls both registration and export/schedule access for the Filament Report Operations UI independently of the HTTP API's `signals.http.exports_enabled` flag.

Feature flags in this plugin only control whether the Filament UI is registered. Some data surfaces still depend on upstream Signals package settings such as `signals.features.ua_parsing.enabled`, `signals.features.ip_tracking.mode`, `signals.features.privacy.purposes.*`, `signals.reporting.privacy.*`, and `signals.features.monetary.enabled`.

The `DataHealth` page renders a **Privacy posture** section sourced from `IngestionHealthRead::snapshot()['privacy']` (backed by `PrivacyPostureRead`), displaying per-purpose policies, identifier strategy, IP treatment mode (plus prefix bits or rotation days), policy version/profile, cohort suppression threshold and scope, GPC/DNT modes and applied state, relaxed-mode notices, warnings, and fail-closed configuration errors. The click-distribution heatmap partial derives its minimum distinct-actor threshold copy dynamically from `PrivacyPostureRead` (and explicitly states when `min_cohort_size = 0` disables cohort suppression).

The interaction-rule scanner only fetches public `http` or `https` pages on standard ports. URLs containing credentials, internal hostnames, private/reserved IP addresses, or redirects are rejected before content is scanned.

## Resources

```php
'resources' => [
    'labels' => [
        'outcomes' => 'Outcomes',
        'monetary_value' => 'Monetary Value',
    ],
    'navigation_sort' => [
        'dashboard' => 10,
        'page_views' => 15,
        'conversion_funnel' => 16,
        'acquisition' => 17,
        'journeys' => 18,
        'retention' => 19,
        'content_performance' => 20,
        'live_activity' => 21,
        'goals_report' => 22,
        'devices_report' => 23,
        'event_explorer' => 24,
        'visitor_explorer' => 25,
        'session_explorer' => 26,
        'custom_dashboards' => 27,
        'data_health' => 28,
        'report_operations' => 29,
        'properties' => 30,
        'goals' => 31,
        'segments' => 31,
        'saved_reports' => 32,
        'alert_rules' => 33,
        'alert_logs' => 34,
        'interaction_rules' => 35,
    ],
],
```

`labels` are consumed by UI helpers such as `SignalsUiConfig`.

When `signals.features.monetary.enabled` is false, the `monetary_value` label remains configurable but the related UI is intentionally hidden.
