<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\States\TaxExemptionState\ApprovedState;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use RuntimeException;

final readonly class ApproveExemptionAction
{
    public function execute(TaxExemption $exemption): TaxExemption
    {
        return TaxExemption::query()->getConnection()->transaction(function () use ($exemption): TaxExemption {
            $locked = TaxOwnerScope::lockWritable(TaxExemption::query(), [$exemption->getKey()])->firstOrFail();
            $exemption->setRawAttributes($locked->getAttributes(), true)->unsetRelations();

            return $this->executeLocked($exemption);
        });
    }

    /**
     * @param  list<int|string>  $ids
     */
    public function executeMany(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        TaxExemption::query()->getConnection()->transaction(function () use ($ids): void {
            foreach (TaxOwnerScope::lockWritable(TaxExemption::query(), $ids) as $exemption) {
                $this->executeLocked($exemption);
            }
        });
    }

    private function executeLocked(TaxExemption $exemption): TaxExemption
    {
        if (! $exemption->status->canTransitionTo(ApprovedState::class)) {
            throw new AuthorizationException('Only pending or under-review exemptions can be approved.');
        }

        $exemption->verified_at ??= CarbonImmutable::now();
        $exemption->status->transitionTo(ApprovedState::class);

        if ($exemption->isDirty('status')) {
            throw new RuntimeException('Tax exemption state transition was cancelled.');
        }

        return $exemption;
    }
}
