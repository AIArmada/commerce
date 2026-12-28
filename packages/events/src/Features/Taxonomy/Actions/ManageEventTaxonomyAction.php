<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\Events\Contracts\EventSearchIndexer;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class ManageEventTaxonomyAction
{
    public function __construct(private EventSearchIndexer $indexer) {}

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
            $codeChanged = $taxonomy->exists && $taxonomy->isDirty('code');

            if ($taxonomy->exists && $taxonomy->isDirty('is_hierarchical') && ! $taxonomy->is_hierarchical
                && $taxonomy->terms()->whereNotNull('parent_id')->exists()) {
                throw ValidationException::withMessages(['is_hierarchical' => 'Remove the term hierarchy before making this taxonomy flat.']);
            }

            $taxonomy->save();

            if ($codeChanged) {
                $this->propagateCode($taxonomy);
            }

            return $taxonomy;
        });
    }

    private function propagateCode(EventTaxonomy $taxonomy): void
    {
        /** @var Collection<int, EventClassification> $classifications */
        $classifications = EventClassification::query()
            ->withoutOwnerScope()
            ->where('event_taxonomy_id', $taxonomy->getKey())
            ->get(['event_id', 'event_occurrence_id', 'event_session_id']);

        if ($classifications->isEmpty()) {
            return;
        }

        EventClassification::query()
            ->withoutOwnerScope()
            ->where('event_taxonomy_id', $taxonomy->getKey())
            ->update(['taxonomy_code' => $taxonomy->code]);

        $this->reindexClassifications($classifications);
    }

    /** @param iterable<EventClassification> $classifications */
    private function reindexClassifications(iterable $classifications): void
    {
        /** @var array<string, array{occurrences: array<string, true>, sessions: array<string, true>}> $targets */
        $targets = [];

        foreach ($classifications as $classification) {
            $eventId = (string) $classification->getAttribute('event_id');
            $targets[$eventId] ??= ['occurrences' => [], 'sessions' => []];

            $occurrenceId = $classification->getAttribute('event_occurrence_id');
            if (is_string($occurrenceId) && $occurrenceId !== '') {
                $targets[$eventId]['occurrences'][$occurrenceId] = true;
            }

            $sessionId = $classification->getAttribute('event_session_id');
            if (is_string($sessionId) && $sessionId !== '') {
                $targets[$eventId]['sessions'][$sessionId] = true;
            }
        }

        $eventClass = ModelResolver::eventClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $sessionClass = ModelResolver::sessionClass();

        foreach ($targets as $eventId => $scopes) {
            $event = $eventClass::query()
                ->withoutGlobalScope(OwnerScope::class)
                ->find($eventId);

            if (! $event instanceof Model) {
                continue;
            }

            OwnerContext::withOwner($this->resolveOwner($event), function () use ($event, $occurrenceClass, $sessionClass, $scopes): void {
                $this->indexer->index($event);

                foreach (array_keys($scopes['occurrences']) as $occurrenceId) {
                    $occurrence = $occurrenceClass::query()->find($occurrenceId);

                    if ($occurrence instanceof Model) {
                        $this->indexer->index($occurrence);
                    }
                }

                foreach (array_keys($scopes['sessions']) as $sessionId) {
                    $session = $sessionClass::query()->find($sessionId);

                    if ($session instanceof Model) {
                        $this->indexer->index($session);
                    }
                }
            });
        }
    }

    private function resolveOwner(Model $event): ?Model
    {
        $ownerType = $event->getAttribute('owner_type');
        $ownerId = $event->getAttribute('owner_id');

        if ($ownerType === null && $ownerId === null) {
            return null;
        }

        if (! is_string($ownerType) || (! is_string($ownerId) && ! is_int($ownerId))) {
            throw new RuntimeException(sprintf('Event [%s] has an invalid owner tuple.', (string) $event->getKey()));
        }

        return OwnerContext::fromTypeAndIdOrFail($ownerType, $ownerId);
    }
}
