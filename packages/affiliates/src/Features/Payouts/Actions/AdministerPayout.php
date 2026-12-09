<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Payouts\Actions;

use AIArmada\Affiliates\Data\PayoutResult;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\PayoutStatus;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;

final readonly class AdministerPayout implements PayoutAdministration
{
    public function __construct(
        private CreatePayout $createPayout,
        private ProcessAffiliatePayout $processPayout,
        private UpdatePayoutStatus $updatePayoutStatus,
    ) {}

    public function payoutModelClass(): string
    {
        return AffiliatePayout::class;
    }

    /** @return array<string, string> */
    public function payoutStatusOptions(): array
    {
        return PayoutStatus::options();
    }

    public function payoutStatusColor(string $status): string
    {
        return PayoutStatus::colorFor($status);
    }

    public function payoutStatusLabel(string $status): string
    {
        return PayoutStatus::labelFor($status);
    }

    public function payoutCanTransitionTo(string $currentStatus, string $targetStatus): bool
    {
        $current = PayoutStatus::fromString($currentStatus, new AffiliatePayout);
        $target = PayoutStatus::resolveStateClassFor($targetStatus, new AffiliatePayout);

        return $current->canTransitionTo($target);
    }

    public function create(string $affiliateId, array $conversionIds, array $attributes = []): string
    {
        return (string) $this->createPayout->handle($conversionIds, $attributes, $affiliateId)->getKey();
    }

    public function process(string $payoutId): PayoutResult
    {
        return $this->processPayout->handle($this->findPayout($payoutId));
    }

    public function updateStatus(string $payoutId, string $status, ?string $notes = null, bool $retainNote = false): void
    {
        $this->updatePayoutStatus->handle($this->findPayout($payoutId), $status, $notes, retainNote: $retainNote);
    }

    private function findPayout(string $payoutId): AffiliatePayout
    {
        return OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(AffiliatePayout::class, $payoutId)
            : AffiliatePayout::query()->findOrFail($payoutId);
    }
}
