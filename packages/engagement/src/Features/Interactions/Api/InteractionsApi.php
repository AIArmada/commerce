<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Api;

use AIArmada\Engagement\Data\BookmarkCollectionData;
use AIArmada\Engagement\Data\BookmarkData;
use AIArmada\Engagement\Data\FollowData;
use AIArmada\Engagement\Data\ReactionData;
use AIArmada\Engagement\Data\ResponseData;

interface InteractionsApi
{
    public function bookmarkModelClass(): string;

    public function bookmarkCollectionModelClass(): string;

    public function followModelClass(): string;

    public function reactionModelClass(): string;

    public function responseModelClass(): string;

    /** @param array<string, mixed> $options */
    public function followByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, array $options = []): FollowData;

    public function unfollowByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId): bool;

    /** @param array<string, mixed> $options */
    public function bookmarkByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, array $options = []): BookmarkData;

    public function removeBookmarkByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId): bool;

    /** @param array<string, mixed> $options */
    public function respondByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, string $responseType, array $options = []): ResponseData;

    /** @param array<string, mixed> $options */
    public function reactByIdentity(string $actorType, string $actorId, string $subjectType, string $subjectId, string $reactionType, array $options = []): ReactionData;

    public function muteFollowById(string $followId): FollowData;

    public function unmuteFollowById(string $followId): FollowData;

    public function unfollowById(string $followId): bool;

    public function removeBookmarkById(string $bookmarkId): bool;

    public function restoreBookmarkById(string $bookmarkId): BookmarkData;

    public function removeReactionById(string $reactionId): void;

    public function restoreReactionById(string $reactionId): ReactionData;

    public function cancelResponseById(string $responseId): bool;

    public function restoreResponseById(string $responseId): ResponseData;

    /** @param array<string, mixed> $attributes */
    public function createBookmarkCollection(array $attributes): BookmarkCollectionData;

    /** @param array<string, mixed> $attributes */
    public function updateBookmarkCollection(string $collectionId, array $attributes): BookmarkCollectionData;

    /** @return array<string, string> */
    public function bookmarkBookmarkerTypeOptions(): array;

    /** @return array<string, string> */
    public function bookmarkBookmarkableTypeOptions(): array;

    /** @return array<string, string> */
    public function followFollowerTypeOptions(): array;

    /** @return array<string, string> */
    public function followFollowableTypeOptions(): array;

    public function activeFollowCount(): int;

    public function activeBookmarkCount(): int;

    public function activeResponseCount(): int;
}
