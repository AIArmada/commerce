<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use Illuminate\Database\Eloquent\Model;

abstract class TaxZoneDeletionModel extends Model
{
    protected function performDeleteOnModel(): void
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->exists = false;
    }
}
