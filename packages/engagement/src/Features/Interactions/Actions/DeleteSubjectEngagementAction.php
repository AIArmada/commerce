<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Contracts\Respondable;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Models\BookmarkCollectionItem;
use AIArmada\Engagement\Features\Interactions\Models\Response;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class DeleteSubjectEngagementAction
{
    public function execute(Model $subject, BookmarkStatus $bookmarkStatus, string $responseType): void
    {
        EngagementModelGuard::assertContract($subject, Bookmarkable::class, 'subject');
        EngagementModelGuard::assertContract($subject, Respondable::class, 'subject');

        $responseType = EngagementModelGuard::requiredString($responseType, 'response_type');
        $connection = (new Bookmark)->getConnection();

        if ($connection !== $subject->getConnection() || $connection !== (new BookmarkCollectionItem)->getConnection() || $connection !== (new Response)->getConnection()) {
            throw new RuntimeException('Subject engagement deletion requires a shared database connection.');
        }

        $connection->transaction(function () use ($subject, $bookmarkStatus, $responseType): void {
            $identity = EngagementModelGuard::assertWritableIdentity($subject, 'subject');

            Bookmark::query()->forOwner()
                ->where('bookmarkable_type', $identity['type'])
                ->where('bookmarkable_id', $identity['id'])
                ->where('status', $bookmarkStatus)
                ->lockForUpdate()
                ->chunkById(200, function ($bookmarks): void {
                    $ids = $bookmarks->modelKeys();

                    $items = BookmarkCollectionItem::query()->forOwner()->whereIn('bookmark_id', $ids);

                    if (BookmarkCollectionItem::query()->withoutOwnerScope()
                        ->whereIn('bookmark_id', $ids)
                        ->whereNotIn('id', (clone $items)->select('id'))
                        ->exists()) {
                        throw new RuntimeException('Bookmark collection items belong to a different owner.');
                    }

                    $items->delete();

                    Bookmark::query()->forOwner()->whereKey($ids)->delete();
                });

            Response::query()->forOwner()
                ->where('respondable_type', $identity['type'])
                ->where('respondable_id', $identity['id'])
                ->where('response_type', $responseType)
                ->delete();
        });
    }
}
