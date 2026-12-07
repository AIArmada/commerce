<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class ManageEventTermAction
{
    /** @param array<string, mixed> $data */
    public function save(string $taxonomyId, ?string $termId, array $data, mixed $actor): EventTerm
    {
        if (! Str::isUuid($taxonomyId) || ($termId !== null && ! Str::isUuid($termId))) {
            throw ValidationException::withMessages(['event_term_id' => 'A valid taxonomy and term ID are required.']);
        }

        return DB::transaction(function () use ($taxonomyId, $termId, $data, $actor): EventTerm {
            $taxonomy = EventTaxonomy::query()->whereKey($taxonomyId)->lockForUpdate()->firstOrFail();
            $term = $termId === null
                ? new EventTerm(['event_taxonomy_id' => $taxonomyId])
                : EventTerm::query()->where('event_taxonomy_id', $taxonomyId)->whereKey($termId)->lockForUpdate()->firstOrFail();

            $this->authorize($actor, $termId === null ? 'create' : 'update', $termId === null ? EventTerm::class : $term);

            $attributes = Arr::only($data, ['code', 'name', 'description', 'sort_order', 'is_active', 'metadata']);

            Validator::make($attributes, [
                'code' => [
                    $termId === null ? 'required' : 'sometimes',
                    'required',
                    'string',
                    'max:100',
                    Rule::unique($term->getTable(), 'code')->where('event_taxonomy_id', $taxonomyId)->ignore($termId),
                ],
                'name' => [$termId === null ? 'required' : 'sometimes', 'required', 'string', 'max:255'],
                'description' => ['sometimes', 'nullable', 'string'],
                'sort_order' => ['sometimes', 'integer', 'min:0'],
                'is_active' => ['sometimes', 'boolean'],
                'metadata' => ['sometimes', 'nullable', 'array'],
            ])->validate();

            if (isset($attributes['metadata']) && is_array($attributes['metadata'])) {
                $attributes['metadata'] = array_replace_recursive($term->metadata ?? [], $attributes['metadata']);
            }

            $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $term->parent_id;
            $this->validateParent($taxonomy, $termId, $parentId);

            $term->fill($attributes);
            $term->parent_id = $parentId;
            $term->save();

            return $term;
        });
    }

    public function delete(string $taxonomyId, string $termId, mixed $actor): bool
    {
        if (! Str::isUuid($taxonomyId) || ! Str::isUuid($termId)) {
            throw ValidationException::withMessages(['event_term_id' => 'A valid taxonomy and term ID are required.']);
        }

        return DB::transaction(function () use ($taxonomyId, $termId, $actor): bool {
            EventTaxonomy::query()->whereKey($taxonomyId)->lockForUpdate()->firstOrFail();
            $term = EventTerm::query()->where('event_taxonomy_id', $taxonomyId)->whereKey($termId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, 'delete', $term);

            return (bool) $term->delete();
        });
    }

    /**
     * @param  list<string>  $allowedSourceTaxonomies
     * @param  list<string>  $ids
     */
    public function replaceMetadataTermIds(
        EventTerm $term,
        string $key,
        array $ids,
        array $allowedSourceTaxonomies,
        string $targetTaxonomy,
    ): void {
        if (! $term->exists || mb_trim($key) === '' || count($ids) > 100 || count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages([$key => 'Select valid taxonomy terms.']);
        }

        foreach ($ids as $id) {
            if (! Str::isUuid($id)) {
                throw ValidationException::withMessages([$key => 'Select valid taxonomy terms.']);
            }
        }

        $connection = $term->getConnection();

        if ((new EventTerm)->getConnection() !== $connection || (new EventTaxonomy)->getConnection() !== $connection) {
            throw new RuntimeException('Taxonomy term metadata writes require a shared database connection.');
        }

        $connection->transaction(function () use ($term, $key, $ids, $allowedSourceTaxonomies, $targetTaxonomy): void {
            $taxonomies = EventTaxonomy::query()
                ->where(fn ($query) => $query->whereKey($term->event_taxonomy_id)->orWhere('code', $targetTaxonomy))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $source = $taxonomies->firstWhere('id', $term->event_taxonomy_id);
            $target = $taxonomies->firstWhere('code', $targetTaxonomy);
            $current = EventTerm::query()->whereKey($term->id)->lockForUpdate()->firstOrFail();

            if ($source === null || $current->event_taxonomy_id !== $source->id
                || ($ids !== [] && (! in_array($source->code, $allowedSourceTaxonomies, true) || $target === null
                    || count(EventTerm::query()->where('event_taxonomy_id', $target->id)->whereKey($ids)->where('is_active', true)
                        ->orderBy('id')->lockForUpdate()->pluck('id')->all()) !== count($ids)))) {
                throw ValidationException::withMessages([$key => 'Select valid taxonomy terms.']);
            }

            $metadata = $current->metadata ?? [];

            if ($ids === []) {
                unset($metadata[$key]);
            } else {
                $metadata[$key] = $ids;
            }

            $current->metadata = $metadata === [] ? null : $metadata;

            if ($current->isDirty() && ! $current->save()) {
                throw new RuntimeException('Event term update was vetoed.');
            }

            $term->setRawAttributes($current->getAttributes(), true);
        });
    }

    private function validateParent(EventTaxonomy $taxonomy, ?string $termId, mixed $parentId): void
    {
        if ($parentId === null) {
            return;
        }

        if (! $taxonomy->is_hierarchical || ! is_string($parentId) || ! Str::isUuid($parentId)) {
            $this->invalidParent();
        }

        $visited = $termId === null ? [] : [$termId => true];

        while ($parentId !== null) {
            if (isset($visited[$parentId])) {
                $this->invalidParent();
            }

            $visited[$parentId] = true;
            $parent = EventTerm::query()->where('event_taxonomy_id', $taxonomy->id)->whereKey($parentId)->first(['id', 'parent_id']);

            if (! $parent instanceof EventTerm) {
                $this->invalidParent();
            }

            $parentId = $parent->parent_id;
        }
    }

    /** @param class-string<EventTerm>|EventTerm $subject */
    private function authorize(mixed $actor, string $ability, string | EventTerm $subject): void
    {
        if (! $actor instanceof Authenticatable) {
            throw new AuthorizationException;
        }

        Gate::forUser($actor)->authorize($ability, $subject);
    }

    private function invalidParent(): never
    {
        throw ValidationException::withMessages(['parent_id' => 'The parent must belong to the same hierarchical taxonomy and cannot create a cycle.']);
    }
}
