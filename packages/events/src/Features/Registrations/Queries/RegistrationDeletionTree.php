<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Queries;

use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use SplMinHeap;

final class RegistrationDeletionTree
{
    /**
     * @param  list<string>|null  $roots
     * @return list<string>
     */
    public function forEvent(string $eventId, ?array $roots = null): array
    {
        $class = ModelResolver::registrationClass();

        if ((new $class)->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Registration deletion preflight requires an active transaction.');
        }

        if ($roots !== null) {
            return $this->forRoots($class, $eventId, $roots);
        }

        $rows = $class::query()
            ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'parent_registration_id']);

        $parents = [];

        foreach ($rows as $row) {
            $id = (string) $row->getKey();
            $parent = $row->getAttribute('parent_registration_id');
            $parents[$id] = $parent === null ? null : (string) $parent;
        }

        foreach (array_chunk(array_keys($parents), 500) as $ids) {
            if ($class::query()
                ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
                ->whereIn('parent_registration_id', $ids)
                ->where('event_id', '!=', $eventId)
                ->exists()) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
            }
        }

        foreach ($parents as $parent) {
            if ($parent === null) {
                continue;
            }

            if (! array_key_exists($parent, $parents)) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
            }
        }

        return $this->orderTree($parents);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  list<string>  $roots
     * @return list<string>
     */
    private function forRoots(string $class, string $eventId, array $roots): array
    {
        if ($roots === []) {
            return [];
        }

        $connection = (new $class)->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable((new $class)->getTable());
        $placeholders = implode(', ', array_fill(0, count($roots), '?'));
        $sql = "WITH RECURSIVE registration_tree AS (
            SELECT id, parent_registration_id, event_id
            FROM {$table}
            WHERE event_id = ? AND id IN ({$placeholders})
            UNION
            SELECT child.id, child.parent_registration_id, child.event_id
            FROM {$table} AS child
            INNER JOIN registration_tree AS parent ON child.parent_registration_id = parent.id
        )
        SELECT id, parent_registration_id, event_id FROM registration_tree";

        $treeIds = [];

        foreach ($connection->select($sql, [$eventId, ...$roots]) as $row) {
            $row = (array) $row;

            if ((string) $row['event_id'] !== $eventId) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
            }

            $treeIds[] = (string) $row['id'];
        }

        if ($treeIds === []) {
            return [];
        }

        $rows = $class::query()
            ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
            ->whereIn('id', $treeIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'parent_registration_id', 'event_id']);

        $parents = [];

        foreach ($rows as $row) {
            if ((string) $row->getAttribute('event_id') !== $eventId) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
            }

            $id = (string) $row->getKey();
            $parent = $row->getAttribute('parent_registration_id');
            $parents[$id] = $parent === null ? null : (string) $parent;
        }

        foreach ($parents as $parent) {
            if ($parent === null || array_key_exists($parent, $parents)) {
                continue;
            }

            $parentRow = $class::query()
                ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
                ->whereKey($parent)
                ->first(['id', 'event_id']);

            if (! $parentRow instanceof Model || (string) $parentRow->getAttribute('event_id') !== $eventId) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
            }
        }

        return $this->orderTree($parents);
    }

    /**
     * @param  array<string, ?string>  $parents
     * @return list<string>
     */
    private function orderTree(array $parents): array
    {
        $remaining = array_fill_keys(array_keys($parents), 0);

        foreach ($parents as $parent) {
            if ($parent === null || ! array_key_exists($parent, $remaining)) {
                continue;
            }

            $remaining[$parent]++;
        }

        /** @var SplMinHeap<string> $ready */
        $ready = new SplMinHeap;

        foreach ($remaining as $id => $count) {
            if ($count === 0) {
                $ready->insert($id);
            }
        }

        $ordered = [];

        while (! $ready->isEmpty()) {
            $id = $ready->extract();
            $ordered[] = $id;
            $parent = $parents[$id];

            if ($parent !== null && array_key_exists($parent, $remaining) && --$remaining[$parent] === 0) {
                $ready->insert($parent);
            }
        }

        if (count($ordered) !== count($parents)) {
            throw new LogicException('A registration parent cycle prevents safe recursive deletion.');
        }

        return $ordered;
    }
}
