<?php

declare(strict_types=1);

namespace AIArmada\FilamentSignals\Features\Reporting\Support;

use AIArmada\FilamentSignals\Platform\SignalsModelReferenceGuard;
use AIArmada\FilamentSignals\Platform\TrackedPropertyMutationGuard;
use AIArmada\Signals\Features\Reporting\Models\SignalGoal;
use AIArmada\Signals\Features\Reporting\Models\SignalSegment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SavedSignalReportMutationGuard
{
    public function __construct(
        private readonly SignalsModelReferenceGuard $referenceGuard,
        private readonly TrackedPropertyMutationGuard $propertyGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function sanitize(array $data): array
    {
        $data = $this->propertyGuard->sanitize($data);
        $data['signal_segment_id'] = $this->sanitizeSignalSegmentId($data['signal_segment_id'] ?? null);

        if (array_key_exists('settings', $data)) {
            // Hidden settings sections from another (previously selected) report
            // type can linger in form state; keep only keys the target type accepts.
            $rawSettings = $data['settings'];
            $settings = is_array($rawSettings)
                ? array_intersect_key($rawSettings, array_flip($this->allowedSettingKeys($data['report_type'] ?? null)))
                : $rawSettings;

            $data['settings'] = $settings === [] ? null : $settings;
        }

        if (! is_array($data['settings'] ?? null)) {
            return $data;
        }

        /** @var array<string, mixed> $settings */
        $settings = $data['settings'];

        if (! is_array($settings['funnel_steps'] ?? null)) {
            return $data;
        }

        $trackedPropertyId = is_string($data['tracked_property_id']) && $data['tracked_property_id'] !== ''
            ? $data['tracked_property_id']
            : null;

        /** @var array<int, mixed> $funnelSteps */
        $funnelSteps = $settings['funnel_steps'];

        foreach ($funnelSteps as $index => $step) {
            if (! is_array($step)) {
                continue;
            }

            $goalSlug = $step['goal_slug'] ?? null;
            if (! is_string($goalSlug) || $goalSlug === '') {
                continue;
            }

            $goal = SignalGoal::query()
                ->forOwner()
                ->where('slug', $goalSlug)
                ->where('is_active', true)
                ->when(
                    $trackedPropertyId !== null,
                    fn (Builder $query): Builder => $query->where(function (Builder $goalQuery) use ($trackedPropertyId): void {
                        $goalQuery->where('tracked_property_id', $trackedPropertyId)
                            ->orWhereNull('tracked_property_id');
                    }),
                )
                ->first();

            if ($goal instanceof SignalGoal) {
                continue;
            }

            throw ValidationException::withMessages([
                sprintf('data.settings.funnel_steps.%d.goal_slug', $index) => 'Selected goal is not accessible.',
            ]);
        }

        return $data;
    }

    /** @return list<string> */
    private function allowedSettingKeys(mixed $reportType): array
    {
        return match ($reportType) {
            'conversion_funnel' => [
                'funnel_steps',
                'funnel_actor',
                'funnel_order',
                'funnel_breakdown',
                'conversion_window_minutes',
                'step_window_minutes',
            ],
            'acquisition' => ['attribution_model', 'lookback_days', 'conversion_event_name'],
            'journey', 'content_performance' => ['breakdown_dimension'],
            'retention' => ['retention_mode', 'retention_windows', 'retention_interval_days', 'return_event_name'],
            'event_explorer' => ['event_names', 'metric', 'field', 'dimensions', 'conditions', 'percentile', 'limit'],
            default => [],
        };
    }

    private function sanitizeSignalSegmentId(mixed $signalSegmentId): ?string
    {
        if ($signalSegmentId === null || $signalSegmentId === '') {
            return null;
        }

        if (! is_string($signalSegmentId) || ! Str::isUuid($signalSegmentId)) {
            throw ValidationException::withMessages([
                'data.signal_segment_id' => 'Selected segment is not accessible.',
            ]);
        }

        try {
            $this->referenceGuard->findOrFail(
                SignalSegment::class,
                $signalSegmentId,
                includeGlobal: false,
                message: 'Selected segment is not accessible.',
            );
        } catch (AuthorizationException | InvalidArgumentException) {
            throw ValidationException::withMessages([
                'data.signal_segment_id' => 'Selected segment is not accessible.',
            ]);
        }

        return $signalSegmentId;
    }
}
