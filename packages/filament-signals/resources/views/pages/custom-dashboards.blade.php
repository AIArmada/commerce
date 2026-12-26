<x-filament-panels::page class="signals-report">
    @php($widgets = $this->getWidgets())
    @if ($this->dashboardId === '')
        <x-filament::section><p>Choose a dashboard or create one from saved reports. You can combine funnels, goals and other reports in one layout.</p></x-filament::section>
    @else
        <p class="text-sm text-gray-500">{{ $this->dateFrom }} – {{ $this->dateTo }} · Retained event observations</p>
        <div class="signals-dashboard-grid">
            @foreach ($widgets as $index => $widget)
                <div wire:key="dashboard-widget-{{ $index }}" @class(['signals-full-width' => $widget['width'] === 2])>
                    <x-filament::section :heading="$widget['name']">
                        @if (isset($widget['error']))
                            <p role="alert" class="text-sm text-warning-600">{{ $widget['error'] }}</p>
                        @else
                            @if ($widget['report_type'] === 'event_explorer')
                            <p class="text-sm text-gray-500">{{ \AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerPresets::describe($widget['settings']) }}</p>
                            @if ($widget['comparison'] !== null)
                                <p class="my-2 text-sm font-medium">Observed change: {{ $widget['comparison']['delta'] > 0 ? '+' : '' }}{{ $widget['comparison']['delta'] }} (selected metric units)</p>
                            @endif
                            @foreach (['current' => 'Current period', 'previous' => 'Previous period'] as $period => $label)
                                @if ($widget[$period] !== null)
                                    @php($result = $widget[$period])
                                    @php($showWidgetCurrency = $result['currency'] && \AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields::isMonetarySettings(is_array($widget['settings'] ?? null) ? $widget['settings'] : []))
                                    <h4 class="mt-2 text-sm font-medium">{{ $label }} {{ $showWidgetCurrency ? '(' . $result['currency'] . ')' : '' }}</h4>
                                    @if ($result['truncated'])<p class="text-xs text-warning-600">Group limit reached.</p>@endif
                                    @include('filament-signals::partials.analytics-visualization', ['result' => $result])
                                    @php($showExplorerTable = $result['rows'] === [] || $result['truncated'] || array_keys($result['rows'][0]['dimensions'] ?? []) === ['day'])
                                    @if ($showExplorerTable)
                                        <div class="overflow-x-auto">
                                            <table class="w-full text-sm">
                                                @forelse ($result['rows'] as $row)
                                                    <tr class="border-b border-gray-200 dark:border-gray-700">
                                                        <td class="py-2">@forelse ($row['dimensions'] as $key => $value){{ str_replace('_', ' ', $key) }}: {{ $value ?? 'Unknown' }} @empty All matching events @endforelse</td>
                                                        <td class="py-2 text-right tabular-nums">{{ $row['value'] ?? '—' }}</td>
                                                    </tr>
                                                @empty
                                                    <tr><td class="py-2 text-gray-500">No matching observations.</td></tr>
                                                @endforelse
                                            </table>
                                        </div>
                                    @endif
                                @endif
                            @endforeach
                            @else
                                @include('filament-signals::partials.report-widget', ['widget' => $widget])
                            @endif
                            @php($url = \AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\ReportPage::reportUrl($widget['report_type'], $widget['report_id'], ['dateFrom' => $this->dateFrom, 'dateTo' => $this->dateTo, 'trackedPropertyId' => $widget['property_id'] ?? '', 'signalSegmentId' => $widget['segment_id'] ?? '']))
                            @if ($url !== null)
                                <x-filament::button tag="a" color="gray" size="sm" class="mt-3" :href="$url">Open report</x-filament::button>
                            @endif
                        @endif
                    </x-filament::section>
                </div>
            @endforeach
        </div>
    @endif
</x-filament-panels::page>
