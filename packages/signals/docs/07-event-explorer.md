---
title: Generic event analytics
---

# Generic event analytics

Use the Ingestion feature's AnalyticsRead contract with an AnalyticsQuery specification. It executes owner-scoped PostgreSQL aggregation over retained observations and shares the existing local calendar ranges, visitor definition and segment condition compiler. No arbitrary SQL or unrestricted dimension identifiers are accepted.

```php
$result = app(AnalyticsRead::class)->query(new AnalyticsQuery(
    from: '2026-10-01',
    until: '2026-10-31',
    propertyId: $propertyId,
    eventNames: ['custom.video.completed'],
    metric: 'percentile',
    field: 'properties.duration',
    dimensions: ['day'],
    percentile: 95,
));
```

Allowed operations include count, distinct values, distinct visitors and observed sessions, conversions, converted-visitor rate, sum, average, minimum, maximum, median and percentile. Numeric JSON aggregates exclude strings and non-numeric values. The result preserves database numeric values as strings and missing aggregates as null. Monetary aggregation requires a single property or a currency breakdown; no conversion is performed. Daily time series require a selected property and use its local calendar. Results contain at most 500 groups and explicitly indicate truncation. A date range spans at most 366 days, event names at most 50 and conditions at most 20. Historical raw data may already have been pruned; this API is not a replacement for retained daily rollups.

The Filament Event Explorer exposes the same query specification. Use Configure query for ad hoc analysis, or create an Event Explorer saved report with the same settings and select it from the report header. The server validates each specification, and the view indicates truncated result sets. Monetary values are minor units; a cross-property monetary query must break down by currency.
