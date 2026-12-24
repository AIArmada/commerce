@if (! isset($result['error']) && ! $result['truncated'] && $result['rows'] !== [] && $result['rows'][0]['dimensions'] !== [] && array_keys($result['rows'][0]['dimensions']) !== ['heatmap_cell'])
    @php
        $scroll = array_keys($result['rows'][0]['dimensions']) === ['scroll_depth'];
        $rows = $scroll
            ? collect([25, 50, 75, 100])->merge(collect($result['rows'])->pluck('dimensions.scroll_depth')->filter(fn ($depth) => is_numeric($depth))->map(fn ($depth) => (int) $depth))->unique()->sort()->values()->map(fn ($depth) => collect($result['rows'])->first(fn ($row) => (int) $row['dimensions']['scroll_depth'] === $depth) ?? ['dimensions' => ['scroll_depth' => $depth], 'value' => null])
            : collect($result['rows'])->take(20);
        $maximum = max(1, $rows->max(fn ($row) => is_numeric($row['value']) && is_finite((float) $row['value']) ? abs((float) $row['value']) : 0) ?? 0);
    @endphp
    <section class="space-y-3" aria-label="{{ $scroll ? 'Scroll depth distribution' : 'Metric breakdown chart' }}">
        <h3 class="font-medium">{{ $scroll ? 'Scroll depth distribution' : 'Metric breakdown chart' }}</h3>
        <p class="text-sm text-gray-500">{{ $scroll ? 'Observed sessions at each milestone; not percentages of visitors. Missing milestones are not shown.' : 'First 20 groups in report order, with bars scaled to the largest absolute displayed value. Exact values and signs appear alongside the bars.' }}</p>
        @foreach ($rows as $row)
            @php
                $value = $row['value'];
                $numeric = is_numeric($value) && is_finite((float) $value);
            @endphp
            <div class="space-y-1">
                <div class="flex justify-between gap-4 text-sm">
                    <span>
                        @foreach ($row['dimensions'] as $dimension => $label)
                            @if ($scroll){{ $label }}% @else{{ str_replace('_', ' ', $dimension) }}: {{ $label ?? 'Unknown' }} @endif
                        @endforeach
                    </span>
                    <span class="tabular-nums">{{ $value ?? 'Not shown' }}</span>
                </div>
                @if ($numeric)
                    <div class="h-2 overflow-hidden rounded bg-gray-100 dark:bg-gray-800" aria-hidden="true">
                        <div class="h-full rounded {{ (float) $value < 0 ? 'bg-danger-500' : 'bg-primary-500' }}" style="width: {{ abs((float) $value) / $maximum * 100 }}%"></div>
                    </div>
                @endif
            </div>
        @endforeach
    </section>
@endif
