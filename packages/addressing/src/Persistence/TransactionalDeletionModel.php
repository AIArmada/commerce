<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Persistence;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Atomic Eloquent deletion lifecycle for reference records.
 *
 * @internal
 */
abstract class TransactionalDeletionModel extends Model
{
    public function delete(): ?bool
    {
        try {
            return $this->getConnection()->transaction(function (): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw new DeletionCancelled;
                }

                return $deleted;
            });
        } catch (DeletionCancelled) {
            return false;
        }
    }

    /** @param class-string<Model> $referenceClass */
    protected function referenceDeletionKey(string $referenceClass): string
    {
        $key = $this->getKey();

        if (! is_string($key) || $key !== $this->getRawOriginal($this->getKeyName())) {
            throw new LogicException('Invalid geography deletion identity.');
        }

        $canonical = new $referenceClass;

        if ($this->getConnection() !== $canonical->getConnection() || $this->getTable() !== $canonical->getTable()) {
            throw new LogicException('Geography deletion requires the canonical connection and table.');
        }

        return $key;
    }
}
