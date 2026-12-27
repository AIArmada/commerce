<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Actions;

use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\Support\ModerationModelGuard;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final readonly class ManageModerationActorLifecycleAction
{
    public function __construct(private ModerationModelGuard $guard) {}

    /** @param Closure(list<string>): void $consume */
    public function snapshotForActor(Model $actor, Closure $consume, int $chunkSize = 500): void
    {
        $this->validateActor($actor);

        $chunkSize = max(1, $chunkSize);

        $this->actorActions($actor)
            ->select(['id'])
            ->chunkById($chunkSize, static function (Collection $actions) use ($consume): void {
                $consume(array_values($actions->map(static fn (ModerationAction $action): string => (string) $action->getKey())->all()));
            });
    }

    public function detachActor(Model $actor): void
    {
        $this->validateActor($actor);

        $actor->getConnection()->transaction(function () use ($actor): void {
            $this->guard->validateTarget($actor, lockForUpdate: true);
            $this->actorActions($actor)->update(['actioned_by_type' => null, 'actioned_by_id' => null]);
        });
    }

    /** @param iterable<string> $actionIds */
    public function restoreActor(Model $actor, iterable $actionIds): void
    {
        $this->validateActor($actor);

        $actor->getConnection()->transaction(function () use ($actor, $actionIds): void {
            $this->guard->validateTarget($actor, lockForUpdate: true);

            $batch = [];
            $seen = [];

            foreach ($actionIds as $id) {
                if (! Str::isUuid($id)) {
                    throw new InvalidArgumentException('Invalid moderation action identifier.');
                }

                if (isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $batch[] = $id;

                if (count($batch) === 500) {
                    $this->restoreBatch($actor, $batch);
                    $batch = [];
                    $seen = [];
                }
            }

            if ($batch !== []) {
                $this->restoreBatch($actor, $batch);
            }
        });
    }

    /** @param list<string> $batch */
    private function restoreBatch(Model $actor, array $batch): void
    {
        ModerationAction::query()->forOwner()
            ->whereKey($batch)
            ->whereNull('actioned_by_type')
            ->whereNull('actioned_by_id')
            ->update(['actioned_by_type' => $actor->getMorphClass(), 'actioned_by_id' => $actor->getKey()]);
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
