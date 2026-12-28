<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Interactions\Actions;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\EngagementPolicyResolver;
use AIArmada\Engagement\Contracts\Followable;
use AIArmada\Engagement\Enums\FollowStatus;
use AIArmada\Engagement\Events\FollowCreated;
use AIArmada\Engagement\Events\FollowMuted;
use AIArmada\Engagement\Events\FollowRemoved;
use AIArmada\Engagement\Events\FollowUnmuted;
use AIArmada\Engagement\Features\Interactions\Data\ActorInteractionSelection;
use AIArmada\Engagement\Features\Interactions\Data\RemovedInteractionData;
use AIArmada\Engagement\Features\Interactions\Models\Follow;
use AIArmada\Engagement\Features\Interactions\Support\InteractionSnapshotGuard;
use AIArmada\Engagement\Support\EngagementModelGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use RuntimeException;

final readonly class ManageFollowsAction
{
    public function __construct(
        private EngagementPolicyResolver $policy,
    ) {}

    /** @param array<string, mixed> $options */
    public function follow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        $this->assertModels($actor, $subject, Followable::class);

        $notificationLevel = EngagementModelGuard::boundedString(
            $options['notification_level'] ?? config('engagement.defaults.follow_notification_level', 'all'),
            'notification_level',
        );
        $source = EngagementModelGuard::boundedString($options['source'] ?? null, 'source');
        $metadata = EngagementModelGuard::optionalArray($options['metadata'] ?? null, 'metadata');

        $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
        $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');

        try {
            return (new Follow)->getConnection()->transaction(function () use ($actor, $subject, $notificationLevel, $source, $metadata, $actorIdentity, $subjectIdentity): Follow {
                $this->authorize(
                    $this->policy->canFollow($actor, $subject),
                    'Following this subject is not authorized.',
                );

                $existing = Follow::query()->forOwner()
                    ->where('follower_type', $actorIdentity['type'])
                    ->where('follower_id', $actorIdentity['id'])
                    ->where('followable_type', $subjectIdentity['type'])
                    ->where('followable_id', $subjectIdentity['id'])
                    ->lockForUpdate()
                    ->first();

                if ($existing && $existing->status === FollowStatus::Active) {
                    return $existing;
                }

                if ($existing && $existing->status === FollowStatus::Blocked) {
                    throw new AuthorizationException('This follow is blocked.');
                }

                if ($existing) {
                    if (! $existing->update([
                        'status' => 'active',
                        'unfollowed_at' => null,
                        'muted_at' => null,
                        'followed_at' => CarbonImmutable::now(),
                    ])) {
                        throw new RuntimeException('Follow update was cancelled.');
                    }

                    event(new FollowCreated(
                        $existing->id,
                        $existing->follower_type,
                        $existing->follower_id,
                        $existing->followable_type,
                        $existing->followable_id,
                        $existing->owner_type,
                        $existing->owner_id,
                    ));

                    return $existing;
                }

                $follow = Follow::query()->make([
                    'follower_type' => $actorIdentity['type'],
                    'follower_id' => $actorIdentity['id'],
                    'followable_type' => $subjectIdentity['type'],
                    'followable_id' => $subjectIdentity['id'],
                    'status' => 'active',
                    'notification_level' => $notificationLevel,
                    'followed_at' => CarbonImmutable::now(),
                    'source' => $source,
                    'metadata' => $metadata,
                ]);

                if (! $follow->save()) {
                    throw new RuntimeException('Follow creation was cancelled.');
                }

                event(new FollowCreated(
                    $follow->id,
                    $follow->follower_type,
                    $follow->follower_id,
                    $follow->followable_type,
                    $follow->followable_id,
                    $follow->owner_type,
                    $follow->owner_id,
                ));

                return $follow;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Follow::query()->forOwner()
                ->where('follower_type', $actorIdentity['type'])
                ->where('follower_id', $actorIdentity['id'])
                ->where('followable_type', $subjectIdentity['type'])
                ->where('followable_id', $subjectIdentity['id'])
                ->first();

            if ($existing instanceof Follow && $existing->status === FollowStatus::Blocked) {
                throw new AuthorizationException('This follow is blocked.');
            }

            if ($existing instanceof Follow && $existing->status === FollowStatus::Active) {
                return $existing;
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $options */
    public function unfollow(CanInteract $actor, Followable $subject, array $options = []): ?RemovedInteractionData
    {
        $this->assertModels($actor, $subject, Followable::class);

        $connection = (new Follow)->getConnection();

        return $connection->transaction(function () use ($connection, $actor, $subject): ?RemovedInteractionData {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $follow = Follow::query()->forOwner()
                ->where('follower_type', $actorIdentity['type'])
                ->where('follower_id', $actorIdentity['id'])
                ->where('followable_type', $subjectIdentity['type'])
                ->where('followable_id', $subjectIdentity['id'])
                ->whereIn('status', [FollowStatus::Active, FollowStatus::Muted])
                ->lockForUpdate()
                ->first();

            if ($follow) {
                $wasActive = $follow->status === FollowStatus::Active;
                if (! $follow->update([
                    'status' => 'unfollowed',
                    'unfollowed_at' => CarbonImmutable::now(),
                    'muted_at' => null,
                ])) {
                    throw new RuntimeException('Follow update was cancelled.');
                }

                if ($wasActive) {
                    $event = new FollowRemoved(
                        $follow->id,
                        $follow->follower_type,
                        $follow->follower_id,
                        $follow->followable_type,
                        $follow->followable_id,
                        $follow->owner_type,
                        $follow->owner_id,
                    );

                    $connection->afterCommit(static function () use ($event): void {
                        event($event);
                    });
                }

                return new RemovedInteractionData((string) $follow->getKey(), $wasActive);
            }

            return null;
        });
    }

    /** @param array<string, mixed> $options */
    public function muteFollow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        $this->assertModels($actor, $subject, Followable::class);

        return (new Follow)->getConnection()->transaction(function () use ($actor, $subject): Follow {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $follow = Follow::query()->forOwner()
                ->where('follower_type', $actorIdentity['type'])
                ->where('follower_id', $actorIdentity['id'])
                ->where('followable_type', $subjectIdentity['type'])
                ->where('followable_id', $subjectIdentity['id'])
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $follow->update(['status' => 'muted', 'muted_at' => CarbonImmutable::now()])) {
                throw new RuntimeException('Follow update was cancelled.');
            }

            event(new FollowMuted(
                $follow->id,
                $follow->follower_type,
                $follow->follower_id,
                $follow->followable_type,
                $follow->followable_id,
                $follow->owner_type,
                $follow->owner_id,
            ));

            return $follow;
        });
    }

    /** @param array<string, mixed> $options */
    public function unmuteFollow(CanInteract $actor, Followable $subject, array $options = []): Follow
    {
        $this->assertModels($actor, $subject, Followable::class);

        return (new Follow)->getConnection()->transaction(function () use ($actor, $subject): Follow {
            $actorIdentity = EngagementModelGuard::identity($actor, 'actor');
            $subjectIdentity = EngagementModelGuard::identity($subject, 'subject');
            $follow = Follow::query()->forOwner()
                ->where('follower_type', $actorIdentity['type'])
                ->where('follower_id', $actorIdentity['id'])
                ->where('followable_type', $subjectIdentity['type'])
                ->where('followable_id', $subjectIdentity['id'])
                ->where('status', 'muted')
                ->lockForUpdate()
                ->firstOrFail();

            if (! $follow->update(['status' => 'active', 'muted_at' => null])) {
                throw new RuntimeException('Follow update was cancelled.');
            }

            event(new FollowUnmuted(
                $follow->id,
                $follow->follower_type,
                $follow->follower_id,
                $follow->followable_type,
                $follow->followable_id,
                $follow->owner_type,
                $follow->owner_id,
            ));

            return $follow;
        });
    }

    public function detachForActor(Model & CanInteract $actor, ActorInteractionSelection $selection): void
    {
        EngagementModelGuard::assertWritableIdentity($actor, 'actor');

        $connection = (new Follow)->getConnection();

        Follow::query()->forOwner()->forFollower($actor)
            ->whereIn('followable_type', $selection->followableTypes)
            ->lockForUpdate()
            ->eachById(static function (Follow $record) use ($connection): void {
                $wasActive = $record->status === FollowStatus::Active;
                $event = new FollowRemoved(
                    $record->id,
                    $record->follower_type,
                    $record->follower_id,
                    $record->followable_type,
                    $record->followable_id,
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
            $subject = InteractionSnapshotGuard::subject($actor, new Follow, $row, 'follower', 'followable', $selection->followableTypes, Followable::class);

            if (! $subject instanceof Followable) {
                continue;
            }

            if (Follow::query()->forOwner()->forFollower($actor)
                ->where('followable_type', $subject->getMorphClass())
                ->where('followable_id', $subject->getKey())
                ->lockForUpdate()->first() !== null) {
                continue;
            }

            $record = new Follow(Arr::only($row, (new Follow)->getFillable()));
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
