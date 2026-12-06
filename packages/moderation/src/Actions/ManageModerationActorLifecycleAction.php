<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Actions;

use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\Support\ModerationModelGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class ManageModerationActorLifecycleAction
{
    public function __construct(private ModerationModelGuard $guard) {}

    /** @return list<string> */
    public function snapshotForActor(Model $actor): array
    {
        $this->validateActor($actor);

        return array_values($this->actorActions($actor)->orderBy('id')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    public function detachActor(Model $actor): void
    {
        $this->validateActor($actor);

        $actor->getConnection()->transaction(function () use ($actor): void {
            $this->guard->validateTarget($actor, lockForUpdate: true);
            $this->actorActions($actor)->update(['actioned_by_type' => null, 'actioned_by_id' => null]);
        });
    }

    /** @param list<string> $actionIds */
    public function restoreActor(Model $actor, array $actionIds): void
    {
        $this->validateActor($actor);

        foreach ($actionIds as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid moderation action identifier.');
            }
        }

        $actor->getConnection()->transaction(function () use ($actor, $actionIds): void {
            $this->guard->validateTarget($actor, lockForUpdate: true);

            foreach (array_chunk(array_values(array_unique($actionIds)), 500) as $batch) {
                ModerationAction::query()->forOwner()
                    ->whereKey($batch)
                    ->whereNull('actioned_by_type')
                    ->whereNull('actioned_by_id')
                    ->update(['actioned_by_type' => $actor->getMorphClass(), 'actioned_by_id' => $actor->getKey()]);
            }
        });
    }

    private function validateActor(Model $actor): void
    {
        $this->guard->validateActor($actor);

        if ($actor->getConnection() !== (new ModerationAction)->getConnection()) {
            throw new LogicException('Moderation lifecycle requires a shared database connection.');
        }
    }

    /** @return Builder<ModerationAction> */
    private function actorActions(Model $actor): Builder
    {
        return ModerationAction::query()->forOwner()
            ->where('actioned_by_type', $actor->getMorphClass())
            ->where('actioned_by_id', $actor->getKey());
    }
}
