<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Insights',
    ],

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
        'properties' => true,
        'goals' => true,
        'segments' => true,
        'saved_reports' => true,
        'alert_rules' => true,
        'alert_logs' => true,
        'interaction_rules' => true,
        'devices_report' => true,
        'event_explorer' => true,
        'visitor_explorer' => false,
        'session_explorer' => false,
        'custom_dashboards' => true,
        'widgets' => true,
        'trend_chart' => true,
        'pending_alerts_widget' => true,
    ],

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
            'properties' => 30,
            'goals' => 31,
            'segments' => 31,
            'saved_reports' => 32,
            'alert_rules' => 33,
            'alert_logs' => 34,
            'interaction_rules' => 35,
        ],
    ],
];
