<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Entitlements\Queries;

use AIArmada\Rewards\Data\RewardAwardSnapshot;
use AIArmada\Rewards\Features\Entitlements\Models\RewardAward;

final readonly class RewardAwardReadinessMapper
{
    public static function award(RewardAward $award): RewardAwardSnapshot
    {
        return new RewardAwardSnapshot(
            id: (string) $award->getKey(),
            programId: (string) $award->program_id,
            recipientType: (string) $award->recipient_type,
            recipientId: (string) $award->recipient_id,
            component: $award->component->value,
            amountSnapshot: $award->amount_snapshot,
            obligationEpoch: (int) ($award->obligation_epoch ?? 0),
            obligatedMinor: (int) ($award->obligated_minor ?? 0),
        );
    }
}
