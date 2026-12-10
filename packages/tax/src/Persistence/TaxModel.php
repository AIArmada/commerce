<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use RuntimeException;

abstract class TaxModel extends Model
{
    public function save(array $options = []): bool
    {
        $rejected = new RuntimeException('Tax record save was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($options, $rejected): bool {
                if ($this->exists && $this->locksPersistedRowOnSave() && $this->locksPersistedRowBeforeReferences()) {
                    $this->lockPersistedRow();
                }

                $this->lockTaxReferences();

                if ($this->exists && $this->locksPersistedRowOnSave() && ! $this->locksPersistedRowBeforeReferences()) {
                    $this->lockPersistedRow();
                }

                $saved = parent::save($options);

                if ($saved === false) {
                    throw $rejected;
                }

                return $saved;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected function lockTaxReferences(): void {}

    protected function locksPersistedRowOnSave(): bool
    {
        return true;
    }

    protected function locksPersistedRowBeforeReferences(): bool
    {
        return false;
    }

    private function lockPersistedRow(): void
    {
        if ($this->getKey() !== $this->getRawOriginal($this->getKeyName())) {
            throw new AuthorizationException('Invalid tax record save identity.');
        }

        $config = OwnerScopeConfigFactory::forModelClass(static::class);
        $row = $this->newQuery()
            ->withoutGlobalScope(OwnerScope::class)
            ->whereKey($this->getKey())
            ->lockForUpdate()
            ->first([$this->getKeyName(), $config->ownerTypeColumn, $config->ownerIdColumn]);

        if ($row === null) {
            throw (new ModelNotFoundException)->setModel(static::class, [$this->getKey()]);
        }

        if ($row->getAttribute($config->ownerTypeColumn) !== $this->getAttribute($config->ownerTypeColumn)
            || ($row->getAttribute($config->ownerIdColumn) === null) !== ($this->getAttribute($config->ownerIdColumn) === null)
            || (string) $row->getAttribute($config->ownerIdColumn) !== (string) $this->getAttribute($config->ownerIdColumn)) {
            throw new AuthorizationException('Tax record owner changed while saving.');
        }
    }
}
