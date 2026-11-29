<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\States\TaxExemptionState\RejectedState;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final readonly class RejectExemptionAction
{
    public function execute(TaxExemption $exemption, string $reason): TaxExemption
    {
        return TaxExemption::query()->getConnection()->transaction(function () use ($exemption, $reason): TaxExemption {
            $locked = TaxOwnerScope::lockWritable(TaxExemption::query(), [$exemption->getKey()])->firstOrFail();
            $exemption->setRawAttributes($locked->getAttributes(), true)->unsetRelations();

            return $this->executeLocked($exemption, $reason);
        });
    }

    /**
     * @param  list<int|string>  $ids
     */
    public function executeMany(array $ids, string $reason): void
    {
        if ($ids === []) {
            return;
        }

        TaxExemption::query()->getConnection()->transaction(function () use ($ids, $reason): void {
            foreach (TaxOwnerScope::lockWritable(TaxExemption::query(), $ids) as $exemption) {
                $this->executeLocked($exemption, $reason);
            }
        });
    }

    private function executeLocked(TaxExemption $exemption, string $reason): TaxExemption
    {
        if (! $exemption->status->canTransitionTo(RejectedState::class)) {
            throw new AuthorizationException('Only pending or under-review exemptions can be rejected.');
        }

        $exemption->rejection_reason = $reason;
        $exemption->status->transitionTo(RejectedState::class);

        if ($exemption->isDirty('status')) {
            throw new RuntimeException('Tax exemption state transition was cancelled.');
        }

        return $exemption;
    }
}
