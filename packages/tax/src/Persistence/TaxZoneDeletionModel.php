<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

abstract class TaxZoneDeletionModel extends TaxModel
{
    protected function performDeleteOnModel(): void
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->exists = false;
    }
}
