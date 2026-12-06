<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Persistence;

abstract class GeographyDeletionModel extends TransactionalDeletionModel
{
    protected static string $builder = GeographyBuilder::class;

    protected function performDeleteOnModel(): void
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->exists = false;
    }
}
