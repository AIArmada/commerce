<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions\Exemption;

final readonly class RejectExemptionsAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids, string $reason): void
    {
        app(RejectExemptionAction::class)->executeMany($ids, $reason);
    }
}
