@if ($rows !== [])
    <x-filament::section heading="Cohort retention matrix">
        <p class="mb-4 text-sm text-gray-500">Darker cells indicate higher observed retention. Each rate uses its own eligible denominator. Immature cohorts are not treated as zero.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead><tr><th class="p-2 text-left">Cohort</th><th class="p-2 text-right">Size</th>@foreach ($summary['windows'] as $window)<th class="p-2 text-center">{{ $window['days'] }}d</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <th scope="row" class="whitespace-nowrap p-2 text-left font-medium">{{ $row['cohort_date'] }}</th>
                            <td class="p-2 text-right tabular-nums">{{ number_format($row['cohort_size']) }}</td>
                            @foreach ($row['windows'] as $window)
                                <td class="p-1 text-center">
                                    @if ($window['retention_rate'] === null)
                                        <div class="rounded bg-gray-100 p-2 text-xs text-gray-500 dark:bg-gray-800">Not observable</div>
                                    @else
                                        <div class="rounded p-2 font-medium tabular-nums text-gray-950 dark:text-white" style="background-color: rgba(14, 165, 233, {{ 0.05 + 0.65 * max(0, min(100, $window['retention_rate'])) / 100 }})" title="{{ $window['retained'] }} retained of {{ $window['eligible'] }} eligible">{{ number_format($window['retention_rate'], 1) }}%</div>
                                        <div class="text-xs text-gray-500">{{ number_format($window['eligible']) }} eligible</div>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
@endif
