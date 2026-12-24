<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Alerts\Models\SignalAlertRule;
use AIArmada\Signals\Features\Alerts\Queries\AlertEvaluator;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;

uses(SignalsTestCase::class);

it('evaluates change and anomaly alerts against non-overlapping fixed baseline windows', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-02T12:00:00Z'));

    try {
        $property = TrackedProperty::query()->create(['name' => 'Alert baseline', 'slug' => 'alert-baseline', 'currency' => 'MYR']);

        foreach ([['2026-10-02T08:00:00Z', 1], ['2026-10-02T09:00:00Z', 2], ['2026-10-02T10:00:00Z', 3], ['2026-10-02T11:00:00Z', 8], ['2026-10-02T12:00:00Z', 20]] as [$at, $count]) {
            for ($i = 0; $i < $count; $i++) {
                SignalEvent::query()->create(['consent_basis' => 'anonymous',
                    'tracked_property_id' => $property->id, 'event_name' => 'custom.baseline',
                    'event_category' => 'engagement', 'occurred_at' => $at,
                ]);
            }
        }

        $rule = new SignalAlertRule([
            'tracked_property_id' => $property->id, 'metric_key' => 'events',
            'timeframe_minutes' => 60, 'operator' => '>=', 'threshold' => 200,
            'event_filters' => ['event_names' => ['custom.baseline'], 'comparison_mode' => 'percent_change', 'baseline_windows' => 3],
        ]);
        $evaluator = app(AlertEvaluator::class);
        $result = $evaluator->evaluate($rule);

        expect($result['matched'])->toBeTrue()
            ->and($result['metric_value'])->toBe(300.0)
            ->and($result['context']['current_value'])->toBe(8.0)
            ->and((float) $result['context']['baseline_mean'])->toBe(2.0);

        $rule->event_filters = ['event_names' => ['custom.baseline'], 'comparison_mode' => 'z_score', 'baseline_windows' => 3];
        $rule->threshold = 7;
        expect($evaluator->evaluate($rule)['matched'])->toBeTrue();

        $rule->event_filters = ['event_names' => ['custom.missing'], 'comparison_mode' => 'percent_change', 'baseline_windows' => 3];
        $rule->threshold = -1;
        $missing = $evaluator->evaluate($rule);
        expect($missing['matched'])->toBeFalse()
            ->and($missing['context']['comparison_available'])->toBeFalse();
    } finally {
        CarbonImmutable::setTestNow();
    }
});
