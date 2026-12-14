<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Actions;

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\ResolveLegOwnerQuery;
use AIArmada\CommerceSupport\Support\OwnerContext;
use RuntimeException;

final class SupersedeConversionLeg
{
    public function __construct(
        private readonly ResolveLegOwnerQuery $owners,
    ) {}

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    public function execute(NetworkConversionLeg $leg, string $reason, array $decisionMetadata = []): NetworkConversionLeg
    {
        return OwnerContext::withOwner($this->owners->forLeg($leg), fn (): NetworkConversionLeg => $this->supersede($leg, $reason, $decisionMetadata));
    }

    /**
     * @param  array<string, mixed>  $decisionMetadata
     */
    private function supersede(NetworkConversionLeg $leg, string $reason, array $decisionMetadata): NetworkConversionLeg
    {
        return $leg->getConnection()->transaction(function () use ($leg, $reason, $decisionMetadata): NetworkConversionLeg {
            $locked = NetworkConversionLeg::query()
                ->withoutGlobalScopes()
                ->whereKey($leg->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== LegStatus::Provisional) {
                return $locked;
            }

            $metadata = array_merge($locked->metadata ?? [], ['superseded_reason' => $reason], $decisionMetadata);
            unset($metadata['managed_commission_schedule']);

            if (! $locked->forceFill([
                'status' => LegStatus::Superseded,
                'commission_minor' => 0,
                'fee_minor' => 0,
                'fee_bp' => 0,
                'payout_minor' => 0,
                'tier_rate_bp' => null,
                'tier_min_volume_minor' => null,
                'metadata' => $metadata,
            ])->save()) {
                throw new RuntimeException('Conversion supersession was cancelled.');
            }

            return $locked;
        });
    }
}
