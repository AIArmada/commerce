<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Actions;

use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\Support\ModerationModelGuard;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use RuntimeException;

final readonly class DeleteModerationActionsForActionableAction
{
    public function __construct(private ModerationModelGuard $guard) {}

    public function execute(Model $actionable): void
    {
        if ((new ModerationAction)->getConnection() !== $actionable->getConnection()) {
            throw new LogicException('Moderation deletion requires a shared database connection.');
        }

        $actionable->getConnection()->transaction(function () use ($actionable): void {
            $this->guard->validateTarget($actionable, lockForUpdate: true);

            ModerationAction::query()->forOwner()
                ->forActionable($actionable->getMorphClass(), (string) $actionable->getKey())
                ->lockForUpdate()
                ->eachById(static function (ModerationAction $action): void {
                    if ($action->delete() !== true) {
                        throw new RuntimeException('Moderation action deletion failed.');
                    }
                });
        });
    }
}
