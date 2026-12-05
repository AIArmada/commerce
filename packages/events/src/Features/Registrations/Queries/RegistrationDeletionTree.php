<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Queries;

use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use LogicException;
use SplMinHeap;

final class RegistrationDeletionTree
{
    /** @return list<string> */
    public function forEvent(string $eventId): array
    {
        $class = ModelResolver::registrationClass();

        if ((new $class)->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Registration deletion preflight requires an active transaction.');
        }

        $rows = $class::query()
            ->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)
            ->where('event_id', $eventId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'parent_registration_id']);

        $parents = [];
        $remaining = [];

        foreach ($rows as $row) {
            $id = (string) $row->getKey();
            $parent = $row->getAttribute('parent_registration_id');
            $parents[$id] = $parent === null ? null : (string) $parent;
            $remaining[$id] = 0;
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

            if (! array_key_exists($parent, $remaining)) {
                throw new LogicException('A child registration belongs to a different event than its parent.');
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

            if ($parent !== null && --$remaining[$parent] === 0) {
                $ready->insert($parent);
            }
        }

        if (count($ordered) !== count($parents)) {
            throw new LogicException('A registration parent cycle prevents safe recursive deletion.');
        }

        return $ordered;
    }
}
