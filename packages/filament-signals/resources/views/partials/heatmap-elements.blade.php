@php
    $pages = $result->elementTotal > 0 ? (int) ceil($result->elementTotal / max(1, $result->elementLimit)) : 1;
    $page = max(1, min($pages, $result->elementPage));
@endphp
<x-filament::section heading="Element breakdown">
    @if ($result->elements === [])
        <p class="text-sm text-gray-500">No approved element-attributed clicks meet the cohort threshold for this page.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-left">Element</th>
                        <th class="text-right">Clicks</th>
                        <th class="text-right">Subjects</th>
                        <th class="text-right">Rage</th>
                        <th class="text-right">Dead</th>
                        <th class="text-right">Share</th>
                        <th class="text-left">Bounds (px)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($result->elements as $element)
                        <tr wire:key="heatmap-element-{{ $element->key }}"
                            data-signals-heatmap-element-row="{{ $element->key }}"
                            class="signals-heatmap-element-row">
                            <td>
                                <button type="button"
                                        class="signals-heatmap-element-key"
                                        data-signals-heatmap-element="{{ $element->key }}"
                                        aria-label="Highlight {{ $element->key }} on the heatmap">{{ $element->key }}</button>
                            </td>
                            <td class="text-right tabular-nums">{{ $element->clicks }}</td>
                            <td class="text-right tabular-nums">{{ $element->actors }}</td>
                            <td class="text-right tabular-nums">{{ $element->rage ?? 'Not shown' }}</td>
                            <td class="text-right tabular-nums">{{ $element->dead ?? 'Not shown' }}</td>
                            <td class="text-right tabular-nums">{{ number_format($element->share, 2) }}%</td>
                            <td class="tabular-nums">{{ $element->x }}, {{ $element->y }} · {{ $element->width }}×{{ $element->height }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="signals-heatmap-pagination">
            <button type="button" wire:click="previousElementPage" class="signals-heatmap-action" @disabled($page <= 1)>Previous elements</button>
            <span class="text-sm text-gray-500">Page {{ $page }} of {{ $pages }} · {{ $result->elementTotal }} approved elements</span>
            <button type="button" wire:click="nextElementPage" class="signals-heatmap-action" @disabled($page >= $pages)>Next elements</button>
        </div>
    @endif
</x-filament::section>
