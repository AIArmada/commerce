<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Traits;

use AIArmada\Engagement\Features\Counters\Api\ReadsEngagementCounters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use InvalidArgumentException;

/**
 * Internal subject-side implementation shared by the public Has* traits.
 *
 * @mixin Model
 */
trait ReceivesEngagement
{
    /**
     * @template TRelated of Model
     *
     * @param  class-string<TRelated>  $related
     * @return MorphMany<TRelated, $this>
     */
    protected function engagementRelation(string $related, string $morphName): MorphMany
    {
        return $this->morphMany($related, $morphName);
    }

    /**
     * @template TSubject of Model
     *
     * @param  Builder<TSubject>  $query
     * @return Builder<TSubject>
     */
    protected function activeEngagementScope(Builder $query, string $relation): Builder
    {
        return $query->whereHas($relation, function (Builder $related): void {
            $related->where('status', 'active');
        });
    }

    protected function engagementCount(string $counterType, ?string $counterKey = null): int
    {
        if (! $this instanceof Model) {
            throw new InvalidArgumentException('Engagement subjects must be Eloquent models.');
        }

        return app(ReadsEngagementCounters::class)->count(
            $this->getMorphClass(),
            (string) $this->getKey(),
            $counterType,
            $counterKey,
        );
    }
}
