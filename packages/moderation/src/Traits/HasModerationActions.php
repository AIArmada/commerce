<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Traits;

use AIArmada\Moderation\Actions\RecordModerationAction;
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\Support\ModerationModelGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** @mixin Model */
trait HasModerationActions
{
    /**
     * @return MorphMany<ModerationAction, $this>
     */
    public function moderationActions(): MorphMany
    {
        return $this->morphMany(ModerationAction::class, 'actionable');
    }

    /** @param array<array-key, mixed>|null $metadata */
    public function recordModerationAction(
        ModerationActionType $type,
        string $reason,
        ?array $metadata = null,
        ?string $actionedById = null,
        ?string $actionedByType = null,
        ?string $notes = null,
    ): ModerationAction {
        $actionedBy = app(ModerationModelGuard::class)->resolveActor($actionedById, $actionedByType);

        $action = app(RecordModerationAction::class);

        return $action->execute(
            actionable: $this,
            type: $type,
            reason: $reason,
            actionedBy: $actionedBy,
            metadata: $metadata,
            notes: $notes,
        );
    }
}
