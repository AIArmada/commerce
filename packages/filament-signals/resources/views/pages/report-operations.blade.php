<x-filament-panels::page class="signals-report">
    @php($properties = $this->getPropertyOptions())
    <x-filament::section heading="Your recent exports">
        <p class="mb-4 text-sm text-gray-500">Queue a complete export from Event Explorer. Jobs are property- and requester-bound and expire automatically. Refresh status to see completed jobs.</p>
        @php($exports = $this->getExports())
        @if ($exports === [])
            <p class="text-sm text-gray-500">No unexpired exports. Choose a property and query in Event Explorer to get started.</p>
        @else
        <div class="overflow-x-auto">
            <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                <thead><tr><th class="p-2 text-left">Property</th><th class="p-2 text-left">Format / status</th><th class="p-2 text-right">Rows</th><th class="p-2 text-left">Expires</th><th class="p-2 text-right">Action</th></tr></thead>
                <tbody>
                    @foreach ($exports as $export)
                        <tr wire:key="export-{{ $export['id'] }}">
                            <td class="p-2">{{ $properties[$export['tracked_property_id']] ?? 'Unavailable property' }}</td>
                            <td class="p-2">{{ strtoupper($export['format']) }} · {{ $export['status'] }} @if ($export['failure_code'])<span class="block text-xs text-danger-600">{{ $export['failure_code'] }}</span>@endif @if ($export['notification_status'])<span class="block text-xs text-gray-500">Notification: {{ $export['notification_status'] }}</span>@endif</td>
                            <td class="p-2 text-right tabular-nums">{{ $export['row_count'] ?? '—' }}</td>
                            <td class="p-2 whitespace-nowrap">{{ $export['expires_at'] }}</td>
                            <td class="p-2 text-right">@if ($export['status'] === 'ready')<x-filament::button size="sm" wire:click="downloadExport('{{ $export['id'] }}')">Download</x-filament::button>@endif</td>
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
            <p class="mb-4 text-sm text-gray-500">Daily and weekly reports cover the previous complete calendar period in the saved property's timezone. Notifications are optional; exports remain access-controlled.</p>
            @php($schedules = $this->getSchedules())
            @if ($schedules === [])
                <p class="text-sm text-gray-500">No scheduled reports. Save a property-specific Explorer report and schedule it here.</p>
            @else
            <div class="overflow-x-auto">
                <table class="w-full divide-y divide-gray-200 text-sm dark:divide-white/10">
                    <thead><tr><th class="p-2 text-left">Report</th><th class="p-2 text-left">Schedule</th><th class="p-2 text-left">Next run</th><th class="p-2 text-left">Delivery / state</th><th class="p-2 text-right">Action</th></tr></thead>
                    <tbody>
                        @foreach ($schedules as $schedule)
                            <tr wire:key="schedule-{{ $schedule['id'] }}">
                                <td class="p-2">{{ $reports[$schedule['saved_report_id']] ?? 'Unavailable report' }}<span class="block text-xs text-gray-500">{{ $properties[$schedule['tracked_property_id']] ?? 'Unavailable property' }}</span></td>
                                <td class="p-2">{{ ucfirst($schedule['cadence']) }} · {{ strtoupper($schedule['format']) }}</td>
                                <td class="p-2 whitespace-nowrap">{{ $schedule['next_at'] }}</td>
                                <td class="p-2">{{ $schedule['notification_channel'] ?? 'In-panel' }} · {{ $schedule['is_active'] ? 'Active' : 'Inactive' }} @if ($schedule['failure_code'])<span class="block text-xs text-danger-600">{{ $schedule['failure_code'] }}</span>@endif</td>
                                <td class="p-2 text-right"><x-filament::button size="sm" color="danger" wire:click="removeSchedule('{{ $schedule['id'] }}')" wire:confirm="Remove this recurring report?">Remove</x-filament::button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
