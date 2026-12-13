<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;

final class ExplorerPresets
{
    /** @return array<string, array{label: string, description: string, settings: array<string, mixed>}> */
    public static function definitions(): array
    {
        return [
            'traffic' => ['label' => 'Audience by acquisition channel', 'description' => 'Distinct visitors by observed source and medium. A visitor can appear in more than one group; do not sum groups as unique visitors.', 'settings' => ['metric' => 'visitors', 'dimensions' => ['source', 'medium']]],
            'content' => ['label' => 'Web page views by path', 'description' => 'Recorded page-view events by normalized path.', 'settings' => ['event_names' => ['page_view'], 'metric' => 'count', 'dimensions' => ['path']]],
            'outcomes' => ['label' => 'Business outcomes by event', 'description' => 'Count of recorded conversion events, not distinct converted visitors.', 'settings' => ['metric' => 'conversions', 'dimensions' => ['event_name']]],
            'commerce' => ['label' => 'Commerce activity by event', 'description' => 'Counts of recorded commerce events. These are not ordered funnel stages; use Conversion Funnel for drop-off.', 'settings' => ['metric' => 'count', 'event_names' => ['cart.item.added', 'checkout.started', 'checkout.completed', 'order.paid', 'order.refunded'], 'dimensions' => ['event_name']]],
            'net-revenue' => ['label' => 'Net tracked value by currency', 'description' => 'Net tracked monetary observations in currency minor units. Do not combine currencies or treat telemetry as the financial ledger.', 'settings' => ['metric' => 'sum', 'field' => 'net_revenue_minor', 'dimensions' => ['currency']]],
            'client-activity' => ['label' => 'Activity by client origin and transport', 'description' => 'Observed events grouped by reported client origin and transport. Missing or unsupported classifications appear as unknown; these are not authenticated device identities.', 'settings' => ['metric' => 'count', 'dimensions' => ['client_origin', 'client_transport']]],
            'client-versions' => ['label' => 'Activity by platform and app version', 'description' => 'Observed events grouped by client platform and app version. Web or unversioned observations may have an unknown app version.', 'settings' => ['metric' => 'count', 'dimensions' => ['client_platform', 'app_version']]],
            'mobile-screens' => ['label' => 'Mobile screen views by platform', 'description' => 'Recorded screen observations grouped by screen and platform.', 'settings' => ['event_names' => ['custom.mobile.screen'], 'metric' => 'count', 'dimensions' => ['screen', 'client_platform']]],
            'mobile-errors' => ['label' => 'Mobile error observations by build', 'description' => 'Sanitized error observations by build and category, not an error rate.', 'settings' => ['event_names' => ['custom.mobile.error'], 'metric' => 'count', 'dimensions' => ['app_build', 'error_kind']]],
            'web-errors' => ['label' => 'Web error observations by release', 'description' => 'Sanitized error observations by release and category, not an error rate.', 'settings' => ['event_names' => ['custom.performance.error'], 'metric' => 'count', 'dimensions' => ['release_version', 'error_kind']]],
            'lcp' => ['label' => 'Slow pages — p95 LCP (ms)', 'description' => '95th percentile navigation-level Largest Contentful Paint in milliseconds. Requires opted-in performance telemetry; excludes unsupported observations.', 'settings' => ['event_names' => ['custom.performance.metric'], 'metric' => 'percentile', 'percentile' => 95, 'field' => 'properties.metric_value', 'dimensions' => ['path', 'release_version'], 'conditions' => [['field' => 'properties.metric_name', 'operator' => 'equals', 'value' => 'LCP'], ['field' => 'properties.metric_unit', 'operator' => 'equals', 'value' => 'ms']]]],
            'engagement' => ['label' => 'Interaction and engagement observations', 'description' => 'Observed engagement events by interaction key. Counts do not represent unique people or causal impact.', 'settings' => ['event_names' => ['custom.engagement.impression', 'custom.engagement.rage_click', 'custom.engagement.dead_click', 'custom.engagement.form_start', 'custom.engagement.form_complete', 'custom.engagement.form_abandon'], 'metric' => 'count', 'dimensions' => ['event_name', 'interaction_key']]],
            'search' => ['label' => 'Search and no-result observations', 'description' => 'Counts of searches and searches with no results. Search text is not collected.', 'settings' => ['event_names' => ['custom.engagement.search', 'custom.engagement.search_empty'], 'metric' => 'count', 'dimensions' => ['event_name']]],
            'geography' => ['label' => 'Audience by approximate country', 'description' => 'Distinct visitor actors by approximate country, not precise location. Grouped visitors are not additive.', 'settings' => ['metric' => 'visitors', 'dimensions' => ['approximate_country']]],
        ];
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_map(static fn (array $preset): string => $preset['label'], self::definitions());
    }

    /** @return array<string, mixed>|null */
    public static function settings(string $preset): ?array
    {
        $settings = self::definitions()[$preset]['settings'] ?? null;

        if ($settings === null || ($preset === 'net-revenue' && ! config('signals.features.monetary.enabled', true))) {
            return null;
        }

        return $settings;
    }

    /** @return array<string, string> */
    public static function availableOptions(): array
    {
        return array_filter(self::options(), static fn (string $preset): bool => self::settings($preset) !== null, ARRAY_FILTER_USE_KEY);
    }

    /** @param array<string, mixed> $settings */
    public static function describe(array $settings): string
    {
        $metric = $settings['metric'] ?? 'count';

        return match ($metric) {
            'count' => 'Event count',
            'visitors' => 'Distinct visitor actors (non-additive across groups)',
            'sessions' => 'Distinct sessions (non-additive across groups)',
            'conversions' => 'Conversion events',
            'conversion_rate' => 'Conversion rate',
            'event_ratio' => 'Event ratio',
            'frequency' => 'Events per visitor',
            'dau_wau', 'dau_mau' => 'Stickiness',
            'distinct' => 'Distinct dimension values',
            default => is_string($metric) && in_array($metric, AnalyticsQuery::METRICS, true)
                ? ucfirst($metric) . ' · ' . (is_string($settings['field'] ?? null) ? $settings['field'] : 'selected field')
                : 'Selected metric',
        };
    }
}
