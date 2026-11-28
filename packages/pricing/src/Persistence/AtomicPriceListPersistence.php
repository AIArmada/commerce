<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Persistence;

use Illuminate\Database\Eloquent\Model;

abstract class AtomicPriceListPersistence extends Model
{
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(fn (): bool => parent::save($options));
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(fn (): ?bool => parent::delete());
    }
}
