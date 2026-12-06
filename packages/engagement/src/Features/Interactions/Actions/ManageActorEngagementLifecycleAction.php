<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollectionItem;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class ManageActorEngagementLifecycleAction
{
    public function __construct(private ManageInteractionsAction $interactions) {}

    /** @return array{follows: list<array<string, mixed>>, bookmarks: list<array<string, mixed>>, responses: list<array<string, mixed>>, collection_items: list<array<string, mixed>>} */
    public function snapshot(Model & CanInteract $actor, ActorInteractionSelection $selection): array
    {
        $this->validateActor($actor);

        return $actor->getConnection()->transaction(function () use ($actor, $selection): array {
            $this->lockActor($actor);

            $bookmarks = Bookmark::query()->forOwner()->forBookmarker($actor)
                ->whereIn('bookmarkable_type', $selection->bookmarkableTypes)->orderBy('id')->get();

            return [
                'follows' => array_values(Follow::query()->forOwner()->forFollower($actor)->whereIn('followable_type', $selection->followableTypes)
                    ->orderBy('id')->get()->map(static fn (Follow $follow): array => $follow->attributesToArray())->all()),
                'bookmarks' => array_values($bookmarks->map(static fn (Bookmark $bookmark): array => $bookmark->attributesToArray())->all()),
                'responses' => array_values(Response::query()->forOwner()->forResponder($actor)->whereIn('respondable_type', $selection->respondableTypes)
                    ->when($selection->responseTypes !== [], static fn ($query) => $query->whereIn('response_type', $selection->responseTypes))
                    ->orderBy('id')->get()->map(static fn (Response $response): array => $response->attributesToArray())->all()),
                'collection_items' => array_values(BookmarkCollectionItem::query()->forOwner()->whereIn('bookmark_id', $bookmarks->modelKeys())
                    ->orderBy('id')->get()->map(static fn (BookmarkCollectionItem $item): array => $item->attributesToArray())->all()),
            ];
        });
    }

    public function detach(Model & CanInteract $actor, ActorInteractionSelection $selection): void
    {
        $this->validateActor($actor);

        $actor->getConnection()->transaction(function () use ($actor, $selection): void {
            $this->lockActor($actor);
            $this->interactions->detachActor($actor, $selection);
        });
    }

    /** @param array{follows: list<array<string, mixed>>, bookmarks: list<array<string, mixed>>, responses: list<array<string, mixed>>, collection_items: list<array<string, mixed>>} $snapshot */
    public function restore(Model & CanInteract $actor, ActorInteractionSelection $selection, array $snapshot): void
    {
        $this->validateActor($actor);

        $actor->getConnection()->transaction(function () use ($actor, $selection, $snapshot): void {
            $this->lockActor($actor);
            $this->interactions->restoreActor($actor, $selection, $snapshot);
        });
    }

    private function validateActor(Model & CanInteract $actor): void
    {
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');
        $connection = $actor->getConnection();

        if ((new Follow)->getConnection() !== $connection || (new Bookmark)->getConnection() !== $connection
            || (new Response)->getConnection() !== $connection || (new BookmarkCollectionItem)->getConnection() !== $connection) {
            throw new InvalidArgumentException('Interaction lifecycle requires a shared database connection.');
        }
    }

    private function lockActor(Model & CanInteract $actor): void
    {
        $actor->newQuery()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
    }
}
