<x-filament-panels::page class="signals-report">
    @php
        $summary = $this->getSummary();
        $rows = $this->getRows();
    @endphp

    <div class="space-y-6">
        <div class="signals-metrics">
            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-primary-600">{{ number_format($summary['goals']) }}</div>
                    <div class="text-sm text-gray-500">Active Goals</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-info-600">{{ number_format($summary['goal_hits']) }}</div>
                    <div class="text-sm text-gray-500">Goal Hits</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-success-600">{{ number_format($summary['converted_visitors']) }}</div>
                    <div class="text-sm text-gray-500">Converted Visitors</div>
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

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-warning-600">{{ number_format($summary['goal_rate'], 2) }}%</div>
                    <div class="text-xs text-gray-500">{{ number_format($summary['eligible_visitors']) }} eligible</div>
                    <div class="text-sm text-gray-500">Goal Conversion Rate</div>
                </div>
            </x-filament::section>
        </div>

        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="signals-records min-w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                    <thead>
                        <tr class="text-left text-gray-500 dark:text-gray-400">
                            <th class="px-4 py-3 font-medium">Goal</th>
                            <th class="px-4 py-3 font-medium">Type</th>
                            <th class="px-4 py-3 font-medium">Property</th>
                            <th class="px-4 py-3 font-medium">Event</th>
                            <th class="px-4 py-3 font-medium">Hits</th>
                            <th class="px-4 py-3 font-medium">Converted Visitors</th>
                            <th class="px-4 py-3 font-medium">Eligible Visitors</th>
                            <th class="px-4 py-3 font-medium">Goal Rate</th>
                            @if(config('signals.features.monetary.enabled', true))
                            <th class="px-4 py-3 font-medium">{{ $this->monetaryValueLabel() }}</th>
                            @endif
                            <th class="px-4 py-3 font-medium">Last Hit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @forelse ($rows as $row)
                            <tr>
                                <td data-label="Goal" class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $row['name'] }}</td>
                                <td data-label="Type" class="px-4 py-3">{{ str_replace('_', ' ', ucfirst($row['goal_type'])) }}</td>
                                <td data-label="Property" class="px-4 py-3">{{ $row['tracked_property_name'] ?? 'All Properties' }}</td>
                                <td data-label="Event" class="px-4 py-3">
                                    <div>
                                        {{ $row['event_name'] }}
                                        @if ($row['event_category'])
                                            <div class="text-xs text-gray-400">{{ $row['event_category'] }}</div>
                                        @endif
                                    </div>
                                </td>
                                <td data-label="Hits" class="px-4 py-3">{{ number_format($row['goal_hits']) }}</td>
                                <td data-label="Converted Visitors" class="px-4 py-3">{{ number_format($row['converted_visitors']) }}</td>
                                <td data-label="Eligible Visitors" class="px-4 py-3">{{ number_format($row['eligible_visitors']) }}</td>
                                <td data-label="Goal Rate" class="px-4 py-3">{{ number_format($row['goal_rate'], 2) }}%</td>
                                @if(config('signals.features.monetary.enabled', true))
                                <td data-label="{{ $this->monetaryValueLabel() }}" class="px-4 py-3">{{ $this->formatRevenue($row['revenue'] ?? $row['revenue_minor'] ?? 0, $row['currency'] ?? null) }}</td>
                                @endif
                                <td data-label="Last Hit" class="px-4 py-3">{{ $row['last_hit_at'] ? $this->formatAggregateTimestamp($row['last_hit_at']) : 'Never' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ config('signals.features.monetary.enabled', true) ? '10' : '9' }}" class="px-4 py-8 text-center text-gray-500 dark:text-gray-400">
                                    Goal performance will appear here once active goals and matching events have been recorded.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>