<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Support;

final class RegistrationDeletionBatch
{
    /** @var array<string, true> */
    private array $approved = [];

    /** @param  list<string>  $ids */
    public function run(array $ids, callable $operation): void
    {
        $previous = $this->approved;
        $this->approved += array_fill_keys($ids, true);

        try {
            $operation();
        } finally {
            $this->approved = $previous;
        }
    }

    public function contains(string $id): bool
    {
        return isset($this->approved[$id]);
    }
}
