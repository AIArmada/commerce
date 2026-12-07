<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class EnsureEventTaxonomyTermAction
{
    /** @param array{name?: string, description?: string|null, is_hierarchical?: bool, is_active?: bool} $definition */
    public function handle(string $taxonomyCode, string $name, array $definition = []): string
    {
        $this->validateName($name);

        return $this->connection()->transaction(fn (): string => (string) $this->ensureTerm(
            $this->ensureTaxonomy($taxonomyCode, $definition),
            $name,
        )->getKey());
    }

    /** @param array{name?: string, description?: string|null, is_hierarchical?: bool, is_active?: bool} $definition */
    public function ensureTaxonomy(string $code, array $definition): EventTaxonomy
    {
        if (mb_trim($code) === '' || mb_strlen($code) > 255) {
            throw new InvalidArgumentException('Invalid taxonomy code.');
        }

        $connection = $this->connection();

        return OwnerContext::withOwner(null, function () use ($code, $definition, $connection): EventTaxonomy {
            try {
                $taxonomy = $connection->transaction(fn (): EventTaxonomy => EventTaxonomy::query()->firstOrCreate(
                    ['code' => $code],
                    [
                        'name' => $definition['name'] ?? $code,
                        'description' => $definition['description'] ?? null,
                        'is_hierarchical' => $definition['is_hierarchical'] ?? false,
                        'is_active' => $definition['is_active'] ?? true,
                    ],
                ));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                $taxonomy = EventTaxonomy::query()->where('code', $code)->first() ?? throw $exception;
            }

            if (! $taxonomy->exists) {
                throw new RuntimeException('Event taxonomy persistence was cancelled.');
            }

            return $taxonomy;
        });
    }

    public function ensureTerm(EventTaxonomy $taxonomy, string $name): EventTerm
    {
        $name = $this->validateName($name);
        $code = Str::slug($name);

        if ($code === '') {
            $code = $name;
        }

        if (mb_strlen($code) > 255) {
            throw new InvalidArgumentException('Invalid taxonomy term code.');
        }

        $connection = $this->connection();

        if (! $taxonomy->exists || $taxonomy->getConnection() !== $connection) {
            throw new InvalidArgumentException('Taxonomy must be persisted on the configured connection.');
        }

        return OwnerContext::withOwner(null, fn (): EventTerm => $connection->transaction(function () use ($taxonomy, $name, $code, $connection): EventTerm {
            EventTaxonomy::query()->whereKey($taxonomy->getKey())->lockForUpdate()->firstOrFail();

            try {
                $term = $connection->transaction(fn (): EventTerm => EventTerm::query()->firstOrCreate(
                    ['event_taxonomy_id' => $taxonomy->getKey(), 'code' => $code],
                    ['name' => $name, 'sort_order' => 0, 'is_active' => true],
                ));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception)) {
                    throw $exception;
                }

                $term = EventTerm::query()
                    ->where('event_taxonomy_id', $taxonomy->getKey())
                    ->where('code', $code)
                    ->first() ?? throw $exception;
            }

            if (! $term->exists) {
                throw new RuntimeException('Event term persistence was cancelled.');
            }

            return $term;
        }));
    }

    private function validateName(string $name): string
    {
        $name = mb_trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException('Taxonomy term name must contain between 1 and 255 characters.');
        }

        return $name;
    }

    private function connection(): ConnectionInterface
    {
        $connection = (new EventTaxonomy)->getConnection();

        if ($connection !== (new EventTerm)->getConnection()) {
            throw new RuntimeException('Taxonomies and terms must share a database connection.');
        }

        return $connection;
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getCode()) === '23505';
    }
}
