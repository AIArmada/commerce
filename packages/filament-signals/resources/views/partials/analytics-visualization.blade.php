@if (! isset($result['error']) && ! $result['truncated'] && $result['rows'] !== [])
    @if (count($result['rows']) === 1 && $result['rows'][0]['dimensions'] === [])
        <div class="rounded-lg bg-gray-50 p-4 dark:bg-white/5">
            <p class="text-sm text-gray-500">All matching observations</p>
            <p class="text-3xl font-semibold tabular-nums">{{ $result['rows'][0]['value'] ?? 'Not available' }}</p>
        </div>
    @elseif (array_keys($result['rows'][0]['dimensions']) === ['heatmap_cell'])
        @include('filament-signals::partials.click-distribution', ['result' => $result, 'posture' => $posture ?? null])
    @elseif (array_keys($result['rows'][0]['dimensions']) === ['day'])
        @include('filament-signals::partials.daily-trend', ['result' => $result])
    @else
        @include('filament-signals::partials.explorer-breakdown', ['result' => $result])
    @endif
@endif
