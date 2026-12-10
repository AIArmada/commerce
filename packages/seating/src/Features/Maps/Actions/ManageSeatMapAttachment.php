<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class ManageSeatMapAttachment
{
    public function __construct(
        private SeatMapReservationGuard $reservationGuard,
    ) {}

    public function attach(Model $host, string $mapId): void
    {
        $this->mutate($host, $mapId, true);
    }

    public function detach(Model $host, string $mapId): void
    {
        $this->mutate($host, $mapId, false);
    }

    public function transfer(Model $source, Model $destination, string $mapId, Authenticatable $actor): void
    {
        $connection = $source->getConnection();

        if (! $source->exists || ! $destination->exists || $destination->getConnection() !== $connection || (new SeatMap)->getConnection() !== $connection) {
            throw new AuthorizationException('A seat-map transfer requires two persisted hosts on the same connection.');
        }

        if ($source->is($destination)) {
            throw ValidationException::withMessages(['seat_map_ids' => 'The source and destination hosts must be different.']);
        }

        $connection->transaction(function () use ($source, $destination, $mapId, $actor): void {
            $hosts = [$source, $destination];
            usort($hosts, static fn (Model $left, Model $right): int => [$left->getTable(), (string) $left->getKey()] <=> [$right->getTable(), (string) $right->getKey()]);

            foreach ($hosts as $host) {
                $locked = $host->newQuery()->whereKey($host->getKey())->lockForUpdate()->firstOrFail();

                if (! OwnerUiScope::canMutateHost($locked)) {
                    throw new AuthorizationException('Both seat-map hosts must be writable in the current owner scope.');
                }

                Gate::forUser($actor)->authorize('update', $locked);
            }

            $map = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->whereKey($mapId)->lockForUpdate()->firstOrFail();

            if ($map->seatable_type === $destination->getMorphClass() && (string) $map->seatable_id === (string) $destination->getKey()) {
                return;
            }

            if ($map->seatable_type !== $source->getMorphClass() || (string) $map->seatable_id !== (string) $source->getKey()) {
                throw ValidationException::withMessages(['seat_map_ids' => 'The seat map does not belong to the specified source host.']);
            }

            $this->reservationGuard->handle($map, includeHistory: true);
            $map->seatable()->associate($destination);

            if (! $map->save()) {
                throw new RuntimeException('Seat-map transfer persistence was cancelled.');
            }
        });
    }

    private function mutate(Model $host, string $mapId, bool $attach): void
    {
        $connection = $host->getConnection();

        if ((new SeatMap)->getConnection() !== $connection || ! $host->exists) {
            throw new AuthorizationException('The seat map and its persisted host must share a database connection.');
        }

        $connection->transaction(function () use ($host, $mapId, $attach): void {
            $lockedHost = $host->newQuery()->whereKey($host->getKey())->lockForUpdate()->firstOrFail();

            if (! OwnerUiScope::canMutateHost($lockedHost)) {
                throw new AuthorizationException('The seat-map host is not writable in the current owner scope.');
            }

            $map = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->whereKey($mapId)->lockForUpdate()->first();

            if (! $map instanceof SeatMap) {
                throw ValidationException::withMessages(['seat_map_ids' => 'The selected seat map is unavailable.']);
            }

            $matches = $map->seatable_type === $lockedHost->getMorphClass()
                && (string) $map->seatable_id === (string) $lockedHost->getKey();
            $unattached = $map->seatable_type === null && $map->seatable_id === null;

            if ($attach && $matches) {
                return;
            }

            if (! $attach && $unattached) {
                return;
            }

            if (($attach && ! $unattached) || (! $attach && ! $matches)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'The selected seat map belongs to another host.']);
            }

            $this->reservationGuard->handle($map, includeHistory: $attach);

            if ($attach) {
                $map->seatable()->associate($lockedHost);
            } else {
                $map->seatable()->dissociate();
            }

            if (! $map->save()) {
                throw new RuntimeException('Seat-map attachment persistence was cancelled.');
            }
        });
    }
}
