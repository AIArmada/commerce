@if (! isset($result['error']) && ! $result['truncated'] && $result['rows'] !== [] && $result['rows'][0]['dimensions'] !== [])
    @php
        $limit = \AIArmada\FilamentSignals\Features\Reporting\Support\ExplorerFields::BREAKDOWN_LIMIT;
        $rows = collect($result['rows'])->take($limit);
        $maximum = max(1, $rows->max(fn ($row) => is_numeric($row['value']) && is_finite((float) $row['value']) ? abs((float) $row['value']) : 0) ?? 0);
    @endphp
    <section class="space-y-3" aria-label="Metric breakdown chart">
        <h3 class="font-medium">Metric breakdown chart</h3>
        <p class="text-sm text-gray-500">First {{ $limit }} groups in report order, with bars scaled to the largest absolute displayed value. Exact values and signs appear alongside the bars.</p>
        @foreach ($rows as $row)
            @php
                $value = $row['value'];
                $numeric = is_numeric($value) && is_finite((float) $value);
            @endphp
            <div class="space-y-1">
                <div class="flex justify-between gap-4 text-sm">
                    <span>
                        @foreach ($row['dimensions'] as $dimension => $label)
                            {{ str_replace('_', ' ', $dimension) }}: {{ $label ?? 'Unknown' }}@if (! $loop->last) · @endif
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
