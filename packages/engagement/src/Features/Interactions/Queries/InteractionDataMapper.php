<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Queries;

use AIArmada\Engagement\Data\BookmarkCollectionData;
use AIArmada\Engagement\Data\BookmarkData;
use AIArmada\Engagement\Data\FollowData;
use AIArmada\Engagement\Data\ReactionData;
use AIArmada\Engagement\Data\ResponseData;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use BackedEnum;

final readonly class InteractionDataMapper
{
    public function fromBookmark(Bookmark $bookmark): BookmarkData
    {
        return new BookmarkData(
            id: (string) $bookmark->id,
            bookmarker_type: (string) $bookmark->bookmarker_type,
            bookmarker_id: (string) $bookmark->bookmarker_id,
            bookmarkable_type: (string) $bookmark->bookmarkable_type,
            bookmarkable_id: (string) $bookmark->bookmarkable_id,
            status: $this->statusValue($bookmark->status),
            notes: $bookmark->notes,
            source: $bookmark->source,
            metadata: $bookmark->metadata,
        );
    }

    public function fromBookmarkCollection(BookmarkCollection $collection): BookmarkCollectionData
    {
        return new BookmarkCollectionData(
            id: (string) $collection->id,
            name: (string) $collection->name,
            slug: $collection->slug,
            description: $collection->description,
            visibility: (string) $collection->visibility,
            status: $this->statusValue($collection->status),
            sort_order: (int) $collection->sort_order,
            is_default: (bool) $collection->is_default,
            is_system: (bool) $collection->is_system,
        );
    }

    public function fromFollow(Follow $follow): FollowData
    {
        return new FollowData(
            id: (string) $follow->id,
            follower_type: (string) $follow->follower_type,
            follower_id: (string) $follow->follower_id,
            followable_type: (string) $follow->followable_type,
            followable_id: (string) $follow->followable_id,
            status: $this->statusValue($follow->status),
            notification_level: $follow->notification_level,
        );
    }

    public function fromReaction(Reaction $reaction): ReactionData
    {
        return new ReactionData(
            id: (string) $reaction->id,
            reactor_type: (string) $reaction->reactor_type,
            reactor_id: (string) $reaction->reactor_id,
            reactable_type: (string) $reaction->reactable_type,
            reactable_id: (string) $reaction->reactable_id,
            reaction_type: (string) $reaction->reaction_type,
            status: $this->statusValue($reaction->status),
            source: $reaction->source,
        );
    }

    public function fromResponse(Response $response): ResponseData
    {
        return new ResponseData(
            id: (string) $response->id,
            responder_type: (string) $response->responder_type,
            responder_id: (string) $response->responder_id,
            respondable_type: (string) $response->respondable_type,
            respondable_id: (string) $response->respondable_id,
            response_type: (string) $response->response_type,
            status: $this->statusValue($response->status),
            visibility: (string) $response->visibility,
            source: $response->source,
            metadata: $response->metadata,
        );
    }

    private function statusValue(mixed $status): string
    {
        if ($status instanceof BackedEnum) {
            return (string) $status->value;
        }

        return (string) $status;
    }
}
