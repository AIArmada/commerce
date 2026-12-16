<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Persistence;

use Throwable;

trait DeletesAtomically
{
    public function delete(): ?bool
    {
        $connection = $this->getConnection();
        $initialLevel = $connection->transactionLevel();
        $wasExisting = $this->exists;
        $connection->beginTransaction();

        try {
            $deleted = $this->prepareAtomicDelete() ? parent::delete() : false;

            if ($deleted === false) {
                if ($connection->transactionLevel() > $initialLevel) {
                    $connection->rollBack($initialLevel);
                    $this->exists = $wasExisting;
                }

                return false;
            }

            $connection->commit();

            return $deleted;
        } catch (Throwable $exception) {
            if ($connection->transactionLevel() > $initialLevel) {
                $connection->rollBack($initialLevel);
                $this->exists = $wasExisting;
            }

            throw $exception;
        }
    }

    protected function prepareAtomicDelete(): bool
    {
        return true;
    }
}
