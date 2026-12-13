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
