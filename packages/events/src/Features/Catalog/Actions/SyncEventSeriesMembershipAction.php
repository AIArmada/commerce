<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesItem;
use AIArmada\Events\Platform\EventScopeWriteLock;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncEventSeriesMembershipAction
{
    public function __construct(private EventScopeWriteLock $lock) {}

    /** @param list<string> $ids */
    public function handle(Event $event, array $ids): void
    {
        if (count($ids) > 100 || count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Series membership requires unique bounded IDs.');
        }

        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid event series ID.');
            }
        }

        $connection = $event->getConnection();

        if ((new EventSeries)->getConnection() !== $connection || (new EventSeriesItem)->getConnection() !== $connection) {
            throw new RuntimeException('Series membership requires a shared database connection.');
        }

        $connection->transaction(function () use ($event, $ids): void {
            $scope = $this->lock->handle($event);
            $key = [
                'event_id' => $scope['event_id'],
                'event_occurrence_id' => null,
                'event_session_id' => null,
                'seriesable_type' => $event::class,
                'seriesable_id' => $scope['event_id'],
            ];
            $rows = EventSeriesItem::query()->where($key)->orderBy('id')->lockForUpdate()->get();
            $seriesIds = array_values(array_unique([...$ids, ...$rows->pluck('event_series_id')->all()]));
            sort($seriesIds, SORT_STRING);

            if (EventSeries::ownerScopeConfig()->enabled) {
                foreach ($seriesIds as $id) {
                    OwnerWriteGuard::findOrFailForOwner(EventSeries::class, $id, lockForUpdate: true);
                }
            } elseif (count(EventSeries::query()->whereKey($seriesIds)->orderBy('id')->lockForUpdate()->pluck('id')->all()) !== count($seriesIds)) {
                throw new InvalidArgumentException('One or more event series are unavailable.');
            }

            $retained = [];

            foreach ($ids as $position => $id) {
                $row = $rows->firstWhere('event_series_id', $id) ?? new EventSeriesItem($key + ['event_series_id' => $id]);
                $row->fill(['sort_order' => $position]);

                if ($row->isDirty() && ! $row->save()) {
                    throw new RuntimeException('Event series membership persistence was cancelled.');
                }

                $retained[] = $row->id;
            }

            foreach ($rows as $row) {
                if (! in_array($row->id, $retained, true) && ! $row->delete()) {
                    throw new RuntimeException('Event series membership deletion was cancelled.');
                }
            }
        });
    }
}
