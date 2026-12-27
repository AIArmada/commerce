@if ($stages !== [])
    <x-filament::section heading="Where participants drop off">
        <p class="mb-4 text-sm text-gray-500">Reached participants relative to the starting stage, using the configured funnel actor and conversion window. Optional stages are identified; use the matched counts in the detailed table to investigate them.</p>
        <div class="space-y-4">
            @foreach ($stages as $stage)
                <div class="space-y-1">
                    <div class="flex flex-wrap justify-between gap-2 text-sm">
                        <span class="font-medium">{{ $stage['label'] }}{{ $stage['optional'] ? ' (optional)' : '' }}</span>
                        <span class="tabular-nums">
                            {{ number_format($stage['count']) }} reached
                            @if ($stage['optional'])
                                · {{ number_format($stage['matched_count']) }} matched · {{ number_format(max($stage['count'] - $stage['matched_count'], 0)) }} skipped
                            @endif
                            · {{ number_format($stage['rate_from_start'], 2) }}% from start
                        </span>
                    </div>
                    <div class="h-3 overflow-hidden rounded bg-gray-100 dark:bg-gray-800" aria-hidden="true">
                        <div class="h-full rounded bg-primary-500" style="width: {{ max(0, min(100, $stage['rate_from_start'])) }}%"></div>
                    </div>
                    @if ($stage['optional'])
                        <p class="text-xs text-gray-500">{{ number_format($stage['drop_off']) }} did not continue to the next stage · {{ number_format($stage['count'] > 0 ? $stage['drop_off'] / $stage['count'] * 100 : 0, 2) }}% (includes those who skipped this optional step)</p>
                    @else
                        <p class="text-xs text-gray-500">{{ number_format($stage['drop_off']) }} recorded drop-off · {{ number_format($stage['count'] > 0 ? $stage['drop_off'] / $stage['count'] * 100 : 0, 2) }}% did not continue</p>
                    @endif
                </div>
            @endforeach
        </div>
    </x-filament::section>
@endif
