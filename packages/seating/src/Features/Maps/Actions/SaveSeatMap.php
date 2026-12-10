<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final readonly class SaveSeatMap
{
    public function __construct(
        private SeatMapReservationGuard $reservationGuard,
    ) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data, ?SeatMap $record = null, ?Model $host = null): SeatMap
    {
        $attributes = Validator::make(Arr::only($data, ['name', 'slug', 'version', 'status', 'layout_metadata']), [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'status' => ['required', 'in:active,inactive,archived'],
            'layout_metadata' => ['nullable', 'array'],
        ])->validate();

        $connection = (new SeatMap)->getConnection();

        if ($host !== null && (! $host->exists || $host->getConnection() !== $connection)) {
            throw new AuthorizationException('The seat map and its persisted host must share a database connection.');
        }

        return $connection->transaction(function () use ($attributes, $record, $host): SeatMap {
            if ($host !== null) {
                if (! OwnerUiScope::canMutateHost($host)) {
                    throw new AuthorizationException('The seat-map host is not writable in the current owner scope.');
                }

                $host = $host->newQuery()->whereKey($host->getKey())->lockForUpdate()->firstOrFail();

                if (! OwnerUiScope::canMutateHost($host)) {
                    throw new AuthorizationException('The seat-map host is not writable in the current owner scope.');
                }
            }

            if ($record === null) {
                OwnerUiScope::resolveOwner(SeatMap::class);
                $map = new SeatMap;

                if ($host !== null) {
                    $map->seatable()->associate($host);
                }
            } else {
                /** @var SeatMap $map */
                $map = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->whereKey($record->getKey())->lockForUpdate()->firstOrFail();

                if ($host !== null && ($map->seatable_type !== $host->getMorphClass() || (string) $map->seatable_id !== (string) $host->getKey())) {
                    throw new AuthorizationException('The seat map does not belong to this host.');
                }
            }

            $map->fill($attributes);
            if ($map->exists && $map->isDirty(['layout_metadata', 'version', 'status'])) {
                $this->reservationGuard->handle($map, includeHistory: false);
            }

            if (! $map->save()) {
                throw new RuntimeException('Seat-map persistence was cancelled.');
            }

            return $map;
        });
    }
}
