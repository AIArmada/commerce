<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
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

            $attributes = $this->normalize(Arr::only($data, $space->getFillable()));
            if ($spaceId === null) {
                $attributes['status'] ??= 'active';
                $attributes['visibility'] ??= 'public';
            }

            $venueId = array_key_exists('venue_id', $attributes) ? $attributes['venue_id'] : $space->venue_id;
            $venueClass = ModelResolver::venueClass();

            if (array_key_exists('venue_id', $attributes) && ! array_key_exists('slug', $attributes) && $spaceId !== null) {
                $attributes['slug'] = $space->slug;
            }

            Validator::make($attributes, [
                'venue_id' => ['sometimes', 'nullable', 'uuid', Rule::exists((new $venueClass)->getTable(), 'id')],
                'name' => [$spaceId === null ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
                'slug' => [$spaceId === null ? 'required' : 'sometimes', 'required', 'string', 'max:255', $this->slugRule($space, $venueId, $spaceId === null)],
                'code' => ['sometimes', 'nullable', 'string', 'max:255'],
                'space_type' => ['sometimes', 'nullable', 'string', 'max:255'],
                'level' => ['sometimes', 'nullable', 'string', 'max:255'],
                'unit_no' => ['sometimes', 'nullable', 'string', 'max:255'],
                'block' => ['sometimes', 'nullable', 'string', 'max:255'],
                'wing' => ['sometimes', 'nullable', 'string', 'max:255'],
                'capacity' => ['sometimes', 'nullable', 'integer', 'min:1'],
                'status' => [$spaceId === null ? 'required' : 'sometimes', 'string', Rule::in(['active', 'inactive'])],
                'visibility' => [$spaceId === null ? 'required' : 'sometimes', 'string', Rule::in(['public', 'unlisted', 'private'])],
                'metadata' => ['sometimes', 'nullable', 'array'],
            ])->validate();

            $space->fill($attributes);
            if (! $space->save()) {
                throw new LogicException('Venue space save was rejected.');
            }

            return $space;
        });
    }

    public function delete(string $spaceId, mixed $actor): bool
    {
        return DB::transaction(function () use ($spaceId, $actor): bool {
            $space = $this->resolve($spaceId);
            $this->authorize($actor, 'delete', $space);

            return (bool) $space->delete();
        });
    }

    /** @param list<string> $spaceIds */
    public function deleteMany(array $spaceIds, mixed $actor): int
    {
        Validator::make(['venue_space_ids' => $spaceIds], [
            'venue_space_ids.*' => ['required', 'uuid'],
        ])->validate();

        $spaceIds = array_values(array_unique($spaceIds));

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
            }

            foreach ($spaces as $space) {
                if (! $space->delete()) {
                    throw ValidationException::withMessages(['venue_space_id' => 'A selected venue space could not be deleted.']);
                }
            }

            return $spaces->count();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        foreach (['venue_id', 'name', 'slug', 'code', 'space_type', 'level', 'unit_no', 'block', 'wing', 'status', 'visibility'] as $field) {
            if (isset($attributes[$field]) && is_string($attributes[$field])) {
                $value = mb_trim($attributes[$field]);
                $attributes[$field] = $value === '' ? null : $value;
            }
        }

        if (isset($attributes['capacity']) && $attributes['capacity'] === '') {
            $attributes['capacity'] = null;
        }

        return $attributes;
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

    private function slugRule(VenueSpace $space, mixed $venueId, bool $creating): Unique
    {
        $rule = Rule::unique($space->getTable(), 'slug');

        if (! $creating) {
            $rule->ignore((string) $space->getKey());
        }

        if ($venueId === null || $venueId === '') {
            return $rule->whereNull('venue_id');
        }

        return is_string($venueId) && Str::isUuid($venueId) ? $rule->where('venue_id', $venueId) : $rule;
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
