<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Contracts\Reactable;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Contracts\Shareable;
use AIArmada\Engagement\Features\Interactions\Api\WritesInteractionRecords;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Data\CreatedInteractionData;
use AIArmada\Engagement\Features\Interactions\Data\InteractionRemovalResult;
use AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Features\Interactions\Models\Share;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ManageInteractionsAction implements WritesInteractionRecords
{
    public function __construct(
        private ManageFollowsAction $manageFollows,
        private ManageBookmarksAction $manageBookmarks,
        private ManageResponsesAction $manageResponses,
        private ManageReactionsAction $manageReactions,
        private CreateShareAction $createShare,
        private ManageBookmarkCollectionItemsAction $manageBookmarkCollectionItems,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return CreatedInteractionData<Follow>
     */
    public function followResult(CanInteract $actor, Followable $subject, array $options = []): CreatedInteractionData
    {
        $record = $this->follow($actor, $subject, $options);

        return new CreatedInteractionData($record, $record->wasRecentlyCreated);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return CreatedInteractionData<Bookmark>
     */
    public function bookmarkResult(CanInteract $actor, Bookmarkable $subject, array $options = []): CreatedInteractionData
    {
        $record = $this->bookmark($actor, $subject, $options);

        return new CreatedInteractionData($record, $record->wasRecentlyCreated);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return CreatedInteractionData<Response>
     */
    public function responseResult(CanInteract $actor, Respondable $subject, string $responseType, array $options = []): CreatedInteractionData
    {
        $record = $this->respond($actor, $subject, $responseType, $options);

        return new CreatedInteractionData($record, $record->wasRecentlyCreated);
    }

    public function unfollowResult(CanInteract $actor, Followable $subject): InteractionRemovalResult
    {
        return InteractionRemovalResult::fromRemoval($this->unfollow($actor, $subject));
    }

    public function removeBookmarkResult(CanInteract $actor, Bookmarkable $subject): InteractionRemovalResult
    {
        return InteractionRemovalResult::fromRemoval($this->removeBookmark($actor, $subject));
    }

    public function cancelResponseResult(CanInteract $actor, Respondable $subject, ?string $responseType = null): InteractionRemovalResult
    {
        return InteractionRemovalResult::fromRemoval($this->cancelResponse($actor, $subject, responseType: $responseType));
    }

    public function detachActor(Model & CanInteract $actor, ActorInteractionSelection $selection): void
    {
        $bookmarkIds = array_values(Bookmark::query()->forOwner()->forBookmarker($actor)
            ->whereIn('bookmarkable_type', $selection->bookmarkableTypes)
            ->lockForUpdate()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());

        $this->manageBookmarkCollectionItems->detachForBookmarks($bookmarkIds);
        $this->manageBookmarks->detachForActor($actor, $selection);
        $this->manageFollows->detachForActor($actor, $selection);
        $this->manageResponses->detachForActor($actor, $selection);
    }

    /** @param array{follows: list<array<string, mixed>>, bookmarks: list<array<string, mixed>>, responses: list<array<string, mixed>>, collection_items: list<array<string, mixed>>} $snapshot */
    public function restoreActor(Model & CanInteract $actor, ActorInteractionSelection $selection, array $snapshot): void
    {
        $this->validateActorSnapshot($snapshot);

        $this->manageFollows->restoreForActor($actor, $selection, $snapshot['follows']);
        $this->manageBookmarks->restoreForActor($actor, $selection, $snapshot['bookmarks']);
        $this->manageResponses->restoreForActor($actor, $selection, $snapshot['responses']);
        $this->manageBookmarkCollectionItems->restoreForActor($actor, $snapshot['collection_items']);
    }

    /** @param array<string, mixed> $options */
    public function follow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        return $this->manageFollows->follow($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function unfollow(CanInteract $actor, Followable $subject, array $options = []): ?RemovedInteractionData
    {
        return $this->manageFollows->unfollow($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function muteFollow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        return $this->manageFollows->muteFollow($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function unmuteFollow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        return $this->manageFollows->unmuteFollow($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function bookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): Bookmark
    {
        return $this->manageBookmarks->bookmark($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function removeBookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): ?RemovedInteractionData
    {
        return $this->manageBookmarks->removeBookmark($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function archiveBookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): void
    {
        $this->manageBookmarks->archiveBookmark($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function respond(CanInteract $actor, Respondable $subject, string $responseType, array $options = []): Response
    {
        return $this->manageResponses->respond($actor, $subject, $responseType, $options);
    }

    /** @param array<string, mixed> $options */
    public function cancelResponse(CanInteract $actor, Respondable $subject, array $options = [], ?string $responseType = null): ?RemovedInteractionData
    {
        return $this->manageResponses->cancelResponse($actor, $subject, $options, $responseType);
    }

    /** @param array<string, mixed> $options */
    public function react(CanInteract $actor, Reactable $subject, string $reactionType, array $options = []): Reaction
    {
        return $this->manageReactions->react($actor, $subject, $reactionType, $options);
    }

    /** @param array<string, mixed> $options */
    public function removeReaction(CanInteract $actor, Reactable $subject, ?string $reactionType = null, array $options = []): void
    {
        $this->manageReactions->removeReaction($actor, $subject, $reactionType, $options);
    }

    /** @param array<string, mixed> $options */
    public function share(CanInteract $actor, Shareable $subject, array $options = []): Share
    {
        return $this->createShare->share($actor, $subject, $options);
    }

    /** @param array<string, mixed> $options */
    public function addBookmarkToCollection(CanInteract $actor, Bookmark $bookmark, BookmarkCollection $collection, array $options = []): void
    {
        $this->manageBookmarkCollectionItems->addBookmarkToCollection($actor, $bookmark, $collection, $options);
    }

    /** @param array<string, mixed> $options */
    public function removeBookmarkFromCollection(CanInteract $actor, Bookmark $bookmark, BookmarkCollection $collection, array $options = []): void
    {
        $this->manageBookmarkCollectionItems->removeBookmarkFromCollection($actor, $bookmark, $collection, $options);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function recordFollow(CanInteract $actor, Followable $subject, array $options = []): array
    {
        return $this->follow($actor, $subject, $options)->toArray();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function recordBookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): array
    {
        return $this->bookmark($actor, $subject, $options)->toArray();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function recordResponse(CanInteract $actor, Respondable $subject, string $responseType, array $options = []): array
    {
        return $this->respond($actor, $subject, $responseType, $options)->toArray();
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function recordShare(CanInteract $actor, Shareable $subject, array $options = []): array
    {
        return $this->share($actor, $subject, $options)->toArray();
    }

    /** @param array<array-key, mixed> $snapshot */
    private function validateActorSnapshot(array $snapshot): void
    {
        $keys = ['follows', 'bookmarks', 'responses', 'collection_items'];
        if (count($snapshot) !== count($keys)) {
            throw new InvalidArgumentException('Invalid actor interaction snapshot.');
        }

        foreach ($keys as $key) {
            if (! isset($snapshot[$key]) || ! is_array($snapshot[$key]) || ! array_is_list($snapshot[$key])) {
                throw new InvalidArgumentException('Invalid actor interaction snapshot.');
            }

            foreach ($snapshot[$key] as $row) {
                if (! is_array($row)) {
                    throw new InvalidArgumentException('Invalid actor interaction snapshot row.');
                }
            }
        }
    }
}
