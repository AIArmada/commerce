<?php

declare(strict_types=1);

namespace AIArmada\Customers\Concerns;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

trait HasCustomerSegmentation
{
    /**
     * Get the customer's segments.
     *
     * @return BelongsToMany<Model, $this>
     */
    public function segments(): BelongsToMany
    {
        return $this->belongsToMany(
            ModelClassGuard::assertModelClass(app(SegmentationApi::class)->segmentModelClass()),
            'customer_segment_customer',
            'customer_id',
            'segment_id',
        )->withTimestamps();
    }

    /**
     * Get the customer's group memberships.
     *
     * @return BelongsToMany<Model, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(
            ModelClassGuard::assertModelClass(app(SegmentationApi::class)->customerGroupModelClass()),
            'customer_group_members',
            'customer_id',
            'group_id',
        )->withPivot(['role', 'joined_at'])->withTimestamps();
    }

    /**
     * Tag the customer for segmentation.
     *
     * @param  array<int, string>|string  $tags
     */
    public function tagForSegment(array | string $tags): static
    {
        $this->attachTags(is_string($tags) ? [$tags] : $tags, 'segments');

        return $this;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeWithSegmentTag(Builder $query, string $tag): Builder
    {
        return $query->withAnyTags([$tag], 'segments');
    }
}
