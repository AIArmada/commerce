<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Queries;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Contracts\Reactable;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Data\BookmarkCollectionData;
use AIArmada\Engagement\Data\BookmarkData;
use AIArmada\Engagement\Data\FollowData;
use AIArmada\Engagement\Data\ReactionData;
use AIArmada\Engagement\Data\ResponseData;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Enums\ResponseStatus;
use AIArmada\Engagement\Features\Interactions\Actions\CreateBookmarkCollectionAction;
use AIArmada\Engagement\Features\Interactions\Actions\ManageInteractionsAction;
use AIArmada\Engagement\Features\Interactions\Actions\UpdateBookmarkCollectionAction;
use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Support\EngagementIdentityResolver;

final readonly class EloquentInteractionsApi implements InteractionsApi
{
    public function __construct(
        private ManageInteractionsAction $interactions,
        private CreateBookmarkCollectionAction $createBookmarkCollection,
        private UpdateBookmarkCollectionAction $updateBookmarkCollection,
        private InteractionDataMapper $mapper,
    ) {}

    public function bookmarkModelClass(): string
    {
        return Bookmark::class;
    }

    public function bookmarkCollectionModelClass(): string
    {
        return BookmarkCollection::class;
    }

    public function followModelClass(): string
    {
        return Follow::class;
    }

    public function reactionModelClass(): string
    {
        return Reaction::class;
    }

    public function responseModelClass(): string
    {
        return Response::class;
    }

    public function followByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, array $options = []): FollowData
    {
        return $this->mapper->fromFollow($this->interactions->follow(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Followable::class),
            $options,
        ));
    }

    public function unfollowByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId): bool
    {
        return $this->interactions->unfollow(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Followable::class),
        ) !== null;
    }

    public function bookmarkByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, array $options = []): BookmarkData
    {
        return $this->mapper->fromBookmark($this->interactions->bookmark(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Bookmarkable::class),
            $options,
        ));
    }

    public function removeBookmarkByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId): bool
    {
        return $this->interactions->removeBookmark(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Bookmarkable::class),
        ) !== null;
    }

    public function respondByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, string $responseType, array $options = []): ResponseData
    {
        return $this->mapper->fromResponse($this->interactions->respond(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Respondable::class),
            $responseType,
            $options,
        ));
    }

    public function reactByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, string $reactionType, array $options = []): ReactionData
    {
        return $this->mapper->fromReaction($this->interactions->react(
            EngagementIdentityResolver::actor($actorType, $actorId),
            EngagementIdentityResolver::subject($subjectType, $subjectId, Reactable::class),
            $reactionType,
            $options,
        ));
    }

    public function muteFollowById(string $followId): FollowData
    {
        $follow = $this->follow($followId);

        return $this->mapper->fromFollow($this->interactions->muteFollow(
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('follower'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('followable'), Followable::class),
        ));
    }

    public function unmuteFollowById(string $followId): FollowData
    {
        $follow = $this->follow($followId);

        return $this->mapper->fromFollow($this->interactions->unmuteFollow(
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('follower'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('followable'), Followable::class),
        ));
    }

    public function unfollowById(string $followId): bool
    {
        $follow = $this->follow($followId);

        return $this->interactions->unfollow(
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('follower'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($follow->getRelationValue('followable'), Followable::class),
        ) !== null;
    }

    public function removeBookmarkById(string $bookmarkId): bool
    {
        $bookmark = $this->bookmark($bookmarkId);

        return $this->interactions->removeBookmark(
            EngagementIdentityResolver::requireRelation($bookmark->getRelationValue('bookmarker'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($bookmark->getRelationValue('bookmarkable'), Bookmarkable::class),
        ) !== null;
    }

    public function restoreBookmarkById(string $bookmarkId): BookmarkData
    {
        $bookmark = $this->bookmark($bookmarkId);

        return $this->mapper->fromBookmark($this->interactions->bookmark(
            EngagementIdentityResolver::requireRelation($bookmark->getRelationValue('bookmarker'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($bookmark->getRelationValue('bookmarkable'), Bookmarkable::class),
            [
                'notes' => $bookmark->notes,
                'source' => $bookmark->source,
                'metadata' => $bookmark->metadata,
            ],
        ));
    }

    public function removeReactionById(string $reactionId): void
    {
        $reaction = $this->reaction($reactionId);

        $this->interactions->removeReaction(
            EngagementIdentityResolver::requireRelation($reaction->getRelationValue('reactor'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($reaction->getRelationValue('reactable'), Reactable::class),
            (string) $reaction->reaction_type,
        );
    }

    public function restoreReactionById(string $reactionId): ReactionData
    {
        $reaction = $this->reaction($reactionId);

        return $this->mapper->fromReaction($this->interactions->react(
            EngagementIdentityResolver::requireRelation($reaction->getRelationValue('reactor'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($reaction->getRelationValue('reactable'), Reactable::class),
            (string) $reaction->reaction_type,
            [
                'source' => $reaction->source,
                'metadata' => $reaction->metadata,
            ],
        ));
    }

    public function cancelResponseById(string $responseId): bool
    {
        $response = $this->response($responseId);

        return $this->interactions->cancelResponse(
            EngagementIdentityResolver::requireRelation($response->getRelationValue('responder'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($response->getRelationValue('respondable'), Respondable::class),
        ) !== null;
    }

    public function restoreResponseById(string $responseId): ResponseData
    {
        $response = $this->response($responseId);

        return $this->mapper->fromResponse($this->interactions->respond(
            EngagementIdentityResolver::requireRelation($response->getRelationValue('responder'), CanInteract::class),
            EngagementIdentityResolver::requireRelation($response->getRelationValue('respondable'), Respondable::class),
            (string) $response->response_type,
            [
                'visibility' => $response->visibility,
                'source' => $response->source,
                'metadata' => $response->metadata,
            ],
        ));
    }

    public function createBookmarkCollection(array $attributes): BookmarkCollectionData
    {
        return $this->mapper->fromBookmarkCollection($this->createBookmarkCollection->execute($attributes));
    }

    public function updateBookmarkCollection(string $collectionId, array $attributes): BookmarkCollectionData
    {
        return $this->mapper->fromBookmarkCollection($this->updateBookmarkCollection->execute($this->bookmarkCollection($collectionId), $attributes));
    }

    public function bookmarkBookmarkerTypeOptions(): array
    {
        return Bookmark::query()->forOwner()
            ->select('bookmarker_type')
            ->distinct()
            ->orderBy('bookmarker_type')
            ->pluck('bookmarker_type', 'bookmarker_type')
            ->all();
    }

    public function bookmarkBookmarkableTypeOptions(): array
    {
        return Bookmark::query()->forOwner()
            ->select('bookmarkable_type')
            ->distinct()
            ->orderBy('bookmarkable_type')
            ->pluck('bookmarkable_type', 'bookmarkable_type')
            ->all();
    }

    public function followFollowerTypeOptions(): array
    {
        return Follow::query()->forOwner()
            ->select('follower_type')
            ->distinct()
            ->orderBy('follower_type')
            ->pluck('follower_type', 'follower_type')
            ->all();
    }

    public function followFollowableTypeOptions(): array
    {
        return Follow::query()->forOwner()
            ->select('followable_type')
            ->distinct()
            ->orderBy('followable_type')
            ->pluck('followable_type', 'followable_type')
            ->all();
    }

    public function activeFollowCount(): int
    {
        return Follow::query()->forOwner()->where('status', FollowStatus::Active)->count();
    }

    public function activeBookmarkCount(): int
    {
        return Bookmark::query()->forOwner()->where('status', BookmarkStatus::Active)->count();
    }

    public function activeResponseCount(): int
    {
        return Response::query()->forOwner()->where('status', ResponseStatus::Active)->count();
    }

    private function bookmark(string $bookmarkId): Bookmark
    {
        return Bookmark::query()->findOrFail($bookmarkId);
    }

    private function bookmarkCollection(string $collectionId): BookmarkCollection
    {
        return BookmarkCollection::query()->findOrFail($collectionId);
    }

    private function follow(string $followId): Follow
    {
        return Follow::query()->findOrFail($followId);
    }

    private function reaction(string $reactionId): Reaction
    {
        return Reaction::query()->findOrFail($reactionId);
    }

    private function response(string $responseId): Response
    {
        return Response::query()->findOrFail($responseId);
    }
}
