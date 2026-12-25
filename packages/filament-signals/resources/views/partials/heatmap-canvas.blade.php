@php
    $payload = [
        'type' => $result->type->value,
        'image_width' => $result->imageWidth,
        'image_height' => $result->imageHeight,
        'bin_size' => $result->binSize,
        'opacity' => max(0, min(100, (int) $opacity)),
        'bins' => array_map(static fn ($bin): array => [
            'x' => $bin->x,
            'y' => $bin->y,
            'size' => $bin->size,
            'centerX' => $bin->centerX,
            'centerY' => $bin->centerY,
            'clicks' => $bin->clicks,
            'actors' => $bin->actors,
            'rage' => $bin->rage,
            'dead' => $bin->dead,
        ], $result->bins),
        'elements' => array_map(static fn ($element): array => [
            'key' => $element->key,
            'x' => $element->x,
            'y' => $element->y,
            'width' => $element->width,
            'height' => $element->height,
            'clicks' => $element->clicks,
            'actors' => $element->actors,
        ], $result->elements),
        'bands' => array_map(static fn ($band): array => $band->suppressed ? [
            'startBp' => $band->startBp,
            'endBp' => $band->endBp,
            'reachPercent' => null,
            'suppressed' => true,
        ] : [
            'startBp' => $band->startBp,
            'endBp' => $band->endBp,
            'reachPercent' => $band->reachPercent,
            'suppressed' => false,
        ], $result->bands),
    ];
@endphp
<div class="signals-heatmap-stage"
     data-signals-heatmap-view
     data-heatmap-kind="{{ $result->type->value }}"
     data-heatmap-opacity="{{ max(0, min(100, (int) $opacity)) }}"
     data-heatmap-payload="{{ json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}">
    <div class="signals-heatmap-scroll" data-signals-heatmap-scroll>
        <div class="signals-heatmap-sheet" data-signals-heatmap-sheet style="aspect-ratio: {{ $result->imageWidth }} / {{ $result->imageHeight }};">
            @if ($snapshotUrl !== null)
                <img src="{{ $snapshotUrl }}"
                     alt="Approved static layout snapshot for {{ $result->path }} at {{ $result->pageVersion }}"
                     class="signals-heatmap-image"
                     width="{{ $result->imageWidth }}"
                     height="{{ $result->imageHeight }}"
                     loading="lazy"
                     draggable="false">
            @endif
        </div>
    </div>
    <canvas class="signals-heatmap-overlay" data-signals-heatmap-canvas aria-hidden="true"></canvas>
</div>
@if ($result->bins !== [])
    <details class="signals-heatmap-bins">
        <summary>Accessible heatmap summary (top {{ min(50, count($result->bins)) }} bins of {{ count($result->bins) }})</summary>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr>
                        <th class="text-left">Center X (px)</th>
                        <th class="text-left">Center Y (px)</th>
                        <th class="text-right">Clicks</th>
                        <th class="text-right">Subjects</th>
                        <th class="text-right">Rage</th>
                        <th class="text-right">Dead</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (array_slice($result->bins, 0, 50) as $bin)
                        <tr>
                            <td class="tabular-nums">{{ $bin->centerX }}</td>
                            <td class="tabular-nums">{{ $bin->centerY }}</td>
                            <td class="text-right tabular-nums">{{ $bin->clicks }}</td>
                            <td class="text-right tabular-nums">{{ $bin->actors }}</td>
                            <td class="text-right tabular-nums">{{ $bin->rage ?? 'Not shown' }}</td>
                            <td class="text-right tabular-nums">{{ $bin->dead ?? 'Not shown' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
@endif
