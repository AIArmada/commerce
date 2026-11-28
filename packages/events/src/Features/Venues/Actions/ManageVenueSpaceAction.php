<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class ManageVenueSpaceAction
{
    /** @param array<string, mixed> $data */
    public function save(?string $spaceId, array $data, mixed $actor): VenueSpace
    {
        return DB::transaction(function () use ($spaceId, $data, $actor): VenueSpace {
            $space = $this->resolve($spaceId);
            $this->authorize($actor, $spaceId === null ? 'create' : 'update', $spaceId === null ? $space::class : $space);
            $space->fill(Arr::only($data, $space->getFillable()));

            if ($space->capacity !== null && $space->capacity < 1) {
                throw ValidationException::withMessages(['capacity' => 'Capacity must be at least one.']);
            }

            $space->save();

            return $space;
        });
    }

    public function delete(string $spaceId, mixed $actor): bool
    {
        return DB::transaction(function () use ($spaceId, $actor): bool {
            $space = $this->resolve($spaceId);
            $this->authorize($actor, 'delete', $space);
            $this->assertDeletable($space);

            return (bool) $space->delete();
        });
    }

    /** @param list<string> $spaceIds */
    public function deleteMany(array $spaceIds, mixed $actor): int
    {
        $spaceIds = array_values(array_unique(array_map(static fn (mixed $id): string => (string) $id, $spaceIds)));

        if ($spaceIds === []) {
            return 0;
        }

        return DB::transaction(function () use ($spaceIds, $actor): int {
            $class = ModelResolver::venueSpaceClass();

            /** @var Collection<int, VenueSpace> $spaces */
            $spaces = $class::query()->whereKey($spaceIds)->orderBy('id')->lockForUpdate()->get();

            if ($spaces->count() !== count($spaceIds)) {
                throw (new ModelNotFoundException)->setModel($class, $spaceIds);
            }

            foreach ($spaces as $space) {
                $this->authorize($actor, 'delete', $space);
                $this->assertDeletable($space);
            }

            $deleted = 0;

            foreach ($spaces as $space) {
                $deleted += $space->delete() ? 1 : 0;
            }

            return $deleted;
        });
    }

    private function assertDeletable(VenueSpace $space): void
    {
        if ($space->eventLocations()->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)->exists()) {
            throw ValidationException::withMessages(['venue_space_id' => 'Remove event location assignments before deleting this space.']);
        }
    }

    private function resolve(?string $spaceId): VenueSpace
    {
        $class = ModelResolver::venueSpaceClass();

        if ($spaceId !== null && ! Str::isUuid($spaceId)) {
            throw ValidationException::withMessages(['venue_space_id' => 'A valid venue space ID is required.']);
        }

        $space = $spaceId === null ? new $class : $class::query()->whereKey($spaceId)->lockForUpdate()->firstOrFail();

        if (! $space instanceof VenueSpace) {
            throw new LogicException('Configured venue space model must extend VenueSpace.');
        }

        return $space;
    }

    /** @param class-string<VenueSpace>|VenueSpace $subject */
    private function authorize(mixed $actor, string $ability, string | VenueSpace $subject): void
    {
        if (! $actor instanceof Authenticatable) {
            throw new AuthorizationException;
        }

        Gate::forUser($actor)->authorize($ability, $subject);
    }
}
