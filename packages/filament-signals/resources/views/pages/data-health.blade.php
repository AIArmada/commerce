<x-filament-panels::page class="signals-report">
    @php($health = $this->getSnapshot())
    @php($projection = $health['projections'])
    @php($privacy = $health['privacy'])
    @php($browserSignals = $privacy['browser_signals'])
    @php($ipMode = (string) $privacy['ip_tracking']['mode'])
    @php($ipDetail = $this->ipTrackingDetail($ipMode))
    @php($minCohortSize = (int) $privacy['reporting_privacy']['min_cohort_size'])
    @php($suppressionScope = (string) $privacy['reporting_privacy']['suppression_scope'])
    @php($hasRelaxedMode = $ipMode === 'raw' || $minCohortSize === 0 || in_array('exempt', $privacy['base_policies'], true))
    <x-filament::section heading="Data reliability">
        <p class="text-sm text-gray-500">{{ $this->propertyLabel() }} · Snapshot of current operational state across retained data, not the dashboard date range. Refresh manually.</p>
        @if ($health['pending'] > 0 || $projection['pending'] > 0)
            <p role="status" class="mt-3 text-sm font-medium text-warning-600">Work is pending. Recent dashboard totals may not yet reflect accepted observations.</p>
        @endif
        @if ($health['quarantined'] > 0)
            <p role="alert" class="mt-3 text-sm font-medium text-danger-600">Quarantined receipts require operator investigation. Do not infer lost business transactions from telemetry receipts.</p>
        @endif
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach (['pending' => 'Pending receipts', 'processed_24h' => 'Processed receipts (24h)', 'discarded_24h' => 'Discarded receipts (24h)', 'quarantined' => 'Quarantined receipts', 'retained_events_count' => 'Retained events'] as $key => $label)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <p class="text-sm text-gray-500">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums">{{ $key === 'retained_events_count' && $health['retained_events_is_approximate'] ? '≈ ' : '' }}{{ number_format($health[$key]) }}</p>
                    @if ($key === 'retained_events_count' && $health['retained_events_is_capped'])
                        <p class="text-xs text-gray-500">At least this many (count capped)</p>
                    @endif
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
    <x-filament::section heading="Privacy posture">
        <p class="text-sm text-gray-500">Effective runtime privacy configuration for {{ $this->propertyLabel() }}. Relaxed settings are explicit operator choices and do not establish legal compliance automatically.</p>
        @if ($privacy['errors'] !== [])
            <div role="alert" class="mt-4 rounded-lg border border-danger-300 bg-danger-50 p-4 text-sm text-danger-800 dark:border-danger-500/40 dark:bg-danger-500/10 dark:text-danger-200">
                <p class="font-semibold">Configuration errors (fail-closed behavior active)</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($privacy['errors'] as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($privacy['warnings'] !== [])
            <div role="status" class="mt-4 rounded-lg border border-warning-300 bg-warning-50 p-4 text-sm text-warning-800 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-200">
                <p class="font-semibold">Privacy notices and warnings</p>
                <ul class="mt-2 list-disc space-y-1 pl-5">
                    @foreach ($privacy['warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($hasRelaxedMode)
            <p role="status" class="mt-3 text-sm font-medium text-warning-700 dark:text-warning-300">Relaxed privacy mode is active. Verify disclosures, retention, and legal basis for your jurisdiction.</p>
        @endif
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Policy version / profile</p>
                <p class="mt-1 text-lg font-semibold">{{ $privacy['policy_version'] ?? 'Unversioned' }}</p>
                <p class="mt-1 text-xs text-gray-500">Profile: {{ $privacy['profile'] ?? 'Default' }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Identifier strategy</p>
                <p class="mt-1 text-lg font-semibold">{{ str_replace('_', ' ', $privacy['identifiers']['strategy']) }}</p>
                <p class="mt-1 text-xs text-gray-500">Key: {{ $privacy['identifiers']['strategy'] }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">IP treatment mode</p>
                <p class="mt-1 text-lg font-semibold">{{ str_replace('_', ' ', $ipMode) }}</p>
                @if ($ipDetail !== null)
                    <p class="mt-1 text-xs text-gray-500">{{ $ipDetail }}</p>
                @elseif ($ipMode === 'raw')
                    <p class="mt-1 text-xs font-medium text-warning-600 dark:text-warning-400">Stored without truncation or hashing</p>
                @else
                    <p class="mt-1 text-xs text-gray-500">IP addresses are discarded</p>
                @endif
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm text-gray-500">Cohort suppression</p>
                <p class="mt-1 text-lg font-semibold tabular-nums">
                    @if ($minCohortSize === 0)
                        Disabled
                    @else
                        Min {{ number_format($minCohortSize) }} {{ $minCohortSize === 1 ? 'actor' : 'actors' }}
                    @endif
                </p>
                <p class="mt-1 text-xs text-gray-500">Scope: {{ str_replace('_', ' ', $suppressionScope) }}</p>
            </div>
        </div>
        <div class="mt-4">
            <h3 class="text-sm font-medium text-gray-700 dark:text-gray-200">Per-purpose policies</h3>
            <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
                @foreach (['analytics' => 'Analytics', 'marketing' => 'Marketing', 'identity_linkage' => 'Identity linkage', 'precise_location' => 'Precise location', 'experience_recording' => 'Experience recording'] as $purpose => $label)
                    @php($effectivePolicy = (string) ($privacy['policies'][$purpose] ?? 'required'))
                    @php($basePolicy = (string) ($privacy['base_policies'][$purpose] ?? $effectivePolicy))
                    <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10">
                        <p class="text-xs text-gray-500">{{ $label }}</p>
                        <p class="mt-1 text-sm font-semibold">{{ $effectivePolicy }}</p>
                        @if ($basePolicy !== $effectivePolicy)
                            <p class="mt-1 text-xs text-warning-600 dark:text-warning-400">Base: {{ $basePolicy }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
        <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm font-medium">Global Privacy Control (GPC)</p>
                <p class="mt-1 text-sm">Mode: <span class="font-semibold">{{ $browserSignals['gpc_mode'] }}</span> · Signal: {{ $browserSignals['gpc_active'] ? 'Active' : 'Inactive' }} · Applied: {{ $browserSignals['gpc_applied'] ? 'Yes' : 'No' }}</p>
                <p class="mt-1 text-xs text-gray-500">Suppressed purposes: {{ $browserSignals['gpc_suppressed_purposes'] === [] ? 'None' : implode(', ', $browserSignals['gpc_suppressed_purposes']) }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                <p class="text-sm font-medium">Do Not Track (DNT)</p>
                <p class="mt-1 text-sm">Mode: <span class="font-semibold">{{ $browserSignals['dnt_mode'] }}</span> · Signal: {{ $browserSignals['dnt_active'] ? 'Active' : 'Inactive' }} · Applied: {{ $browserSignals['dnt_applied'] ? 'Yes' : 'No' }}</p>
                <p class="mt-1 text-xs text-gray-500">Suppressed purposes: {{ $browserSignals['dnt_suppressed_purposes'] === [] ? 'None' : implode(', ', $browserSignals['dnt_suppressed_purposes']) }}</p>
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
