<x-filament-panels::page>
    <x-filament::section>
        <form wire:submit="loadScope" class="space-y-3">
            <label for="claim-scope" class="text-sm font-medium">Merchant scope reference</label>
            <x-filament::input.wrapper>
                <x-filament::input id="claim-scope" wire:model="scopeReference" required maxlength="191" />
            </x-filament::input.wrapper>
            @error('scopeReference')
                <p class="text-sm text-danger-600">{{ $message }}</p>
            @enderror
            <x-filament::button type="submit">Load claims</x-filament::button>
        </form>
    </x-filament::section>

    @if($this->activeScope !== null)
        <x-filament::section>
            <x-slot name="heading">Claims for {{ $this->activeScope }}</x-slot>
            <div class="space-y-3">
                @forelse($claims as $claim)
                    <div class="flex flex-wrap items-center justify-between gap-2" wire:key="claim-{{ $claim->id }}">
                        <div>
                            <div class="font-medium">{{ $claim->externalReference }}</div>
                            <div class="text-sm">{{ $claim->eventType }} · {{ $claim->status }} · Version {{ $claim->version }}</div>
                        </div>
                        <x-filament::button wire:click="selectClaim('{{ $claim->id }}')" color="gray">Review</x-filament::button>
                    </div>
                @empty
                    <p>No claims on this page.</p>
                @endforelse
            </div>
            <div class="mt-4 flex gap-2">
                @if($this->cursor !== null)
                    <x-filament::button wire:click="firstPage" color="gray">First page</x-filament::button>
                @endif
                @if(count($claims) === 50)
                    <x-filament::button wire:click="nextPage('{{ $claims[49]->id }}')" color="gray">Next page</x-filament::button>
                @endif
            </div>
        </x-filament::section>
    @endif

    @if($this->claimId !== null)
        <x-filament::section>
            <x-slot name="heading">Immutable claim history</x-slot>
            <div class="space-y-3">
                @foreach($history as $event)
                    <div wire:key="history-{{ $event->version }}" class="text-sm">
                        <p class="font-medium">Version {{ $event->version }} · {{ $event->action }} · {{ $event->status }}</p>
                        <p>{{ $event->recordedAt->toIso8601String() }} · {{ $event->actorReference }}</p>
                        <p>Reported: {{ $event->reportedMinor }} minor units {{ $event->currency }}</p>
                        @if($event->verifiedRevenueMinor !== null)
                            <p>Verified: {{ $event->verifiedRevenueMinor }} minor units {{ $event->currency }}</p>
                        @endif
                        @if($event->evidenceReference !== null)
                            <p>Evidence reference: {{ $event->evidenceReference }}</p>
                        @endif
                        @if($event->reasonCode !== null)
                            <p>Reason: {{ $event->reasonCode }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
            <form wire:submit="applyReview" class="mt-4 space-y-3">
                <label for="review-action" class="text-sm font-medium">Review action (version {{ $this->expectedVersion }})</label>
                <x-filament::input.wrapper>
                    <x-filament::input.select id="review-action" wire:model="reviewAction" required>
                        <option value="">Select action</option>
                        <option value="merchant_confirm">Merchant confirmation</option>
                        <option value="merchant_dispute">Merchant dispute</option>
                        <option value="request_evidence">Request evidence</option>
                        <option value="corroborate">Independently corroborate</option>
                        <option value="reject">Reject</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
                <label for="evidence-reference" class="text-sm font-medium">Opaque evidence reference</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="evidence-reference" wire:model="evidenceReference" maxlength="191" />
                </x-filament::input.wrapper>
                <label for="reason-code" class="text-sm font-medium">Reason code</label>
                <x-filament::input.wrapper>
                    <x-filament::input id="reason-code" wire:model="reasonCode" maxlength="64" />
                </x-filament::input.wrapper>
                @error('reviewAction')
                    <p class="text-sm text-danger-600">{{ $message }}</p>
                @enderror
                <x-filament::button type="submit">Submit review</x-filament::button>
            </form>
        </x-filament::section>
    @endif
</x-filament-panels::page>
