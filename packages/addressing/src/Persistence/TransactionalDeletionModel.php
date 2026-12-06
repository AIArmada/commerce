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

    protected function referenceDeletionKey(): string
    {
        $key = $this->getKey();

        if (! is_string($key) || $key !== $this->getRawOriginal($this->getKeyName())) {
            throw new LogicException('Invalid geography deletion identity.');
        }

        if ($this->getConnection() !== (new static)->getConnection()) {
            throw new LogicException('Geography deletion requires the canonical connection.');
        }

        return $key;
    }
}
