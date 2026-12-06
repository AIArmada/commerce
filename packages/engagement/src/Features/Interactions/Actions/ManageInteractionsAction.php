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
use AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollection;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Reaction;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Features\Interactions\Models\Share;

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
}
