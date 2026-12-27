<x-filament-panels::page class="signals-report">
    @php($properties = $this->getPropertyOptions())
    <x-filament::section heading="Your recent exports">
        <p class="mb-4 text-sm text-gray-500">Choose Export saved report to download a CSV or JSON file. Refresh status to check whether it is ready. Files expire after 24 hours.</p>
        @php($exports = $this->getExports())
        @if ($exports === [])
            <p class="text-sm text-gray-500">No downloads are available yet.</p>
        @else
        <div class="overflow-x-auto">
            <table class="signals-records w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                <thead><tr><th class="p-2 text-left">Report / property</th><th class="p-2 text-left">Format / status</th><th class="p-2 text-right">Rows</th><th class="p-2 text-left">Expires</th><th class="p-2 text-right">Action</th></tr></thead>
                <tbody>
                    @foreach ($exports as $export)
                        <tr wire:key="export-{{ $export['id'] }}">
                            <td data-label="Report" class="p-2"><div><strong class="block">{{ $export['report_name'] }}</strong><span class="block text-xs">{{ $export['date_from'] }} – {{ $export['date_to'] }}</span>{{ $properties[$export['tracked_property_id']] ?? 'Unavailable property' }}</div></td>
                            <td data-label="Format / status" class="p-2"><div>{{ strtoupper($export['format']) }} · {{ $export['status'] }} @if ($export['failure_code'])<span class="block text-xs text-danger-600">{{ $export['failure_code'] }}</span>@endif @if ($export['notification_status'])<span class="block text-xs text-gray-500">Notification: {{ $export['notification_status'] }}</span>@endif</div></td>
                            <td data-label="Rows" class="p-2 text-right tabular-nums">{{ $export['row_count'] ?? '—' }}</td>
                            <td data-label="Expires" class="p-2 whitespace-nowrap">{{ $this->formatAggregateTimestamp($export['expires_at']) ?? '—' }}</td>
                            <td data-label="Action" class="p-2 text-right">@if ($export['status'] === 'ready')<x-filament::button size="sm" wire:click="downloadExport('{{ $export['id'] }}')">Download</x-filament::button>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </x-filament::section>
    @if ($this->canSchedule())
        @php($reports = $this->getReportOptions())
        <x-filament::section heading="Your recurring reports">
            <p class="mb-4 text-sm text-gray-500">Schedule any active report saved for one property, including a conversion funnel. Each export covers the previous full day or week in the property’s time zone.</p>
            @php($schedules = $this->getSchedules())
            @if ($schedules === [])
                <p class="text-sm text-gray-500">No schedules yet. Choose Schedule saved report to set up a daily or weekly export.</p>
            @else
            <div class="overflow-x-auto">
                <table class="signals-records w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                    <thead><tr><th class="p-2 text-left">Report</th><th class="p-2 text-left">Schedule</th><th class="p-2 text-left">Next run</th><th class="p-2 text-left">Delivery / state</th><th class="p-2 text-right">Action</th></tr></thead>
                    <tbody>
                        @foreach ($schedules as $schedule)
                            <tr wire:key="schedule-{{ $schedule['id'] }}">
                                <td data-label="Report" class="p-2"><div>{{ $reports[$schedule['saved_report_id']] ?? 'Unavailable report' }}<span class="block text-xs text-gray-500">{{ $properties[$schedule['tracked_property_id']] ?? 'Unavailable property' }}</span></div></td>
                                <td data-label="Schedule" class="p-2">{{ ucfirst($schedule['cadence']) }} · {{ strtoupper($schedule['format']) }}</td>
                                <td data-label="Next run" class="p-2 whitespace-nowrap">{{ $this->formatAggregateTimestamp($schedule['next_at']) ?? '—' }}</td>
                                <td data-label="Delivery / state" class="p-2"><div>{{ $schedule['notification_channel'] ?? 'In-panel' }} · {{ $schedule['is_active'] ? 'Active' : 'Inactive' }} @if ($schedule['failure_code'])<span class="block text-xs text-danger-600">{{ $schedule['failure_code'] }}</span>@endif</div></td>
                                <td data-label="Action" class="p-2 text-right"><x-filament::button size="sm" color="danger" wire:click="removeSchedule('{{ $schedule['id'] }}')" wire:confirm="Remove this recurring report?">Remove</x-filament::button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
