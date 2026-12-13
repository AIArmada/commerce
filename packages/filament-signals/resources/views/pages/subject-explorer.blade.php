<x-filament-panels::page class="signals-report">
    @php($list = $this->getList())
    @php($kind = $this::kind())
    <x-filament::section>
        <p class="mb-4 text-sm text-gray-500">{{ $this->dateFrom }} – {{ $this->dateTo }}. Only pseudonymous records and approved telemetry fields are displayed.</p>
        @if ($this->trackedPropertyId === '')
            <p>Select a tracked property using Filters to explore its visitors or sessions.</p>
        @else
            @if ($kind === 'session' && $this->visitorId !== '')
                <p class="mb-3 text-sm">Sessions for visitor {{ $this->visitorId }}</p>
            @endif
            <div class="overflow-x-auto">
                <table class="w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead><tr><th class="p-2 text-left">Record</th><th class="p-2 text-left">{{ $kind === 'visitor' ? 'First / last seen' : 'Started / ended' }}</th><th class="p-2 text-left">{{ $kind === 'visitor' ? 'Sessions' : 'Device / acquisition' }}</th><th class="p-2 text-right">Events</th><th class="p-2 text-right">Outcomes</th><th class="p-2 text-right">Explore</th></tr></thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($list['rows'] as $row)
                            <tr wire:key="subject-{{ $row['id'] }}">
                                <td class="p-2 font-mono text-xs">{{ $row['id'] }}</td>
                                <td class="p-2">{{ $row['first_seen_at'] ?? $row['started_at'] ?? '—' }}<div class="text-gray-500">{{ $row['last_seen_at'] ?? $row['ended_at'] ?? '—' }}</div></td>
                                <td class="p-2">
                                    @if ($kind === 'visitor')
                                        {{ $row['session_count'] }}
                                    @else
                                        {{ $row['device_type'] ?? 'Unknown' }} · {{ $row['browser'] ?? 'Unknown' }} · {{ $row['os'] ?? 'Unknown' }}
                                        <div class="text-gray-500">{{ $row['country_code'] ?? 'Unknown' }} ({{ $row['country_source'] ?? 'unknown' }}) · {{ $row['utm_source'] ?? 'Direct' }} / {{ $row['utm_medium'] ?? 'Direct' }}</div>
                                        <div class="text-gray-500">{{ $row['entry_path'] ?? '—' }} → {{ $row['exit_path'] ?? '—' }} · {{ number_format(($row['active_duration_milliseconds'] ?? 0) / 1000, 1) }}s active</div>
                                    @endif
                                </td>
                                <td class="p-2 text-right tabular-nums">{{ $row['event_count'] }}</td>
                                <td class="p-2 text-right tabular-nums">{{ $row['outcome_count'] }}</td>
                                <td class="p-2 text-right">
                                    <x-filament::button size="sm" wire:click="openTimeline('{{ $row['id'] }}')">Timeline</x-filament::button>
                                    @if ($kind === 'visitor' && \AIArmada\FilamentSignals\Features\Reporting\EntryPoints\Filament\Pages\SessionExplorer::canAccess())
                                        <x-filament::button size="sm" color="gray" tag="a" :href="$this->sessionUrl($row['id'])">Sessions</x-filament::button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td class="p-6 text-center text-gray-500" colspan="6">No matching records.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3 flex justify-end gap-2">
                <x-filament::button size="sm" color="gray" wire:click="firstList">First page</x-filament::button>
                @if ($list['next'] !== null)<x-filament::button size="sm" wire:click="nextList">Next page</x-filament::button>@endif
            </div>
        @endif
    </x-filament::section>
    @if ($this->selectedActor !== '' && $this->trackedPropertyId !== '')
        @php($timeline = $this->getTimeline())
        <x-filament::section heading="Event timeline">
            <div class="space-y-3">
                @forelse ($timeline['rows'] as $event)
                    <div class="border-b border-gray-200 pb-2 text-sm dark:border-gray-700" wire:key="event-{{ $event['id'] }}">
                        <span class="text-gray-500">{{ $event['occurred_at'] }}</span> · <strong>{{ $event['event_name'] }}</strong> · {{ $event['path'] ?? '—' }}
                        <div class="text-gray-500">{{ $event['source'] ?? 'Direct' }} / {{ $event['medium'] ?? 'Direct' }} · {{ $event['campaign'] ?? '—' }}
                            @if (isset($event['currency'])) · {{ $event['currency'] }} {{ $event['revenue_minor'] }} minor units @endif
                        </div>
                    </div>
                @empty
                    <p class="text-gray-500">No matching timeline observations.</p>
                @endforelse
            </div>
            <div class="mt-3 flex justify-end gap-2">
                <x-filament::button size="sm" color="gray" wire:click="firstTimeline">First page</x-filament::button>
                @if ($timeline['next'] !== null)<x-filament::button size="sm" wire:click="nextTimeline">Next page</x-filament::button>@endif
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
