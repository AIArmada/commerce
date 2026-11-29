<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final readonly class ManageEventTaxonomyAction
{
    /** @param array<string, mixed> $data */
    public function save(?string $taxonomyId, array $data, mixed $actor): EventTaxonomy
    {
        if ($taxonomyId !== null && ! Str::isUuid($taxonomyId)) {
            throw ValidationException::withMessages(['taxonomy_id' => 'A valid taxonomy ID is required.']);
        }

        return DB::transaction(function () use ($taxonomyId, $data, $actor): EventTaxonomy {
            $taxonomy = $taxonomyId === null
                ? new EventTaxonomy
                : EventTaxonomy::query()->whereKey($taxonomyId)->lockForUpdate()->firstOrFail();

            if (! $actor instanceof Authenticatable) {
                throw new AuthorizationException;
            }

            $subject = $taxonomyId === null ? EventTaxonomy::class : $taxonomy;

            Gate::forUser($actor)->authorize($taxonomyId === null ? 'create' : 'update', $subject);

            $attributes = Arr::only($data, ['code', 'name', 'description', 'is_hierarchical', 'is_active', 'metadata']);

            Validator::make($attributes, [
                'code' => [
                    $taxonomyId === null ? 'required' : 'sometimes',
                    'required',
                    'string',
                    'max:100',
                    Rule::unique($taxonomy->getTable(), 'code')->ignore($taxonomyId),
                ],
                'name' => [$taxonomyId === null ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
                'description' => ['sometimes', 'nullable', 'string'],
                'is_hierarchical' => ['sometimes', 'boolean'],
                'is_active' => ['sometimes', 'boolean'],
                'metadata' => ['sometimes', 'nullable', 'array'],
            ])->validate();

            $taxonomy->fill($attributes);

            if ($taxonomy->exists && $taxonomy->isDirty('is_hierarchical') && ! $taxonomy->is_hierarchical
                && $taxonomy->terms()->whereNotNull('parent_id')->exists()) {
                throw ValidationException::withMessages(['is_hierarchical' => 'Remove the term hierarchy before making this taxonomy flat.']);
            }

            $taxonomy->save();

            return $taxonomy;
        });
    }
}
