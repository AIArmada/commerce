<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

final readonly class ApproveExemptionsAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids): void
    {
        app(ApproveExemptionAction::class)->executeMany($ids);
    }
}
