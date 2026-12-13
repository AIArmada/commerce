@php
    $ordered = collect($result['rows'])->sortBy(fn ($row) => $row['dimensions']['day'])->values();
    $first = $ordered->first()['dimensions']['day'];
    $last = $ordered->last()['dimensions']['day'];
    $dates = collect($ordered)->keyBy(fn ($row) => $row['dimensions']['day']);
    $start = \Carbon\CarbonImmutable::parse($first, 'UTC');
    $end = \Carbon\CarbonImmutable::parse($last, 'UTC');
    $days = min(366, (int) $start->diffInDays($end) + 1);
    $numeric = $ordered->pluck('value')->filter(fn ($value) => is_numeric($value) && is_finite((float) $value))->map(fn ($value) => (float) $value);
    $minimum = min(0.0, $numeric->min() ?? 0.0);
    $maximum = max(0.0, $numeric->max() ?? 0.0);
    $span = max(0.000001, $maximum - $minimum);
    $segments = [];
    $points = [];
    $lastPoint = null;
    for ($i = 0; $i < $days; $i++) {
        $value = $dates->get($start->addDays($i)->toDateString())['value'] ?? null;
        if (! is_numeric($value) || ! is_finite((float) $value)) {
            $lastPoint = null;
            continue;
        }
        $point = [12 + ($days === 1 ? 188 : 376 * $i / ($days - 1)), 12 + 106 * ($maximum - (float) $value) / $span];
        if ($lastPoint !== null) {
            $segments[] = [$lastPoint, $point];
        }
        $points[] = $point;
        $lastPoint = $point;
    }
@endphp
<section class="space-y-2" aria-label="Daily metric trend">
    <h3 class="font-medium">Daily metric trend</h3>
    <p class="text-sm text-gray-500">Calendar dates in chronological order. Missing values are gaps, not zero. Exact values appear in the table.</p>
    @if ($points !== [])
        <div class="flex justify-between text-xs tabular-nums text-gray-500"><span>Max {{ $maximum }}</span><span>Min {{ $minimum }}</span></div>
        <svg viewBox="0 0 400 130" class="w-full text-primary-600" role="img" aria-label="Daily trend; exact observations in the table">
            <line x1="12" x2="388" y1="{{ 12 + 106 * $maximum / $span }}" y2="{{ 12 + 106 * $maximum / $span }}" stroke="currentColor" opacity=".25"/>
            @foreach ($segments as [$a, $b])
                <line x1="{{ $a[0] }}" y1="{{ $a[1] }}" x2="{{ $b[0] }}" y2="{{ $b[1] }}" stroke="currentColor" stroke-width="2"/>
            @endforeach
            @foreach ($points as $point)
                <circle cx="{{ $point[0] }}" cy="{{ $point[1] }}" r="1.75" fill="currentColor"/>
            @endforeach
        </svg>
        <div class="flex justify-between text-xs text-gray-500"><span>{{ $first }}</span><span>{{ $last }}</span></div>
    @else
        <p class="text-sm text-gray-500">No available numeric values to chart.</p>
    @endif
</section>
