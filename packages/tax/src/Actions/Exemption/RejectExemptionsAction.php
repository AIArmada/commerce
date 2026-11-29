<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;

final readonly class RejectExemptionsAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids, string $reason): void
    {
        if ($ids === []) {
            return;
        }

        TaxExemption::query()->getConnection()->transaction(function () use ($ids, $reason): void {
            $action = app(RejectExemptionAction::class);

            foreach (TaxOwnerScope::lockWritable(TaxExemption::query(), $ids) as $exemption) {
                $action->executeLocked($exemption, $reason);
            }
        });
    }
}
