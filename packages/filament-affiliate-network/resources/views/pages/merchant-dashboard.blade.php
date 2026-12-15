<x-filament-panels::page>
    <div class="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
        @foreach ($this->getStats() as $stat)
            <x-filament::section>
                <div class="flex items-center gap-4">
                    <div class="flex-shrink-0">
                        <x-filament::icon
                            :icon="$stat->getIcon()"
                            class="h-8 w-8 text-gray-400"
                        />
                    </div>
                    <div class="flex-1">
                        <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                            {{ $stat->getLabel() }}
                        </p>
                        <p class="text-2xl font-bold text-gray-900 dark:text-white">
                            {{ $stat->getValue() }}
                        </p>
                        @if ($stat->getDescription())
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $stat->getDescription() }}
                            </p>
                        @endif
                    </div>
                </div>
            </x-filament::section>
        @endforeach
    </div>

    <x-filament::section>
        <x-slot name="heading">Merchant receivables</x-slot>
        <x-slot name="description">Commercial amounts owed by merchants, separated by currency. Creator share is not a confirmed creator payment.</x-slot>
        @forelse ($this->getReceivableTotals() as $currency => $totals)
            <div class="grid grid-cols-1 gap-4 border-b border-gray-200 py-3 dark:border-gray-700 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Unbilled gross</p>
                    <p class="font-semibold">{{ \AIArmada\CommerceSupport\Support\MoneyFormatter::formatMinor($totals['unbilled_minor'], $currency) }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Issued and unpaid</p>
                    <p class="font-semibold">{{ \AIArmada\CommerceSupport\Support\MoneyFormatter::formatMinor($totals['outstanding_minor'], $currency) }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Available merchant credits</p>
                    <p class="font-semibold">{{ \AIArmada\CommerceSupport\Support\MoneyFormatter::formatMinor($totals['available_credit_minor'], $currency) }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Issued network fee</p>
                    <p class="font-semibold">{{ \AIArmada\CommerceSupport\Support\MoneyFormatter::formatMinor($totals['issued_fee_minor'], $currency) }}</p>
                </div>
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">Issued creator share</p>
                    <p class="font-semibold">{{ \AIArmada\CommerceSupport\Support\MoneyFormatter::formatMinor($totals['issued_creator_share_minor'], $currency) }}</p>
                </div>
            </div>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">No unbilled or issued unpaid commercial amounts.</p>
        @endforelse
    </x-filament::section>

    <div class="mt-8 grid grid-cols-1 gap-6 lg:grid-cols-2">
        {{-- Recent Applications --}}
        <x-filament::section>
            <x-slot name="heading">
                Pending Applications
            </x-slot>

            @if ($this->getRecentApplications()->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    No pending applications.
                </p>
            @else
                <div class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach ($this->getRecentApplications() as $application)
                        <div class="flex items-center justify-between py-3">
                            <div>
                                <p class="font-medium text-gray-900 dark:text-white">
                                    {{ $application->offerName ?? 'Unknown Offer' }}
                                </p>
                                <p class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ $application->affiliateCode ?? 'Unknown Affiliate' }}
                                    &mdash; {{ $application->createdAt->diffForHumans() }}
                                </p>
                            </div>
                            <x-filament::badge color="warning">
                                Pending
                            </x-filament::badge>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        {{-- Top Offers --}}
        <x-filament::section>
            <x-slot name="heading">
                Top Offers
            </x-slot>

            @if ($this->getTopOffers()->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    No active offers yet.
                </p>
            @else
                <div class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach ($this->getTopOffers() as $offer)
                        <div class="flex items-center justify-between py-3">
                            <div>
                                <p class="font-medium text-gray-900 dark:text-white">
                                    {{ $offer->name }}
                                </p>
                                <p class="text-sm text-gray-500 dark:text-gray-400">
                                    {{ $offer->site?->name ?? 'Unknown Site' }}
                                </p>
                            </div>
                            <div class="text-right">
                                <p class="font-medium text-gray-900 dark:text-white">
                                    {{ $offer->applications_count }} affiliates
                                </p>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </x-filament::section>
    </div>
</x-filament-panels::page>
