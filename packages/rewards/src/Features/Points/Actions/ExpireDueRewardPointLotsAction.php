<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Enums\RewardPointLotStatus;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointLotScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

final readonly class ExpireDueRewardPointLotsAction
{
    public function __construct(private ExpireRewardPointsAction $expire) {}

    /** @return array{movements: int, scopes: int} */
    public function handle(CarbonImmutable $at): array
    {
        $system = ! OwnerContext::hasOverride() && OwnerContext::resolve() === null;
        $movements = 0;
        $scopes = [];
        $accessible = [];

        $lots = RewardPointLot::query()
            ->where('status', RewardPointLotStatus::Open)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $at)
            ->whereNull('expired_at')
            ->lazyById(200);

        foreach ($lots as $lot) {
            if (! $system) {
                try {
                    RewardPointLotScope::assertAccessible([$lot], $accessible);
                } catch (AuthorizationException) {
                    continue;
                }
            }

            $expire = fn (): int => count($this->expire->handle(
                $lot->recipient_type,
                $lot->recipient_id,
                $lot->family_key,
                $lot->unit,
                $at,
                lotId: (string) $lot->getKey(),
            ));

            $movements += $system ? $this->underLotOwner($lot, $expire) : $expire();
            $scopes[serialize([$lot->recipient_type, $lot->recipient_id, $lot->family_key, $lot->unit])] = true;
        }

        return ['movements' => $movements, 'scopes' => count($scopes)];
    }

    /** @param callable(): int $callback */
    private function underLotOwner(RewardPointLot $lot, callable $callback): int
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($lot->owner_type, $lot->owner_id);

        return (int) OwnerContext::withOwner($owner, $callback);
    }
}
