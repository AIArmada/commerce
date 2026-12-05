<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class ManageSeatMapAttachment
{
    public function attach(Model $host, string $mapId): void
    {
        $this->mutate($host, $mapId, true);
    }

    public function detach(Model $host, string $mapId): void
    {
        $this->mutate($host, $mapId, false);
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

            app(SeatMapReservationGuard::class)->assertUnused($map, includeHistory: $attach);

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
