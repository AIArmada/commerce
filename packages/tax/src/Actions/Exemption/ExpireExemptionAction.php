<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;
use AIArmada\Tax\States\TaxExemptionState\ExpiredState;
use RuntimeException;

final readonly class ExpireExemptionAction
{
    public function execute(TaxExemption $exemption): TaxExemption
    {
        return TaxExemption::query()->getConnection()->transaction(function () use ($exemption): TaxExemption {
            $locked = TaxOwnerScope::lockWritable(TaxExemption::query(), [$exemption->getKey()])->firstOrFail();
            $exemption->setRawAttributes($locked->getAttributes(), true)->unsetRelations();
            $exemption->status->transitionTo(ExpiredState::class);

            if ($exemption->isDirty('status')) {
                throw new RuntimeException('Tax exemption state transition was cancelled.');
            }

            return $exemption;
        });
    }
}
