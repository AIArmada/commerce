<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Segmentation\Queries;

use AIArmada\Customers\Data\SegmentData;
use AIArmada\Customers\Features\Segmentation\Models\Segment;

final readonly class SegmentDataMapper
{
    public function fromSegment(Segment $segment): SegmentData
    {
        return new SegmentData(
            id: $segment->id,
            name: $segment->name,
            slug: $segment->slug,
            type: $segment->type->value,
            description: $segment->description,
            is_automatic: $segment->is_automatic,
            priority: $segment->priority,
        );
    }
}
