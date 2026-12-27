<?php

declare(strict_types=1);

namespace AIArmada\Tax\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use Throwable;

abstract class TaxModel extends Model
{
    public function save(array $options = []): bool
    {
        $connection = $this->getConnection();
        $connection->beginTransaction();

        try {
            if ($this->exists && $this->locksPersistedRowOnSave() && $this->locksPersistedRowBeforeReferences()) {
                $this->lockPersistedRow();
            }

            $this->lockTaxReferences();

            if ($this->exists && $this->locksPersistedRowOnSave() && ! $this->locksPersistedRowBeforeReferences()) {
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

    protected function performDeleteOnModel(): void
    {
        $this->guardTaxDeletion();

        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->exists = false;
    }

    protected function guardTaxDeletion(): void
    {
        $config = OwnerScopeConfigFactory::forModelClass(static::class);

        if (! $config->enabled) {
            return;
        }

        $ownerType = $this->getAttribute($config->ownerTypeColumn);
        $ownerId = $this->getAttribute($config->ownerIdColumn);

        if (($ownerType === null) !== ($ownerId === null)) {
            throw new InvalidArgumentException('Owner type and owner id must both be present or both be null.');
        }

        if ($ownerType === null && $ownerId === null) {
            if (! OwnerContext::isExplicitGlobal()) {
                throw new AuthorizationException(sprintf(
                    'Explicit global owner context is required to delete global %s records.',
                    static::class,
                ));
            }

            return;
        }

        $owner = OwnerContext::resolveConfigured($config);

        if ($owner === null || $ownerType !== $owner->getMorphClass() || (string) $ownerId !== (string) $owner->getKey()) {
            throw new AuthorizationException(sprintf('Cross-owner delete blocked for %s.', static::class));
        }
    }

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
