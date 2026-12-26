<x-filament-panels::page class="signals-report">
    @php
        $summary = $this->getSummary();
        $live = $this->getLiveVisitors();
        $properties = $this->reportProperties;
        $showPropertyColumn = $this->trackedPropertyId === '' && count($properties) > 1;
        $sessionExplorerUrl = $this->sessionExplorerUrl();
        $maxPageVisitors = max([1, ...array_map(static fn (array $page): int => $page['visitors'], $live['pages'])]);
    @endphp

    <div class="space-y-6">
        <div class="space-y-4" @if ($this->livePolling) wire:poll.15s @endif>
            <x-filament::section>
                <div class="signals-live-header">
                    <div class="space-y-1">
                        <div class="flex items-center">
                            @if ($this->livePolling)
                                <span class="signals-live-dot" aria-hidden="true"></span>
                            @endif
                            <h2 class="text-lg font-semibold">Live visitors right now</h2>
                        </div>
                        <p class="text-sm text-gray-500">
                            Active in the last {{ $live['window_minutes'] }} {{ $live['window_minutes'] === 1 ? 'minute' : 'minutes' }}
                            · Updated {{ $this->formatAggregateTimestamp($live['as_of']) }}
                            @if ($this->livePolling)
                                · Auto-refreshes every 15s
                            @else
                                · Paused
                            @endif
                        </p>
                    </div>

                    <div class="signals-live-controls">
                        <div class="signals-live-windows" role="group" aria-label="Live activity window">
                            @foreach (\AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\LiveActivityReport::LIVE_WINDOW_OPTIONS as $minutes)
                                <button
                                    type="button"
                                    wire:click="setLiveWindowMinutes({{ $minutes }})"
                                    class="signals-live-chip @if ($live['window_minutes'] === $minutes) is-active @endif"
                                >
                                    {{ $minutes }}m
                                </button>
                            @endforeach
                        </div>

                        <button type="button" wire:click="toggleLivePolling" class="signals-live-chip">
                            {{ $this->livePolling ? 'Pause' : 'Resume' }}
                        </button>

                        @if ($sessionExplorerUrl !== null)
                            <a href="{{ $sessionExplorerUrl }}" class="signals-live-chip">
                                Open Session Explorer
                            </a>
                        @endif
                    </div>
                </div>

                <div class="signals-metrics mt-4">
                    <div class="signals-metric signals-live-card">
                        <div class="text-2xl font-bold">{{ number_format($live['active_visitors']) }}</div>
                        <div class="text-sm text-gray-500">Active visitors</div>
                        <div class="text-xs text-gray-500">Distinct actors in last {{ $live['window_minutes'] }}m</div>
                    </div>

                    <div class="signals-metric signals-live-card">
                        <div class="text-2xl font-bold">{{ number_format($live['active_sessions']) }}</div>
                        <div class="text-sm text-gray-500">Active sessions</div>
                        <div class="text-xs text-gray-500">Avg elapsed {{ $this->formatDurationMs($live['avg_duration_milliseconds']) }} · active {{ $this->formatDurationMs($live['avg_active_duration_milliseconds']) }}</div>
                    </div>

                    <div class="signals-metric signals-live-card">
                        <div class="text-2xl font-bold">{{ number_format($live['active_pages']) }}</div>
                        <div class="text-sm text-gray-500">Active pages</div>
                        <div class="text-xs text-gray-500">Distinct current paths</div>
                    </div>

                    <div class="signals-metric signals-live-card">
                        <div class="text-2xl font-bold">{{ number_format($live['events']) }}</div>
                        <div class="text-sm text-gray-500">Events ({{ $live['window_minutes'] }}m)</div>
                        <div class="text-xs text-gray-500">{{ number_format($live['page_views']) }} page views</div>
                    </div>
                </div>

                @if ($live['suppressed'])
                    <p role="status" class="mt-4 text-xs text-gray-500">
                        Some pages or movement paths are hidden because fewer than the configured minimum cohort size are active on them.
                    </p>
                @endif
            </x-filament::section>

            <div class="signals-dashboard-grid">
                <x-filament::section heading="Current pages" description="Each active visitor is counted once under their most recent page.">
                    @if ($live['pages'] === [])
                        <p class="text-sm text-gray-500">No active visitors in the last {{ $live['window_minutes'] }} {{ $live['window_minutes'] === 1 ? 'minute' : 'minutes' }}.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr>
                                        @if ($showPropertyColumn)
                                            <th>Property</th>
                                        @endif
                                        <th>Page</th>
                                        <th class="text-right">Visitors</th>
                                        <th class="text-right">Sessions</th>
                                        <th>Share</th>
                                        <th class="text-right">Avg elapsed</th>
                                        <th class="text-right">Avg active</th>
                                        <th class="text-right">Last seen</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($live['pages'] as $page)
                                        @php
                                            $share = $live['active_visitors'] > 0 ? round(($page['visitors'] / $live['active_visitors']) * 100, 1) : 0.0;
                                            $barWidth = round(($page['visitors'] / $maxPageVisitors) * 100, 1);
                                        @endphp
                                        <tr wire:key="live-page-{{ md5($page['tracked_property_id'] . '|' . $page['path']) }}">
                                            @if ($showPropertyColumn)
                                                <td>{{ $properties[$page['tracked_property_id']] ?? 'Unknown property' }}</td>
                                            @endif
                                            <td class="font-medium">{{ $page['path'] }}</td>
                                            <td class="text-right tabular-nums">{{ number_format($page['visitors']) }}</td>
                                            <td class="text-right tabular-nums">{{ number_format($page['sessions']) }}</td>
                                            <td>
                                                <div class="signals-live-share">
                                                    <div class="signals-heatmap-bar"><span style="width: {{ $barWidth }}%"></span></div>
                                                    <span class="text-xs text-gray-500 tabular-nums">{{ number_format($share, 1) }}%</span>
                                                </div>
                                            </td>
                                            <td class="text-right tabular-nums">{{ $this->formatDurationMs($page['avg_duration_milliseconds']) }}</td>
                                            <td class="text-right tabular-nums">{{ $this->formatDurationMs($page['avg_active_duration_milliseconds']) }}</td>
                                            <td class="text-right text-xs text-gray-500">{{ $this->formatAggregateTimestamp($page['last_occurred_at']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>

                <x-filament::section heading="Active movement (entry → current)" description="Where active visitors landed and where they are now.">
                    @if ($live['flows'] === [])
                        <p class="text-sm text-gray-500">No active visitor movement in the last {{ $live['window_minutes'] }} {{ $live['window_minutes'] === 1 ? 'minute' : 'minutes' }}.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr>
                                        @if ($showPropertyColumn)
                                            <th>Property</th>
                                        @endif
                                        <th>Entry → Current</th>
                                        <th class="text-right">Visitors</th>
                                        <th class="text-right">Avg elapsed</th>
                                        <th class="text-right">Avg active</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($live['flows'] as $flow)
                                        <tr wire:key="live-flow-{{ md5($flow['tracked_property_id'] . '|' . $flow['entry_path'] . '|' . $flow['current_path']) }}">
                                            @if ($showPropertyColumn)
                                                <td>{{ $properties[$flow['tracked_property_id']] ?? 'Unknown property' }}</td>
                                            @endif
                                            <td>
                                                <span class="text-gray-500">{{ $flow['entry_path'] }}</span>
                                                <span aria-hidden="true"> → </span>
                                                <span class="font-medium">{{ $flow['current_path'] }}</span>
                                            </td>
                                            <td class="text-right tabular-nums">{{ number_format($flow['visitors']) }}</td>
                                            <td class="text-right tabular-nums">{{ $this->formatDurationMs($flow['avg_duration_milliseconds']) }}</td>
                                            <td class="text-right tabular-nums">{{ $this->formatDurationMs($flow['avg_active_duration_milliseconds']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-filament::section>
            </div>
        </div>

        <div class="signals-metrics">
            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-primary-600">{{ number_format($summary['events']) }}</div>
                    <div class="text-sm text-gray-500">Events</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-info-600">{{ number_format($summary['page_views']) }}</div>
                    <div class="text-sm text-gray-500">Page Views</div>
                </div>
            </x-filament::section>

            <x-filament::section>
                <div class="signals-metric">
                    <div class="text-2xl font-bold text-success-600">{{ number_format($summary['conversions']) }}</div>
                    <div class="text-sm text-gray-500">{{ $this->outcomesLabel() }}</div>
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

        {{ $this->table }}
    </div>
</x-filament-panels::page>
