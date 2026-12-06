<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Platform\EventScopeWriteLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncEventReferencesAction
{
    public function __construct(private EventScopeWriteLock $lock) {}

    /** @param list<string> $ids */
    public function handle(
        Event | EventOccurrence | EventSession $scope,
        string $referenceableType,
        array $ids,
        string $referenceType,
        string $visibility,
    ): void {
        $class = Relation::getMorphedModel($referenceableType) ?? $referenceableType;

        if (! is_a($class, Model::class, true) || count($ids) > 100 || count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('References must identify one configured model and unique bounded IDs.');
        }

        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid reference identifier.');
            }
        }

        $connection = $scope->getConnection();
        $model = new $class;

        if ($model->getConnection() !== $connection || (new EventReference)->getConnection() !== $connection) {
            throw new RuntimeException('Event references and their scope must share a database connection.');
        }

        $connection->transaction(function () use ($scope, $model, $ids, $referenceType, $visibility): void {
            $resolved = $this->lock->handle($scope);

            if (count($model->newQuery()->whereKey($ids)->orderBy($model->getQualifiedKeyName())->lockForUpdate()->pluck($model->getKeyName())->all()) !== count($ids)) {
                throw new InvalidArgumentException('One or more event references are unavailable.');
            }

            $key = [
                'event_id' => $resolved['event_id'],
                'event_occurrence_id' => $resolved['occurrence_id'],
                'event_session_id' => $resolved['session_id'],
                'referenceable_type' => $model->getMorphClass(),
                'reference_type' => $referenceType,
                'visibility' => $visibility,
            ];

            $rows = EventReference::query()->where($key)->orderBy('id')->lockForUpdate()->get();
            $retained = [];

            foreach ($ids as $position => $id) {
                $row = $rows->firstWhere('referenceable_id', $id) ?? new EventReference($key + ['referenceable_id' => $id]);
                $row->fill(['sort_order' => $position]);

                if ($row->isDirty() && ! $row->save()) {
                    throw new RuntimeException('Event reference persistence was cancelled.');
                }

                $retained[] = $row->id;
            }

            foreach ($rows as $row) {
                if (! in_array($row->id, $retained, true) && ! $row->delete()) {
                    throw new RuntimeException('Event reference deletion was cancelled.');
                }
            }
        });
    }
}
