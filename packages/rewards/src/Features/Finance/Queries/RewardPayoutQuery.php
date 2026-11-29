<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Finance\Queries;

use AIArmada\Rewards\Features\Finance\Api\RewardPayoutQueryApi;
use AIArmada\Rewards\Features\Finance\Api\RewardPayoutSnapshot;
use AIArmada\Rewards\Features\Finance\Models\RewardPayoutRequest;
use AIArmada\Rewards\Features\Programs\Api\RewardProgramLockApi;

final readonly class RewardPayoutQuery implements RewardPayoutQueryApi
{
    public function __construct(private RewardProgramLockApi $programs) {}

    public function forAward(string $awardId, bool $lock = false): ?RewardPayoutSnapshot
    {
        $query = RewardPayoutRequest::query()
            ->where('binding_key', 'award:' . $awardId)
            ->orWhere(function ($query) use ($awardId): void {
                $query->where('award_id', $awardId)->whereNull('binding_key');
            })
            ->orderByRaw('CASE WHEN binding_key IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $request = $lock ? $query->lockForUpdate()->first() : $query->first();

        if (! $request instanceof RewardPayoutRequest) {
            return null;
        }

        $this->programs->assertProgramInScope((string) $request->program_id);

        return new RewardPayoutSnapshot(
            (string) $request->getKey(),
            $request->status->value,
            $request->amount_minor,
            $request->currency,
            $request->confirmed_at !== null && $request->external_payout_id !== null,
        );
    }
}
