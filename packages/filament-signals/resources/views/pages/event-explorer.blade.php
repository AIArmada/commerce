<x-filament-panels::page>
    @php($result = $this->getResult())
    <x-filament::section>
        <div class="space-y-4">
            <p class="text-sm text-gray-500">{{ $this->dateFrom }} – {{ $this->dateTo }}. Results use retained event observations.</p>
            @if (isset($result['error']))
                <p role="alert" class="text-sm text-danger-600">{{ $result['error'] }}</p>
            @else
                @if ($result['truncated'])
                    <p role="status" class="text-sm text-warning-600">Only the configured number of groups is shown. Narrow the filters or raise the result limit.</p>
                @endif
                @if ($result['rows'] !== [] && array_keys($result['rows'][0]['dimensions']) === ['heatmap_cell'] && ! $result['truncated'])
                    @php($cells = collect($result['rows'])->mapWithKeys(fn ($row) => [(int) $row['dimensions']['heatmap_cell'] => (int) $row['value']]))
                    @php($maximum = max(1, $cells->max() ?? 0))
                    <div class="space-y-2">
                        <h3 class="font-medium">Viewport click distribution</h3>
                        <p class="text-sm text-gray-500">Top-left to bottom-right. Blank cells have no publishable observations; each shown cell has at least five distinct currently consenting subjects.</p>
                        <div class="grid grid-cols-10 gap-1" role="img" aria-label="10 by 10 viewport click distribution; exact counts in the table below">
                            @foreach (range(0, 99) as $cell)
                                @php($count = $cells->get($cell))
                                <div class="flex aspect-square items-center justify-center rounded border border-gray-200 text-xs dark:border-gray-700"
                                     style="background-color: rgba(14, 165, 233, {{ $count === null ? 0 : 0.15 + 0.85 * $count / $maximum }})"
                                     title="Cell {{ $cell }}: {{ $count ?? 'not shown' }}">{{ $count ?? '' }}</div>
                            @endforeach
                        </div>
                    </div>
                @endif
                @include('filament-signals::partials.explorer-breakdown', ['result' => $result])
                <div class="overflow-x-auto">
                    <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                        <thead><tr><th class="p-3 text-left">Breakdown</th><th class="p-3 text-right">Value</th></tr></thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @forelse ($result['rows'] as $row)
                                <tr>
                                    <td class="p-3">
                                        @forelse ($row['dimensions'] as $dimension => $value)
                                            <div><span class="text-gray-500">{{ str_replace('_', ' ', $dimension) }}:</span> {{ $value ?? 'Unknown' }}</div>
                                        @empty
                                            All matching events
                                        @endforelse
                                    </td>
                                    <td class="p-3 text-right font-medium tabular-nums">{{ $row['value'] ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="2" class="p-6 text-center text-gray-500">No matching observations.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-filament::section>
    @if ($this->comparePreviousPeriod)
        @php($previous = $this->getResult(true))
        @php($comparison = $this->comparison($result, $previous))
        @if ($comparison !== null)
            <x-filament::section heading="Observed change">
                <p class="text-sm">Net change: <strong>{{ $comparison['delta'] > 0 ? '+' : '' }}{{ $comparison['delta'] }}</strong></p>
                <p class="mt-2 text-xs text-gray-500">Largest observed contributions to the change, not inferred causes. Values use the selected metric's units.</p>
                @foreach ($comparison['drivers'] as $driver)
                    <div class="mt-2 flex justify-between gap-4 text-sm">
                        <span>@forelse ($driver['dimensions'] as $dimension => $value){{ $dimension }}: {{ $value ?? 'Unknown' }} @empty All matching events @endforelse</span>
                        <span class="tabular-nums">{{ $driver['previous'] }} → {{ $driver['current'] }} ({{ $driver['delta'] > 0 ? '+' : '' }}{{ $driver['delta'] }})</span>
                    </div>
                @endforeach
            </x-filament::section>
        @endif
        <x-filament::section heading="Previous equal-length calendar period">
            @if (isset($previous['error']))
                <p role="alert">{{ $previous['error'] }}</p>
            @else
                @if ($previous['truncated'])<p>Comparison groups are limited by the configured result cap.</p>@endif
                <table class="w-full text-sm"><thead><tr><th class="text-left">Breakdown</th><th class="text-right">Value</th></tr></thead><tbody>
                @foreach ($previous['rows'] as $row)
                    <tr><td class="py-2">@foreach ($row['dimensions'] as $dimension => $value){{ $dimension }}: {{ $value ?? 'Unknown' }} @endforeach</td><td class="text-right tabular-nums">{{ $row['value'] ?? '—' }}</td></tr>
                @endforeach
                </tbody></table>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
