<?php

declare(strict_types=1);

namespace AIArmada\Pricing\Persistence;

use Closure;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

abstract class AtomicPriceListPersistence extends Model
{
    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return $this->transactionalWrite(fn (): bool => parent::save($options)) === true;
    }

    public function delete(): ?bool
    {
        return $this->transactionalWrite(fn (): ?bool => parent::delete());
    }

    /** @param Closure(): (bool|null) $write */
    private function transactionalWrite(Closure $write): ?bool
    {
        $cancelled = new RuntimeException('Price list write was cancelled.');

        try {
            return $this->getConnection()->transaction(function () use ($write, $cancelled): ?bool {
                $result = $write();

                if ($result === false) {
                    throw $cancelled;
                }

                return $result;
            });
        } catch (RuntimeException $exception) {
            if ($exception !== $cancelled) {
                throw $exception;
            }

            return false;
        }
    }
}
