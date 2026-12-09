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
</x-filament-panels::page>
