<?php

declare(strict_types=1);

namespace AIArmada\Tax\Actions;

use AIArmada\Tax\Persistence\TaxClassDeletion;

final readonly class DeleteTaxClassesAction
{
    /**
     * @param  list<int|string>  $ids
     */
    public function execute(array $ids): void
    {
        TaxClassDeletion::execute($ids);
    }
}
