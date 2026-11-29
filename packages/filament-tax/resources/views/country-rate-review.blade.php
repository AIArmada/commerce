<div class="space-y-4">
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Read-only comparison of installed rate schedules against the country preset.
        Differences may be intentional. No records are changed.
    </p>
    @if ($review)
        <p class="text-sm">Bundled review: {{ $review['reviewed_on'] }} ({{ $review['coverage'] }})</p>
        <ul class="list-disc pl-5 text-sm">
            @foreach ($review['sources'] as $source)
                <li>
                    @if (is_string($source) && str_starts_with($source, 'https://'))
                        <a class="break-all underline" href="{{ $source }}" target="_blank" rel="noopener noreferrer">{{ $source }}</a>
                    @else
                        {{ $source }}
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if (empty($rows))
        <p class="text-sm">No preset matches this zone code.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left">
                        <th class="p-2">Class</th>
                        <th class="p-2">Installed</th>
                        <th class="p-2">Preset</th>
                        <th class="p-2">Status</th>
                        <th class="p-2">Rate IDs</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td class="p-2 align-top">{{ $row['tax_class'] }}</td>
                            <td class="p-2 align-top">{{ $row['installed'] }}</td>
                            <td class="p-2 align-top">{{ $row['baseline'] }}</td>
                            <td class="p-2 align-top">{{ $row['status'] }}</td>
                            <td class="p-2 align-top break-all">{{ $row['rate_ids'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
