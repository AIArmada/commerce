<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Models\EventSeries;
use AIArmada\Events\Features\Catalog\Models\EventSeriesItem;
use AIArmada\Events\Features\Catalog\Models\EventSeriesRule;
use RuntimeException;

final readonly class DeleteSeriesDependents
{
    public function handle(EventSeries $series): void
    {
        $connection = $series->getConnection();

        if ((new EventSeriesItem)->getConnection() !== $connection || (new EventSeriesRule)->getConnection() !== $connection) {
            throw new RuntimeException('Event series deletion requires a shared database connection.');
        }

        if ($connection->transactionLevel() < 1) {
            throw new RuntimeException('Event series deletion requires an active transaction.');
        }

        $connection->transaction(function () use ($series): void {
            $series->newQuery()->whereKey($series->getKey())->lockForUpdate()->firstOrFail();
            EventSeriesItem::query()
                ->where('event_series_id', $series->getKey())
                ->chunkById(200, function (iterable $items): void {
                    foreach ($items as $item) {
                        if (! $item->delete()) {
                            throw new RuntimeException('Event series item deletion was vetoed.');
                        }
                    }
                });

            EventSeriesRule::query()
                ->where('event_series_id', $series->getKey())
                ->chunkById(200, function (iterable $rules): void {
                    foreach ($rules as $rule) {
                        if (! $rule->delete()) {
                            throw new RuntimeException('Event series rule deletion was vetoed.');
                        }
                    }
                });
        });
    }
}
