<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

abstract class TaxModel extends Model
{
    public function save(array $options = []): bool
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();

        try {
            $this->lockTaxReferences();

            if ($this->exists && $this->locksPersistedRowOnSave()) {
                $this->lockPersistedRow();
            }

            $saved = parent::save($options);

            if ($saved === false) {
                $connection->rollBack();

                return false;
            }

            $connection->commit();

            return $saved;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    protected function lockTaxReferences(): void {}

    protected function locksPersistedRowOnSave(): bool
    {
        return true;
    }

    private function lockPersistedRow(): void
    {
        $row = $this->newQuery()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($this->getKey())
            ->lockForUpdate()
            ->first(['id', 'owner_type', 'owner_id']);

        if ($row === null) {
            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }

        if ((string) $row->getAttribute('owner_type') !== (string) $this->getAttribute('owner_type')
            || (string) $row->getAttribute('owner_id') !== (string) $this->getAttribute('owner_id')) {
            throw new AuthorizationException('Tax record owner changed while saving.');
        }
    }
}
