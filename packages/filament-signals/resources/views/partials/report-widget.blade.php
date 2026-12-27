<p class="text-sm text-gray-500">{{ \AIArmada\Signals\Support\SavedSignalReportDefinition::reportTypeOptions()[$widget['report_type']] }}</p>
@foreach (['current' => 'Current period', 'previous' => 'Previous period'] as $period => $label)
    @if ($widget[$period] !== null)
        @php($result = $widget[$period])
        <h4 class="mt-2 text-sm font-medium">{{ $label }}</h4>
        @if ($result['truncated'])
            <p class="text-xs text-warning-600">Showing the first 100 values. Open the report for more detail.</p>
        @endif
        <div class="signals-widget-values">
            @forelse ($result['rows'] as $row)
                @php($dimensions = $row['dimensions'])
                @php($metric = $dimensions['metric'])
                @php($group = array_diff_key($dimensions, array_flip(['metric', 'tracked_property_id', 'event', 'optional', 'currency'])))
                @if (isset($group['category'], $group['name']))
                    @php($categoryLabel = match ($group['category']) {
                        'device_type' => 'Device type',
                        'browser' => 'Browser',
                        'os' => 'Operating system',
                        'device_brand' => 'Device brand',
                        default => ucfirst(str_replace('_', ' ', (string) $group['category'])),
                    })
                    @php($group = ['category' => $categoryLabel . ': ' . $group['name']])
                @endif
                @if (isset($dimensions['tracked_property_id']) && $widget['property_id'] === null)
                    @php($group = ['property' => $this->propertyLabels[$dimensions['tracked_property_id']] ?? 'Unavailable property', ...$group])
                @endif
                @if (isset($group['days']))
                    @php($group['days'] .= $group['days'] === '1' ? ' day' : ' days')
                @endif
                @if (isset($group['step']))
                    @php($group['step'] = 'Step ' . $group['step'] . ($dimensions['optional'] === 'yes' ? ' (optional)' : ''))
                @endif
                @if ($loop->first || $group !== $previousGroup)
                    <h5 class="text-sm font-semibold">{{ implode(' · ', array_filter($group, fn ($value) => $value !== null && $value !== '')) }}</h5>
                @endif
                @php($previousGroup = $group)
                <div class="flex justify-between text-sm">
                    <span>{{ $metric === 'revenue_minor' ? $this->monetaryValueLabel() : ucfirst(str_replace('_', ' ', $metric)) }}</span>
                    @if ($metric === 'revenue_minor')
                        <strong class="tabular-nums">{{ $row['value'] === null ? '—' : $this->formatMoney((int) $row['value'], $dimensions['currency'] ?? null) }}</strong>
                    @elseif ($metric === 'average_duration_seconds')
                        <strong class="tabular-nums">{{ $row['value'] === null ? '—' : $this->formatAggregateNumber($row['value']) . 's' }}</strong>
                    @elseif (str_contains($metric, 'rate'))
                        <strong class="tabular-nums">{{ $row['value'] === null ? '—' : number_format((float) $row['value'], 2) . '%' }}</strong>
                    @else
                        <strong class="tabular-nums">{{ $dimensions['currency'] ?? '' }} {{ $row['value'] === null ? '—' : $this->formatAggregateNumber($row['value']) }}</strong>
                    @endif
                </div>
                @if ($metric === 'rate_from_start' && $row['value'] !== null)
                    <progress aria-label="Rate from start at {{ $dimensions['stage'] }}" max="100" value="{{ $row['value'] }}"></progress>
                @endif
            @empty
                <p class="text-sm text-gray-500">No matching observations for this period.</p>
            @endforelse
        </div>
    @endif
@endforeach
