<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Drivers;

use AIArmada\Rewards\Contracts\RewardSourceFactReader;
use AIArmada\Rewards\Data\RewardSourceFact;
use Closure;
use InvalidArgumentException;

/**
 * Routes canonical source keys by prefix to the registered reader or lazy resolver.
 */
final class CompositeRewardSourceFactReader implements RewardSourceFactReader
{
    /**
     * @var array<string, RewardSourceFactReader|Closure(): RewardSourceFactReader>
     */
    private array $readers = [];

    /**
     * @param  array<string, RewardSourceFactReader|Closure(): RewardSourceFactReader>  $readers
     */
    public function __construct(array $readers = [])
    {
        foreach ($readers as $prefix => $reader) {
            $this->register($prefix, $reader);
        }
    }

    /**
     * @param  RewardSourceFactReader|Closure(): RewardSourceFactReader  $reader
     */
    public function register(string $prefix, RewardSourceFactReader | Closure $reader): self
    {
        if ($prefix === '') {
            throw new InvalidArgumentException('Reward source fact reader prefix cannot be empty.');
        }

        $this->readers[$prefix] = $reader;

        return $this;
    }

    public function read(string $sourceBusinessKey): ?RewardSourceFact
    {
        return $this->resolveReader($sourceBusinessKey)?->read($sourceBusinessKey);
    }

    public function readMany(array $sourceBusinessKeys): array
    {
        $keys = array_values(array_unique(array_map(
            static fn (string $sourceBusinessKey): string => $sourceBusinessKey,
            $sourceBusinessKeys,
        )));

        $facts = [];
        $groups = [];

        foreach ($keys as $key) {
            $reader = $this->resolveReader($key);

            if (! $reader instanceof RewardSourceFactReader) {
                $facts[$key] = null;

                continue;
            }

            $id = spl_object_id($reader);
            $groups[$id] ??= ['reader' => $reader, 'keys' => []];
            $groups[$id]['keys'][] = $key;
        }

        foreach ($groups as $group) {
            $read = $group['reader']->readMany($group['keys']);

            foreach ($group['keys'] as $key) {
                $fact = $read[$key] ?? null;
                $facts[$key] = $fact instanceof RewardSourceFact ? $fact : null;
            }
        }

        $ordered = [];

        foreach ($keys as $key) {
            $ordered[$key] = $facts[$key] ?? null;
        }

        return $ordered;
    }

    private function resolveReader(string $sourceBusinessKey): ?RewardSourceFactReader
    {
        foreach ($this->readers as $prefix => $reader) {
            if (! str_starts_with($sourceBusinessKey, $prefix)) {
                continue;
            }

            return $reader instanceof Closure ? $reader() : $reader;
        }

        return null;
    }
}
