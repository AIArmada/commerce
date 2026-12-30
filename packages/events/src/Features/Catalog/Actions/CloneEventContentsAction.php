<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Contracts\EventScopeCloner;
use AIArmada\Events\Features\Catalog\Models\EventAccessPolicy;
use AIArmada\Events\Features\Catalog\Models\EventAudience;
use AIArmada\Events\Features\Catalog\Models\EventAudienceProfile;
use AIArmada\Events\Features\Catalog\Models\EventEligibilityRule;
use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Catalog\Models\EventLanguage;
use AIArmada\Events\Features\Catalog\Models\EventLink;
use AIArmada\Events\Features\Catalog\Models\EventMaterial;
use AIArmada\Events\Features\Catalog\Models\EventMedia;
use AIArmada\Events\Features\Catalog\Models\EventReference;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

final class CloneEventContentsAction
{
    /** @param iterable<EventScopeCloner> $cloners */
    public function __construct(private readonly iterable $cloners) {}

    /**
     * @return array<string, class-string<Model>>
     */
    private static function modelMap(): array
    {
        return [
            'involvements' => EventInvolvement::class,
            'materials' => EventMaterial::class,
            'links' => EventLink::class,
            'mediaRecords' => EventMedia::class,
            'languages' => EventLanguage::class,
            'audiences' => EventAudience::class,
            'audienceProfiles' => EventAudienceProfile::class,
            'eligibilityRules' => EventEligibilityRule::class,
            'timeExpressions' => EventTimeExpression::class,
            'accessPolicies' => EventAccessPolicy::class,
            'referenceRecords' => EventReference::class,
        ];
    }

    public const BLUEPRINT_RELATIONS = [
        'involvements', 'materials',
        'links', 'mediaRecords', 'languages',
        'audiences', 'audienceProfiles', 'eligibilityRules',
        'timeExpressions', 'accessPolicies',
        'referenceRecords',
    ];

    /**
     * @param  array<int, mixed>|null  $relations  Null clones the full blueprint; an explicit list clones only those relations.
     * @param  array<string, mixed>  $options
     */
    public function handle(
        string $sourceEventId,
        string $targetEventId,
        ?string $sourceOccurrenceId = null,
        ?string $targetOccurrenceId = null,
        ?string $sourceSessionId = null,
        ?string $targetSessionId = null,
        ?array $relations = null,
        array $options = [],
    ): Collection {
        $relations ??= self::BLUEPRINT_RELATIONS;

        foreach ($relations as $relation) {
            if (! is_string($relation) || ! array_key_exists($relation, self::modelMap())) {
                throw new InvalidArgumentException(sprintf('Unknown cloneable event relation [%s].', is_scalar($relation) ? (string) $relation : get_debug_type($relation)));
            }
        }

        EventWriteGuard::findOrFail($sourceEventId);
        EventWriteGuard::findOrFail($targetEventId);

        return DB::transaction(function () use (
            $relations,
            $sourceEventId,
            $sourceOccurrenceId,
            $sourceSessionId,
            $targetEventId,
            $targetOccurrenceId,
            $targetSessionId,
            $options,
        ): Collection {
            if (($sourceOccurrenceId === null) !== ($targetOccurrenceId === null)
                || ($sourceSessionId === null) !== ($targetSessionId === null)) {
                throw new InvalidArgumentException('Source and target clone scopes must have the same type.');
            }

            if ($sourceEventId === $targetEventId && $sourceOccurrenceId === $targetOccurrenceId && $sourceSessionId === $targetSessionId) {
                throw new InvalidArgumentException('Cannot clone contents into the source scope.');
            }

            $this->validateScope($sourceEventId, $sourceOccurrenceId, $sourceSessionId);
            $this->validateScope($targetEventId, $targetOccurrenceId, $targetSessionId);

            $cloned = new Collection;
            $publicOnly = $options['public_only'] ?? false;

            foreach ($relations as $relation) {
                $modelClass = self::modelMap()[$relation];

                $query = $modelClass::query()->where('event_id', $sourceEventId);

                if ($publicOnly && (new $modelClass)->isFillable('visibility')) {
                    $query->where('visibility', 'public');
                }

                if ($publicOnly && $relation === 'involvements') {
                    $query->where('status', 'active');
                }

                if ($sourceSessionId !== null) {
                    $query->where('event_session_id', $sourceSessionId);
                } elseif ($sourceOccurrenceId !== null) {
                    $query->where('event_occurrence_id', $sourceOccurrenceId)
                        ->whereNull('event_session_id');
                } else {
                    $query->whereNull('event_occurrence_id')
                        ->whereNull('event_session_id');
                }

                $query->chunkById(200, function ($children) use (
                    $cloned,
                    $publicOnly,
                    $targetEventId,
                    $targetOccurrenceId,
                    $targetSessionId,
                ): void {
                    foreach ($children as $child) {
                        $replica = $child->replicate($publicOnly
                            ? ['id', 'created_at', 'updated_at', 'metadata', 'notes', 'replaced_by_involvement_id', 'replacement_reason', 'resolver_context']
                            : ['id', 'created_at', 'updated_at']);
                        $replica->setAttribute('event_id', $targetEventId);

                        if ($targetOccurrenceId !== null) {
                            $replica->setAttribute('event_occurrence_id', $targetOccurrenceId);
                        }

                        if ($targetSessionId !== null) {
                            $replica->setAttribute('event_session_id', $targetSessionId);
                        }

                        $replica->save();

                        $cloned->push($replica);
                    }
                });
            }

            $scopeType = $sourceSessionId !== null ? 'session' : ($sourceOccurrenceId !== null ? 'occurrence' : 'event');
            $sourceScopeId = $sourceSessionId ?? $sourceOccurrenceId ?? $sourceEventId;
            $targetScopeId = $targetSessionId ?? $targetOccurrenceId ?? $targetEventId;

            foreach ($this->cloners as $cloner) {
                $cloner->cloneForScope($scopeType, $sourceScopeId, $scopeType, $targetScopeId, [
                    ...$options,
                    'target_event_id' => $targetEventId,
                    'target_occurrence_id' => $targetOccurrenceId,
                ]);
            }

            if ($publicOnly) {
                return $cloned;
            }

            $this->cloneSpatieMedia(
                sourceEventId: $sourceEventId,
                targetEventId: $targetEventId,
                sourceOccurrenceId: $sourceOccurrenceId,
                targetOccurrenceId: $targetOccurrenceId,
                sourceSessionId: $sourceSessionId,
                targetSessionId: $targetSessionId,
            );

            return $cloned;
        });
    }

    private function validateScope(string $eventId, ?string $occurrenceId, ?string $sessionId): void
    {
        if ($occurrenceId !== null) {
            ModelResolver::occurrenceClass()::query()->where('event_id', $eventId)->findOrFail($occurrenceId);
        }

        if ($sessionId !== null) {
            ModelResolver::sessionClass()::query()
                ->where('event_id', $eventId)
                ->where('event_occurrence_id', $occurrenceId)
                ->findOrFail($sessionId);
        }
    }

    private function cloneSpatieMedia(
        string $sourceEventId,
        string $targetEventId,
        ?string $sourceOccurrenceId,
        ?string $targetOccurrenceId,
        ?string $sourceSessionId,
        ?string $targetSessionId,
    ): void {
        if ($sourceSessionId !== null && $targetSessionId !== null) {
            $source = ModelResolver::sessionClass()::query()
                ->where('event_id', $sourceEventId)
                ->findOrFail($sourceSessionId);
            $target = ModelResolver::sessionClass()::query()
                ->where('event_id', $targetEventId)
                ->findOrFail($targetSessionId);
        } elseif ($sourceOccurrenceId !== null && $targetOccurrenceId !== null) {
            $source = ModelResolver::occurrenceClass()::query()
                ->where('event_id', $sourceEventId)
                ->findOrFail($sourceOccurrenceId);
            $target = ModelResolver::occurrenceClass()::query()
                ->where('event_id', $targetEventId)
                ->findOrFail($targetOccurrenceId);
        } else {
            $source = ModelResolver::eventClass()::query()->findOrFail($sourceEventId);
            $target = ModelResolver::eventClass()::query()->findOrFail($targetEventId);
        }

        if (! $source instanceof HasMedia || ! $target instanceof HasMedia) {
            return;
        }

        $mediaRecords = $source->media()->get();

        if ($mediaRecords->isEmpty()) {
            return;
        }

        // Storage is not transactional. Never copy files for a clone that
        // might still be rolled back by an enclosing database transaction.
        DB::afterCommit(static function () use ($mediaRecords, $target): void {
            foreach ($mediaRecords as $media) {
                if (! $media instanceof Media) {
                    continue;
                }

                try {
                    $media->copy($target, $media->collection_name, $media->disk);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }
}
