<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Models\TaxZone;
use AIArmada\Tax\Queries\TaxOwnerScope;
use RuntimeException;

final readonly class DeleteTaxZonesAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids): void
    {
        TaxZone::query()->getConnection()->transaction(function () use ($ids): void {
            foreach (TaxOwnerScope::lockWritable(TaxZone::query(), $ids) as $record) {
                if ($record->delete() !== true) {
                    throw new RuntimeException('Tax zone deletion was cancelled.');
                }
            }
        });
    }
}
