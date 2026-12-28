<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\Bookmarkable;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\EngagementPolicyResolver;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Events\BookmarkArchived;
use AIArmada\Engagement\Events\BookmarkCreated;
use AIArmada\Engagement\Events\BookmarkRemoved;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Engagement\Features\Interactions\Support\InteractionSnapshotGuard;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class ManageBookmarksAction
{
    public function __construct(
        private EngagementPolicyResolver $policy,
    ) {}

    /** @param array<string, mixed> $options */
    public function bookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): Bookmark
    {
        $this->assertModels($actor, $subject, Bookmarkable::class);

        $notes = EngagementModelGuard::boundedString($options['notes'] ?? null, 'notes', EngagementModelGuard::TEXT_MAX_LENGTH);
        $source = EngagementModelGuard::boundedString($options['source'] ?? null, 'source');
        $metadata = EngagementModelGuard::optionalArray($options['metadata'] ?? null, 'metadata');

        $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
        $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');

        try {
            return (new Bookmark)->getConnection()->transaction(function () use ($actor, $subject, $notes, $source, $metadata, $actorIdentity, $subjectIdentity): Bookmark {
                $this->authorize(
                    $this->policy->canBookmark($actor, $subject),
                    'Bookmarking this subject is not authorized.',
                );

                $existing = Bookmark::query()->forOwner()
                    ->where('bookmarker_type', $actorIdentity['type'])
                    ->where('bookmarker_id', $actorIdentity['id'])
                    ->where('bookmarkable_type', $subjectIdentity['type'])
                    ->where('bookmarkable_id', $subjectIdentity['id'])
                    ->lockForUpdate()
                    ->first();

                if ($existing && $existing->status === BookmarkStatus::Active) {
                    return $existing;
                }

                if ($existing) {
                    if (! $existing->update([
                        'status' => 'active',
                        'removed_at' => null,
                        'archived_at' => null,
                        'bookmarked_at' => CarbonImmutable::now(),
                    ])) {
                        throw new RuntimeException('Bookmark update was cancelled.');
                    }

                    event(new BookmarkCreated(
                        $existing->id,
                        $existing->bookmarker_type,
                        $existing->bookmarker_id,
                        $existing->bookmarkable_type,
                        $existing->bookmarkable_id,
                        $existing->owner_type,
                        $existing->owner_id,
                        $existing->bookmarked_at ?? throw new RuntimeException('Bookmark observation requires a timestamp.'),
                    ));

                    return $existing;
                }

                $bookmark = Bookmark::query()->make([
                    'bookmarker_type' => $actorIdentity['type'],
                    'bookmarker_id' => $actorIdentity['id'],
                    'bookmarkable_type' => $subjectIdentity['type'],
                    'bookmarkable_id' => $subjectIdentity['id'],
                    'status' => 'active',
                    'notes' => $notes,
                    'bookmarked_at' => CarbonImmutable::now(),
                    'source' => $source,
                    'metadata' => $metadata,
                ]);

                if (! $bookmark->save()) {
                    throw new RuntimeException('Bookmark creation was cancelled.');
                }

                event(new BookmarkCreated(
                    $bookmark->id,
                    $bookmark->bookmarker_type,
                    $bookmark->bookmarker_id,
                    $bookmark->bookmarkable_type,
                    $bookmark->bookmarkable_id,
                    $bookmark->owner_type,
                    $bookmark->owner_id,
                    $bookmark->bookmarked_at ?? throw new RuntimeException('Bookmark observation requires a timestamp.'),
                ));

                return $bookmark;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Bookmark::query()->forOwner()
                ->where('bookmarker_type', $actorIdentity['type'])
                ->where('bookmarker_id', $actorIdentity['id'])
                ->where('bookmarkable_type', $subjectIdentity['type'])
                ->where('bookmarkable_id', $subjectIdentity['id'])
                ->first();

            if ($existing instanceof Bookmark && $existing->status === BookmarkStatus::Active) {
                return $existing;
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $options */
    public function removeBookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): ?RemovedInteractionData
    {
        $this->assertModels($actor, $subject, Bookmarkable::class);

        $connection = (new Bookmark)->getConnection();

        return $connection->transaction(function () use ($connection, $actor, $subject): ?RemovedInteractionData {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $bookmark = Bookmark::query()->forOwner()
                ->where('bookmarker_type', $actorIdentity['type'])
                ->where('bookmarker_id', $actorIdentity['id'])
                ->where('bookmarkable_type', $subjectIdentity['type'])
                ->where('bookmarkable_id', $subjectIdentity['id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($bookmark) {
                if (! $bookmark->update(['status' => 'removed', 'removed_at' => CarbonImmutable::now()])) {
                    throw new RuntimeException('Bookmark update was cancelled.');
                }

                $event = new BookmarkRemoved(
                    $bookmark->id,
                    $bookmark->bookmarker_type,
                    $bookmark->bookmarker_id,
                    $bookmark->bookmarkable_type,
                    $bookmark->bookmarkable_id,
                    $bookmark->owner_type,
                    $bookmark->owner_id,
                );

                $connection->afterCommit(static function () use ($event): void {
                    event($event);
                });

                return new RemovedInteractionData((string) $bookmark->getKey(), true);
            }

            return null;
        });
    }

    /** @param array<string, mixed> $options */
    public function archiveBookmark(CanInteract $actor, Bookmarkable $subject, array $options = []): void
    {
        $this->assertModels($actor, $subject, Bookmarkable::class);

        (new Bookmark)->getConnection()->transaction(function () use ($actor, $subject): void {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $bookmark = Bookmark::query()->forOwner()
                ->where('bookmarker_type', $actorIdentity['type'])
                ->where('bookmarker_id', $actorIdentity['id'])
                ->where('bookmarkable_type', $subjectIdentity['type'])
                ->where('bookmarkable_id', $subjectIdentity['id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->first();

            if ($bookmark) {
                if (! $bookmark->update(['status' => 'archived', 'archived_at' => CarbonImmutable::now()])) {
                    throw new RuntimeException('Bookmark update was cancelled.');
                }

                event(new BookmarkArchived(
                    $bookmark->id,
                    $bookmark->bookmarker_type,
                    $bookmark->bookmarker_id,
                    $bookmark->bookmarkable_type,
                    $bookmark->bookmarkable_id,
                    $bookmark->owner_type,
                    $bookmark->owner_id,
                ));
            }
        });
    }

    public function detachForActor(Model & CanInteract $actor, ActorInteractionSelection $selection): void
    {
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');

        $connection = (new Bookmark)->getConnection();

        Bookmark::query()->forOwner()->forBookmarker($actor)
            ->whereIn('bookmarkable_type', $selection->bookmarkableTypes)
            ->lockForUpdate()
            ->eachById(static function (Bookmark $record) use ($connection): void {
                $wasActive = $record->status === BookmarkStatus::Active;
                $event = new BookmarkRemoved(
                    $record->id,
                    $record->bookmarker_type,
                    $record->bookmarker_id,
                    $record->bookmarkable_type,
                    $record->bookmarkable_id,
                    $record->owner_type,
                    $record->owner_id,
                );

                if ($record->delete() !== true) {
                    throw new RuntimeException('Interaction deletion failed.');
                }

                if ($wasActive) {
                    $connection->afterCommit(static function () use ($event): void {
                        event($event);
                    });
                }
            });
    }

    /** @param list<array<string, mixed>> $rows */
    public function restoreForActor(Model & CanInteract $actor, ActorInteractionSelection $selection, array $rows): void
    {
        foreach ($rows as $row) {
            $subject = InteractionSnapshotGuard::subject($actor, new Bookmark, $row, 'bookmarker', 'bookmarkable', $selection->bookmarkableTypes, Bookmarkable::class);

            if (! $subject instanceof Bookmarkable) {
                continue;
            }

            if (Bookmark::query()->forOwner()->forBookmarker($actor)
                ->where('bookmarkable_type', $subject->getMorphClass())
                ->where('bookmarkable_id', $subject->getKey())
                ->lockForUpdate()->first() !== null) {
                continue;
            }

            $record = new Bookmark(Arr::only($row, (new Bookmark)->getFillable()));
            $record->setAttribute('id', $row['id']);
            $record->setAttribute('created_at', $row['created_at'] ?? CarbonImmutable::now());
            $record->setAttribute('updated_at', $row['updated_at'] ?? CarbonImmutable::now());

            if (! $record->save()) {
                throw new RuntimeException('Interaction restoration failed.');
            }
        }
    }

    private function assertModels(CanInteract $actor, object $subject, string $subjectContract): void
    {
        EngagementModelGuard::assertContract($actor, CanInteract::class, 'actor');
        EngagementModelGuard::assertContract($subject, $subjectContract, 'subject');
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');
        EngagementModelGuard::assertWritableIdentity($subject, 'subject');
    }

    private function authorize(bool $allowed, string $message): void
    {
        if (! $allowed) {
            throw new AuthorizationException($message);
        }
    }
}
