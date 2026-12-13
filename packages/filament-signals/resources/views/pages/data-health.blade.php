<x-filament-panels::page class="signals-report">
    @php($health = $this->getSnapshot())
    @php($projection = $health['projections'])
    <x-filament::section heading="Data reliability">
        <p class="text-sm text-gray-500">{{ $this->propertyLabel() }} · Snapshot of current operational state across retained data, not the dashboard date range. Refresh manually.</p>
        @if ($health['pending'] > 0 || $projection['pending'] > 0)
            <p role="status" class="mt-3 text-sm font-medium text-warning-600">Work is pending. Recent dashboard totals may not yet reflect accepted observations.</p>
        @endif
        @if ($health['quarantined'] > 0)
            <p role="alert" class="mt-3 text-sm font-medium text-danger-600">Quarantined receipts require operator investigation. Do not infer lost business transactions from telemetry receipts.</p>
        @endif
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach (['pending' => 'Pending receipts', 'processed' => 'Processed receipts', 'discarded' => 'Discarded receipts', 'quarantined' => 'Quarantined receipts', 'retained_events' => 'Retained events'] as $key => $label)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <p class="text-sm text-gray-500">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($health[$key]) }}</p>
                </div>
            @endforeach
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Oldest pending receipt</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ $health['oldest_pending_seconds'] === null ? 'None' : number_format($health['oldest_pending_seconds']) . ' s' }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Pending projection work</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($projection['pending']) }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Oldest pending projection</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ $projection['oldest_pending_seconds'] === null ? 'None' : number_format($projection['oldest_pending_seconds']) . ' s' }}</p>
            </div>
        </div>
    </x-filament::section>
    <x-filament::section heading="Freshness timestamps">
        <dl class="space-y-3 text-sm">
            @foreach (['Last processed receipt' => $health['last_processed_at'], 'Last daily projection refresh' => $projection['last_daily_refresh_at'], 'Last hourly projection refresh' => $projection['last_hourly_refresh_at']] as $label => $value)
                <div class="flex flex-wrap justify-between gap-2"><dt>{{ $label }}</dt><dd class="tabular-nums">{{ $value ?? 'No observation' }}</dd></div>
            @endforeach
        </dl>
        <p class="mt-4 text-sm text-gray-500">Timestamps include their offset. A recent refresh does not establish completeness of every property or calendar bucket. Receipt totals exclude expired receipts; retained events follow configured retention.</p>
    </x-filament::section>
</x-filament-panels::page>
