<x-filament-panels::page class="signals-report">
    @php
        $summary = $this->getSummary();
        $stages = $this->getStages();
    @endphp

    <div class="space-y-6">
        <div class="signals-metrics">
            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-primary-600">{{ number_format($summary['started']) }}</div>
                    <div class="text-sm text-gray-500">{{ $summary['started_label'] }}</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-info-600">{{ number_format($summary['completed']) }}</div>
                    <div class="text-sm text-gray-500">{{ $summary['completed_label'] }}</div>
                    <div class="text-xs text-gray-400">{{ number_format($summary['start_to_complete_rate'], 2) }}%</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-success-600">{{ number_format($summary['paid']) }}</div>
                    <div class="text-sm text-gray-500">{{ $summary['paid_label'] }}</div>
                    <div class="text-xs text-gray-400">{{ number_format($summary['overall_rate'], 2) }}% overall</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-warning-600">{{ number_format($summary['start_drop_off']) }}</div>
                    <div class="text-sm text-gray-500">Dropped After Start</div>
                </div>
            </x-filament::section>

@if(config('signals.features.monetary.enabled', true))
            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-success-700">{{ $this->formatRevenue($summary['revenue'] ?? $summary['revenue_minor'] ?? 0, $summary['currency'] ?? null) }}</div>
                    <div class="text-sm text-gray-500">{{ $this->monetaryValueLabel() }}</div>
                </div>
            </x-filament::section>
            @endif
        </div>

        @include('filament-signals::partials.funnel-visualization', ['stages' => $stages])

        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="signals-records min-w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                    <thead>
                        <tr class="text-left text-gray-500 dark:text-gray-400">
                            <th class="px-4 py-3 font-medium">Stage</th>
                            <th class="px-4 py-3 font-medium">Event</th>
                            <th class="px-4 py-3 font-medium">Reached</th>
                            <th class="px-4 py-3 font-medium">Matched</th>
                            <th class="px-4 py-3 font-medium">Average elapsed (s)</th>
                            <th class="px-4 py-3 font-medium">From Previous</th>
                            <th class="px-4 py-3 font-medium">From Start</th>
                            <th class="px-4 py-3 font-medium">Drop Off</th>
                            @if(config('signals.features.monetary.enabled', true))
                            <th class="px-4 py-3 font-medium">{{ $this->monetaryValueLabel() }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @forelse ($stages as $stageIndex => $stage)
                            <tr>
                                <td data-label="Stage" class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $stage['label'] }}{{ $stage['optional'] ? ' (optional)' : '' }}</td>
                                <td data-label="Event" class="px-4 py-3 text-gray-600 dark:text-gray-300">{{ $stage['event_name'] }}</td>
                                <td data-label="Reached" class="px-4 py-3">{{ number_format($stage['count']) }}</td>
                                <td data-label="Matched" class="px-4 py-3">{{ number_format($stage['matched_count']) }}</td>
                                <td data-label="Average elapsed (s)" class="px-4 py-3">{{ $stage['average_duration_seconds'] === null ? '—' : number_format($stage['average_duration_seconds'], 2) }}</td>
                                <td data-label="From Previous" class="px-4 py-3">{{ $stageIndex === 0 ? '—' : number_format($stage['rate_from_previous'], 2).'%' }}</td>
                                <td data-label="From Start" class="px-4 py-3">{{ number_format($stage['rate_from_start'], 2) }}%</td>
                                <td data-label="Drop Off" class="px-4 py-3">{{ number_format($stage['drop_off']) }}</td>
                                @if(config('signals.features.monetary.enabled', true))
                                <td data-label="{{ $this->monetaryValueLabel() }}" class="px-4 py-3">{{ $this->formatRevenue($stage['revenue'] ?? $stage['revenue_minor'] ?? 0, $stage['currency'] ?? null) }}</td>
                                @endif
                            </tr>
                            @foreach ($stage['breakdown'] as $group)
                                <tr class="bg-gray-50 text-xs dark:bg-white/5">
                                    <td data-label="Stage" class="px-4 py-2 pl-8">{{ \AIArmada\Signals\Support\SavedSignalReportDefinition::funnelBreakdownOptions()[$stage['breakdown_dimension']] }}</td>
                                    <td data-label="Event" class="px-4 py-2">{{ $group['value'] ?? 'Unknown' }}</td>
                                    <td data-label="Reached" class="px-4 py-2">{{ number_format($group['count']) }}</td>
                                    <td data-label="Matched" class="px-4 py-2">{{ number_format($group['matched_count']) }}</td>
                                    <td data-label="Average elapsed (s)" class="px-4 py-2">{{ $group['average_duration_seconds'] === null ? '—' : number_format($group['average_duration_seconds'], 2) }}</td>
                                    <td data-label="From Previous" class="px-4 py-2">{{ $stageIndex === 0 ? '—' : number_format($group['rate_from_previous'], 2).'%' }}</td>
                                    <td data-label="From Start" class="px-4 py-2">{{ number_format($group['rate_from_start'], 2) }}%</td>
                                    <td data-label="Drop Off" class="px-4 py-2">{{ number_format($group['drop_off']) }}</td>
                                    @if(config('signals.features.monetary.enabled', true))
                                        <td data-label="{{ $this->monetaryValueLabel() }}" class="px-4 py-2">{{ $this->formatRevenue($group['revenue'], $stage['currency'] ?? null) }}</td>
                                    @endif
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="{{ config('signals.features.monetary.enabled', true) ? '9' : '8' }}" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">
                                    Funnel activity will appear here once the selected steps start recording events.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>