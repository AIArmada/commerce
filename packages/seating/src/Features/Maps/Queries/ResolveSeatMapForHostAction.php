<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Queries;

use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Database\Eloquent\Model;
use LogicException;

final readonly class ResolveSeatMapForHostAction
{
    public function handle(Model $host, SeatingMode $mode): ?SeatMap
    {
        if (! $mode->requiresAllocation()) {
            return null;
        }

        return SeatMap::forHost($host)->active()->orderBy('created_at')->orderBy('id')->first();
    }

    public function lockUnchangedAttachment(SeatMap $map): SeatMap
    {
        if ($map->getConnection()->transactionLevel() === 0) {
            throw new LogicException('Seat-map attachment verification requires an active transaction.');
        }

        return $map->newQuery()
            ->whereKey($map->getKey())
            ->where('seatable_type', $map->seatable_type)
            ->where('seatable_id', $map->seatable_id)
            ->active()
            ->lockForUpdate()
            ->firstOrFail();
    }
}
