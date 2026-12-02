<?php

declare(strict_types=1);

namespace AIArmada\Membership\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final class LockedMembershipSubject
{
    private bool $active = true;

    private function __construct(private readonly Model $subject) {}

    private function __clone(): void {}

    public function __serialize(): array
    {
        throw new LogicException('A membership lock cannot be serialized.');
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A membership lock cannot be unserialized.');
    }

    /**
     * @template TResult
     *
     * @param  Closure(self): TResult  $operation
     * @return TResult
     */
    public static function run(Model | self $subject, Closure $operation): mixed
    {
        if ($subject instanceof self) {
            $subject->subject();

            return $operation($subject);
        }

        if (! $subject->exists || $subject->getKey() === null || $subject->getKey() === '') {
            throw new InvalidArgumentException('A persisted membership subject is required.');
        }

        return $subject->getConnection()->transaction(static function () use ($subject, $operation): mixed {
            $locked = $subject->newQuery()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
            $lease = new self($locked);

            try {
                return $operation($lease);
            } finally {
                $lease->active = false;
            }
        });
    }

    public function subject(): Model
    {
        if (! $this->active || $this->subject->getConnection()->transactionLevel() === 0) {
            throw new LogicException('The membership subject lock is no longer active.');
        }

        return $this->subject;
    }
}
