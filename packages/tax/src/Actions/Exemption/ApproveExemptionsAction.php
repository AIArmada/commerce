<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Queries\TaxOwnerScope;

final readonly class ApproveExemptionsAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        TaxExemption::query()->getConnection()->transaction(function () use ($ids): void {
            $action = app(ApproveExemptionAction::class);

            foreach (TaxOwnerScope::lockWritable(TaxExemption::query(), $ids) as $exemption) {
                $action->executeLocked($exemption);
            }
        });
    }
}
